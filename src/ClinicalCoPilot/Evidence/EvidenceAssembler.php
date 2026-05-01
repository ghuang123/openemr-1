<?php

/**
 * EvidenceAssembler — gathers minimal structured chart data for one patient.
 *
 * NOTE: This implementation currently utilizes raw SQL via QueryUtils to ensure
 * maximum performance and reliability across legacy OpenEMR schema variations
 * that are not fully exposed via the FHIR service layer (Decision 3 deviation).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Fetches the minimal chart slice needed for a pre-visit briefing or a single
 * follow-up clarification from the OpenEMR database layer.
 *
 * The assembler is intentionally narrow:
 * - it accepts only a verified pid,
 * - it fetches only the columns the verification layer needs,
 * - and it returns an immutable EvidenceBundle.
 */
class EvidenceAssembler implements EvidenceSourceInterface
{
    /** Maximum number of recent encounters to fetch. */
    private const MAX_ENCOUNTERS = 5;

    /** Maximum number of notes to fetch (one per encounter). */
    private const MAX_NOTES = 5;

    /** Maximum number of recent lab results to surface in the briefing. */
    private const MAX_LABS = 10;

    /**
     * Hardcoded fallback labels for standard rule_action_category and rule_action keys.
     * Used when the list_options DB rows are missing (e.g. schema drift or fresh install
     * before seed data is applied). Keys are the canonical option_id values from database.sql.
     *
     * @var array<string, string>
     */
    private const FALLBACK_RULE_LABELS = [
        // rule_action_category
        'act_cat_assess'  => 'Assessment',
        'act_cat_edu'     => 'Education',
        'act_cat_exam'    => 'Examination',
        'act_cat_inter'   => 'Intervention',
        'act_cat_measure' => 'Measurement',
        'act_cat_treat'   => 'Treatment',
        'act_cat_remind'  => 'Reminder',
        // rule_action items
        'act_bp'                    => 'Blood Pressure',
        'act_influvacc'             => 'Influenza Vaccine',
        'act_tobacco'               => 'Tobacco',
        'act_wt'                    => 'Weight',
        'act_bmi'                   => 'BMI',
        'act_nutrition'             => 'Nutrition',
        'act_exercise'              => 'Exercise',
        'act_pneumovacc'            => 'Pneumococcal Vaccine',
        'act_hemo_a1c'              => 'Hemoglobin A1C',
        'act_urine_alb'             => 'Urine Microalbumin',
        'act_eye'                   => 'Opthalmic',
        'act_foot'                  => 'Podiatric',
        'act_mammo'                 => 'Mammogram',
        'act_pap'                   => 'Pap Smear',
        'act_colon_cancer_screen'   => 'Colon Cancer Screening',
        'act_prostate_cancer_screen' => 'Prostate Cancer Screening',
        'act_lab_inr'               => 'INR',
        'act_soc_sec'               => 'Social Security Number',
        'act_penicillin_allergy'    => 'Penicillin Allergy',
        'act_appointment'           => 'Appointment',
        // Bare keys observed in the wild when rules fire without proper list_options seed
        'do'       => 'Action',
        'past_due' => 'Past Due',
    ];

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns the OpenEMR library directory.
     * Isolated here so that the single use of $GLOBALS is contained to one method.
     */
    protected function libraryDir(): string
    {
        // $GLOBALS['srcdir'] is set by globals.php before any co-pilot endpoint runs.
        return is_string($GLOBALS['srcdir'] ?? null) ? $GLOBALS['srcdir'] : '';
    }

    /**
     * Assembles a minimal evidence array for the given patient ID.
     *
     * This array format is convenient for tests and lightweight consumers,
     * while the primary runtime path still uses the immutable EvidenceBundle.
     *
     * @return array{
     *     pid: int,
     *     medications: list<array<string, mixed>>,
     *     allergies: list<array<string, mixed>>,
     *     encounters: list<array<string, mixed>>,
     *     notes: list<array<string, mixed>>,
     *     problems: list<array<string, mixed>>,
     *     vitals: array<string, mixed>|null,
     *     reminders: list<array<string, mixed>>,
     *     labs: list<array<string, mixed>>,
     *     assembled_at: \DateTimeImmutable
     * }
     */
    public function assemble(int $pid): array
    {
        $bundle = $this->assembleForPatient($pid);

        return [
            'pid'          => $bundle->pid,
            'medications'  => $bundle->medications,
            'allergies'    => $bundle->allergies,
            'encounters'   => $bundle->encounters,
            'notes'        => $bundle->notes,
            'problems'     => $bundle->problems,
            'vitals'       => $bundle->vitals,
            'reminders'    => $bundle->reminders,
            'labs'         => $bundle->labs,
            'assembled_at' => $bundle->assembledAt,
        ];
    }

    /**
     * Assembles a minimal evidence bundle for the given patient ID.
     *
     * All reads are server-side within the OpenEMR trust boundary.
     *
     * @throws \RuntimeException if the database layer fails.
     */
    public function assembleForPatient(int $pid): EvidenceBundle
    {
        $this->logger->info('ClinicalCoPilot: assembling evidence bundle', ['pid' => $pid]);

        return new EvidenceBundle(
            pid: $pid,
            medications: $this->fetchMedications($pid),
            allergies: $this->fetchAllergies($pid),
            encounters: $this->fetchRecentEncounters($pid),
            notes: $this->fetchRecentNotes($pid),
            problems: $this->fetchProblems($pid),
            vitals: $this->fetchRecentVitals($pid),
            reminders: $this->fetchClinicalReminders($pid),
            labs: $this->fetchRecentLabs($pid),
            assembledAt: $this->clock->now(),
        );
    }

    /**
     * @return list<array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     dosage: string|null,
     *     route: string|null,
     *     size: string|null,
     *     interval: string|null,
     *     drug_id: int|null,
     *     active: int|null
     * }>
     */
    protected function fetchMedications(int $pid): array
    {
        $sql = "SELECT
                    l.id,
                    l.title,
                    l.begdate,
                    l.enddate,
                    NULL AS dosage,
                    NULL AS route,
                    NULL AS size,
                    NULL AS `interval`,
                    NULL AS drug_id,
                    l.activity AS active
                FROM lists l
                WHERE l.pid = ?
                  AND l.type = 'medication'
                ORDER BY l.begdate DESC, l.id DESC";

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'id'       => (int) $row['id'],
                    'title'    => (string) ($row['title'] ?? ''),
                    'begdate'  => isset($row['begdate']) && $row['begdate'] !== '' ? (string) $row['begdate'] : null,
                    'enddate'  => isset($row['enddate']) && $row['enddate'] !== '' ? (string) $row['enddate'] : null,
                    'dosage'   => isset($row['dosage']) && $row['dosage'] !== '' ? (string) $row['dosage'] : null,
                    'route'    => isset($row['route']) && $row['route'] !== '' ? (string) $row['route'] : null,
                    'size'     => isset($row['size']) && $row['size'] !== '' ? (string) $row['size'] : null,
                    'interval' => isset($row['interval']) && $row['interval'] !== '' ? (string) $row['interval'] : null,
                    'drug_id'  => isset($row['drug_id']) ? (int) $row['drug_id'] : null,
                    'active'   => isset($row['active']) ? (int) $row['active'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * @return list<array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     reaction: string|null,
     *     reaction_title: string|null,
     *     severity: string|null,
     *     verification_status: string|null
     * }>
     */
    protected function fetchAllergies(int $pid): array
    {
        $sql = "SELECT
                    l.id,
                    l.title,
                    l.begdate,
                    l.enddate,
                    l.reaction,
                    lo_reaction.title AS reaction_title,
                    l.severity_al AS severity,
                    l.verification AS verification_status
                FROM lists l
                LEFT JOIN list_options lo_reaction
                    ON lo_reaction.option_id = l.reaction
                   AND lo_reaction.list_id = 'reaction'
                WHERE l.pid = ?
                  AND l.type = 'allergy'
                ORDER BY l.begdate DESC, l.id DESC";

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'id'                 => (int) $row['id'],
                    'title'              => (string) ($row['title'] ?? ''),
                    'begdate'            => isset($row['begdate']) && $row['begdate'] !== '' ? (string) $row['begdate'] : null,
                    'enddate'            => isset($row['enddate']) && $row['enddate'] !== '' ? (string) $row['enddate'] : null,
                    'reaction'           => isset($row['reaction']) && $row['reaction'] !== '' ? (string) $row['reaction'] : null,
                    'reaction_title'     => isset($row['reaction_title']) && $row['reaction_title'] !== '' ? (string) $row['reaction_title'] : null,
                    'severity'           => isset($row['severity']) && $row['severity'] !== '' ? (string) $row['severity'] : null,
                    'verification_status'=> isset($row['verification_status']) && $row['verification_status'] !== '' ? (string) $row['verification_status'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * @return list<array{
     *     id: int,
     *     date: string|null,
     *     reason: string|null,
     *     facility: string|null,
     *     provider_id: int|null
     * }>
     */
    protected function fetchRecentEncounters(int $pid): array
    {
        $sql = "SELECT
                    fe.id,
                    fe.date,
                    fe.reason,
                    fe.facility,
                    fe.provider_id
                FROM form_encounter fe
                WHERE fe.pid = ?
                ORDER BY fe.date DESC, fe.id DESC
                LIMIT " . self::MAX_ENCOUNTERS;

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'id'          => (int) $row['id'],
                    'date'        => isset($row['date']) && $row['date'] !== '' ? (string) $row['date'] : null,
                    'reason'      => isset($row['reason']) && $row['reason'] !== '' ? (string) $row['reason'] : null,
                    'facility'    => isset($row['facility']) && $row['facility'] !== '' ? (string) $row['facility'] : null,
                    'provider_id' => isset($row['provider_id']) ? (int) $row['provider_id'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * Fetches the most recent soap/encounter notes. Limits to a small set for
     * the briefing window and avoids pulling large copy-forward blobs.
     *
     * @return list<array{
     *     id: int,
     *     date: string|null,
     *     body: string,
     *     encounter_id: int|null
     * }>
     */
    protected function fetchRecentNotes(int $pid): array
    {
        $sql = "SELECT
                    fs.id,
                    fs.date,
                    LEFT(CONCAT_WS('\n', fs.subjective, fs.objective, fs.assessment, fs.plan), 400) AS body,
                    fr.encounter AS encounter_id
                FROM form_soap fs
                JOIN forms fr ON fr.form_id = fs.id AND fr.formdir = 'soap' AND fr.deleted = 0
                WHERE fs.pid = ?
                ORDER BY fs.date DESC, fs.id DESC
                LIMIT " . self::MAX_NOTES;

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'id'           => (int) $row['id'],
                    'date'         => isset($row['date']) && $row['date'] !== '' ? (string) $row['date'] : null,
                    'body'         => (string) ($row['body'] ?? ''),
                    'encounter_id' => isset($row['encounter_id']) ? (int) $row['encounter_id'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * Fetches the active problem list (medical diagnoses) for the patient.
     *
     * @return list<array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     diagnosis: string|null,
     *     activity: int|null
     * }>
     */
    protected function fetchProblems(int $pid): array
    {
        $sql = "SELECT
                    l.id,
                    l.title,
                    l.begdate,
                    l.enddate,
                    l.diagnosis,
                    l.activity
                FROM lists l
                WHERE l.pid = ?
                  AND l.type = 'medical_problem'
                ORDER BY l.begdate DESC, l.id DESC";

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'id'        => (int) $row['id'],
                    'title'     => (string) ($row['title'] ?? ''),
                    'begdate'   => isset($row['begdate']) && $row['begdate'] !== '' ? (string) $row['begdate'] : null,
                    'enddate'   => isset($row['enddate']) && $row['enddate'] !== '' ? (string) $row['enddate'] : null,
                    'diagnosis' => isset($row['diagnosis']) && $row['diagnosis'] !== '' ? (string) $row['diagnosis'] : null,
                    'activity'  => isset($row['activity']) ? (int) $row['activity'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * Fetches the single most recent vitals record for the patient.
     *
     * Returns an empty array when no vitals have been recorded.
     *
     * @return array{
     *     date: string|null,
     *     bps: int|null,
     *     bpd: int|null,
     *     weight: float|null,
     *     BMI: float|null,
     *     pulse: int|null,
     *     temperature: float|null
     * }|null
     */
    protected function fetchRecentVitals(int $pid): ?array
    {
        $sql = "SELECT
                    fv.date,
                    fv.bps,
                    fv.bpd,
                    fv.weight,
                    fv.BMI,
                    fv.pulse,
                    fv.temperature
                FROM form_vitals fv
                JOIN forms fr ON fr.form_id = fv.id AND fr.formdir = 'vitals' AND fr.deleted = 0
                WHERE fv.pid = ?
                ORDER BY fv.date DESC, fv.id DESC
                LIMIT 1";

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];

        return [
            'date'        => isset($row['date']) && $row['date'] !== '' ? (string) $row['date'] : null,
            'bps'         => isset($row['bps']) && $row['bps'] !== '' ? (int) $row['bps'] : null,
            'bpd'         => isset($row['bpd']) && $row['bpd'] !== '' ? (int) $row['bpd'] : null,
            'weight'      => isset($row['weight']) && $row['weight'] !== '' ? (float) $row['weight'] : null,
            'BMI'         => isset($row['BMI']) && $row['BMI'] !== '' ? (float) $row['BMI'] : null,
            'pulse'       => isset($row['pulse']) && $row['pulse'] !== '' ? (int) $row['pulse'] : null,
            'temperature' => isset($row['temperature']) && $row['temperature'] !== '' ? (float) $row['temperature'] : null,
        ];
    }

    /**
     * Fetches active clinical reminders by running the OpenEMR rules engine.
     *
     * Clinical reminders are computed dynamically (not stored) by `test_rules_clinic()`
     * in library/clinical_rules.php. That function is a legacy procedural entry point
     * that requires globals.php to have been loaded — both co-pilot entry points
     * (AJAX handler and REST controller) satisfy this precondition.
     *
     * @return list<array{category: string, item: string, due_status: string}>
     */
    protected function fetchClinicalReminders(int $pid): array
    {
        $srcdir = $this->libraryDir();
        if ($srcdir === '') {
            $this->logger->warning('ClinicalCoPilot: srcdir not set — clinical reminders skipped');
            return [];
        }

        require_once $srcdir . '/clinical_rules.php';

        if (!function_exists('test_rules_clinic')) {
            $this->logger->warning('ClinicalCoPilot: test_rules_clinic() not found after require — reminders skipped');
            return [];
        }

        /** @phpstan-ignore function.notFound */
        $rawActions = test_rules_clinic(
            '',
            'passive_alert',
            date('Y-m-d H:i:s'),
            'reminders-due',
            $pid,
            '',
            'default',
            [],
            'primary',
            null,
            null,
            ''
        );

        if (!is_array($rawActions)) {
            return [];
        }

        $categoryLabels = $this->fetchListOptionLabels('rule_action_category');
        $itemLabels     = $this->fetchListOptionLabels('rule_action');

        return $this->resolveReminderLabels($rawActions, $categoryLabels, $itemLabels);
    }

    /**
     * Applies label resolution to a raw actions array.
     *
     * Resolution chain for each key: DB list_options → FALLBACK_RULE_LABELS → raw key.
     *
     * Extracted as a protected method so tests can inject raw action arrays and
     * controlled (empty) label maps without needing a live DB or clinical_rules.php.
     *
     * @param list<mixed>           $rawActions
     * @param array<string, string> $categoryLabels DB-sourced category labels (may be empty)
     * @param array<string, string> $itemLabels     DB-sourced item labels (may be empty)
     * @return list<array{category: string, item: string, due_status: string}>
     */
    protected function resolveReminderLabels(
        array $rawActions,
        array $categoryLabels,
        array $itemLabels
    ): array {
        $reminders = [];
        foreach ($rawActions as $action) {
            if (!is_array($action) || empty($action['due_status'])) {
                continue;
            }
            $category  = (string) ($action['category'] ?? '');
            $item      = (string) ($action['item'] ?? '');
            $dueStatus = (string) ($action['due_status'] ?? 'due');

            $reminders[] = [
                'category'   => $categoryLabels[$category]
                    ?? self::FALLBACK_RULE_LABELS[$category]
                    ?? $category,
                'item'       => $itemLabels[$item]
                    ?? self::FALLBACK_RULE_LABELS[$item]
                    ?? $item,
                'due_status' => $dueStatus,
            ];
        }
        return $reminders;
    }

    /**
     * Fetches the most recent lab results across all ordered panels for the patient.
     *
     * Joins procedure_order → procedure_report → procedure_result to get ordered
     * lab results with their values, units, reference range, and abnormal flag.
     * Limits to MAX_LABS most recent results to keep the prompt concise.
     *
     * @return list<array{
     *     name: string,
     *     value: string,
     *     units: string,
     *     range: string|null,
     *     abnormal: string|null,
     *     date: string|null
     * }>
     */
    protected function fetchRecentLabs(int $pid): array
    {
        $sql = "SELECT
                    pr.result_text  AS name,
                    pr.result       AS value,
                    pr.units        AS units,
                    pr.range        AS `range`,
                    pr.abnormal     AS abnormal,
                    pr.date         AS `date`
                FROM procedure_result pr
                JOIN procedure_report prp  ON prp.procedure_report_id = pr.procedure_report_id
                JOIN procedure_order  po   ON po.procedure_order_id   = prp.procedure_order_id
                WHERE po.patient_id = ?
                  AND pr.result_status NOT IN ('canceled', 'error')
                  AND pr.result != ''
                ORDER BY pr.date DESC, pr.procedure_result_id DESC
                LIMIT " . self::MAX_LABS;

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'name'     => (string) ($row['name'] ?? ''),
                    'value'    => (string) ($row['value'] ?? ''),
                    'units'    => (string) ($row['units'] ?? ''),
                    'range'    => isset($row['range']) && $row['range'] !== '' ? (string) $row['range'] : null,
                    'abnormal' => isset($row['abnormal']) && $row['abnormal'] !== '' ? (string) $row['abnormal'] : null,
                    'date'     => isset($row['date']) && $row['date'] !== '' ? (string) $row['date'] : null,
                ];
            },
            $rows
        );
    }

    /**
     * Loads all option_id → title pairs for a given list_id from list_options.
     *
     * @return array<string, string>
     */
    protected function fetchListOptionLabels(string $listId): array
    {
        $sql  = 'SELECT option_id, title FROM list_options WHERE list_id = ?';
        /** @var list<array<string, mixed>> $rows */
        $rows   = QueryUtils::fetchRecords($sql, [$listId]);
        $labels = [];
        foreach ($rows as $row) {
            $labels[(string) ($row['option_id'] ?? '')] = (string) ($row['title'] ?? '');
        }
        return $labels;
    }
}
