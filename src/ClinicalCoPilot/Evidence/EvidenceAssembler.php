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

    /** Maximum number of recent procedure orders to surface in the briefing. */
    private const MAX_PROCEDURES = 10;

    /**
     * Maximum number of vitals readings retained per measure for trend analysis.
     * Five is the smallest window that lets us compare "latest 3" against "the
     * two before that" while still being short enough to keep the prompt
     * compact.
     */
    private const MAX_VITAL_READINGS = 5;

    /**
     * Minimum percent change between the oldest and newest of the latest 3
     * readings before a measure is classified as 'up' or 'down'. Anything
     * below this band is reported as 'stable'. 10% is conservative — it
     * skips noise but still catches a 130 → 145 mmHg systolic rise.
     */
    private const VITAL_TREND_CHANGE_THRESHOLD = 0.10;

    /**
     * Phase 1 evidence types feature flag. Default-on (1): the four new slices
     * (immunizations, family history, social history, procedures) are real-world
     * useful and there is no reason to gate them by default. Set to '0' to skip
     * all four fetchers (they return empty list / null and no DB queries fire).
     */
    private const FEATURE_FLAG_PHASE1 = 'COPILOT_PHASE1_EVIDENCE_ENABLED';

    /**
     * First-degree relations recognized by the family-history slice. Maps each
     * `history_data.history_*` longtext column suffix to a human-readable
     * relation label. Only first- and second-degree are captured at v1.
     *
     * @var array<string, string>
     */
    private const FAMILY_HISTORY_RELATIONS = [
        'mother'    => 'mother',
        'father'    => 'father',
        'siblings'  => 'sibling',
        'offspring' => 'child',
        'spouse'    => 'spouse',
    ];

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
     * Returns true when Phase 1 evidence types are enabled. Default-on (1).
     */
    protected function isPhase1Enabled(): bool
    {
        $raw = getenv(self::FEATURE_FLAG_PHASE1);
        if ($raw === false || $raw === '') {
            return true;
        }
        return $raw !== '0' && strtolower($raw) !== 'false' && strtolower($raw) !== 'off';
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

        $phase1 = $this->isPhase1Enabled();
        [$ageYears, $sex] = $this->fetchPatientAgeAndSex($pid);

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
            immunizations: $phase1 ? $this->fetchImmunizations($pid) : [],
            familyHistory: $phase1 ? $this->fetchFamilyHistory($pid) : [],
            socialHistory: $phase1 ? $this->fetchSocialHistory($pid) : null,
            procedures:    $phase1 ? $this->fetchProcedures($pid) : [],
            patientAgeYears: $ageYears,
            patientSex: $sex,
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
     * Fetches the last MAX_VITAL_READINGS vitals records for the patient and
     * folds them into a single VitalsRecord with per-measure series and trend
     * classification.
     *
     * Backward compatibility: the top-level scalar fields (`bps`, `bpd`,
     * `pulse`, `weight`, `BMI`, `temperature`, `date`) hold the LATEST value so
     * existing verifier code (BP severity rule, freshness rule) continues to
     * work without change. The new fields are additive.
     *
     * Returns null when no vitals have been recorded at all.
     *
     * @return array{
     *     date: string|null,
     *     bps: int|null,
     *     bpd: int|null,
     *     weight: float|null,
     *     BMI: float|null,
     *     pulse: int|null,
     *     temperature: float|null,
     *     bps_series: list<array{date: string|null, value: float|int|null}>,
     *     bpd_series: list<array{date: string|null, value: float|int|null}>,
     *     weight_series: list<array{date: string|null, value: float|int|null}>,
     *     bmi_series: list<array{date: string|null, value: float|int|null}>,
     *     pulse_series: list<array{date: string|null, value: float|int|null}>,
     *     temperature_series: list<array{date: string|null, value: float|int|null}>,
     *     trend: array{
     *         bp: 'up'|'down'|'stable'|'insufficient_data',
     *         weight: 'up'|'down'|'stable'|'insufficient_data',
     *         bmi: 'up'|'down'|'stable'|'insufficient_data',
     *         pulse: 'up'|'down'|'stable'|'insufficient_data',
     *         temperature: 'up'|'down'|'stable'|'insufficient_data'
     *     }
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
                LIMIT " . self::MAX_VITAL_READINGS;

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return $this->buildVitalsFromRows($rows);
    }

    /**
     * Builds the structured VitalsRecord (top-level latest scalars + per-measure
     * series + per-measure trend) from raw form_vitals rows already ordered
     * newest-first. Extracted as a protected method so isolated tests can
     * exercise the trend classifier without a live DB.
     *
     * @param list<array<string, mixed>> $rows newest-first
     * @return array{
     *     date: string|null,
     *     bps: int|null,
     *     bpd: int|null,
     *     weight: float|null,
     *     BMI: float|null,
     *     pulse: int|null,
     *     temperature: float|null,
     *     bps_series: list<array{date: string|null, value: float|int|null}>,
     *     bpd_series: list<array{date: string|null, value: float|int|null}>,
     *     weight_series: list<array{date: string|null, value: float|int|null}>,
     *     bmi_series: list<array{date: string|null, value: float|int|null}>,
     *     pulse_series: list<array{date: string|null, value: float|int|null}>,
     *     temperature_series: list<array{date: string|null, value: float|int|null}>,
     *     trend: array{
     *         bp: 'up'|'down'|'stable'|'insufficient_data',
     *         weight: 'up'|'down'|'stable'|'insufficient_data',
     *         bmi: 'up'|'down'|'stable'|'insufficient_data',
     *         pulse: 'up'|'down'|'stable'|'insufficient_data',
     *         temperature: 'up'|'down'|'stable'|'insufficient_data'
     *     }
     * }|null
     */
    protected function buildVitalsFromRows(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }

        $bpsSeries  = [];
        $bpdSeries  = [];
        $weightSer  = [];
        $bmiSeries  = [];
        $pulseSer   = [];
        $tempSeries = [];

        foreach ($rows as $row) {
            $date = isset($row['date']) && $row['date'] !== '' ? (string) $row['date'] : null;
            $bpsSeries[]  = ['date' => $date, 'value' => self::scalarOrNullInt($row['bps'] ?? null)];
            $bpdSeries[]  = ['date' => $date, 'value' => self::scalarOrNullInt($row['bpd'] ?? null)];
            $weightSer[]  = ['date' => $date, 'value' => self::scalarOrNullFloat($row['weight'] ?? null)];
            $bmiSeries[]  = ['date' => $date, 'value' => self::scalarOrNullFloat($row['BMI'] ?? null)];
            $pulseSer[]   = ['date' => $date, 'value' => self::scalarOrNullInt($row['pulse'] ?? null)];
            $tempSeries[] = ['date' => $date, 'value' => self::scalarOrNullFloat($row['temperature'] ?? null)];
        }

        $latest = $rows[0];

        return [
            'date'        => isset($latest['date']) && $latest['date'] !== '' ? (string) $latest['date'] : null,
            'bps'         => self::scalarOrNullInt($latest['bps'] ?? null),
            'bpd'         => self::scalarOrNullInt($latest['bpd'] ?? null),
            'weight'      => self::scalarOrNullFloat($latest['weight'] ?? null),
            'BMI'         => self::scalarOrNullFloat($latest['BMI'] ?? null),
            'pulse'       => self::scalarOrNullInt($latest['pulse'] ?? null),
            'temperature' => self::scalarOrNullFloat($latest['temperature'] ?? null),
            'bps_series'  => $bpsSeries,
            'bpd_series'  => $bpdSeries,
            'weight_series' => $weightSer,
            'bmi_series'  => $bmiSeries,
            'pulse_series' => $pulseSer,
            'temperature_series' => $tempSeries,
            'trend' => [
                // BP is classified on systolic — the dominant driver of risk.
                'bp'          => self::classifyTrend($bpsSeries),
                'weight'      => self::classifyTrend($weightSer),
                'bmi'         => self::classifyTrend($bmiSeries),
                'pulse'       => self::classifyTrend($pulseSer),
                'temperature' => self::classifyTrend($tempSeries),
            ],
        ];
    }

    /**
     * Classifies the trend of a series given as newest-first
     * `[{date, value}, ...]`.
     *
     * Returns 'insufficient_data' unless the latest 3 entries all have a
     * non-null numeric value. When 3+ valid entries exist, compares the
     * newest value to the third-newest value and reports
     * 'up' / 'down' / 'stable' based on `VITAL_TREND_CHANGE_THRESHOLD`.
     *
     * @param list<array{date: string|null, value: float|int|null}> $series
     * @return 'up'|'down'|'stable'|'insufficient_data'
     */
    protected static function classifyTrend(array $series): string
    {
        $valid = [];
        foreach ($series as $point) {
            $value = $point['value'];
            if (is_int($value) || is_float($value)) {
                $valid[] = (float) $value;
                if (count($valid) === 3) {
                    break;
                }
            }
        }
        if (count($valid) < 3) {
            return 'insufficient_data';
        }

        $newest = $valid[0];
        $oldest = $valid[2];
        if ($oldest === 0.0) {
            // Avoid division-by-zero. A baseline of 0 in a vitals stream is
            // not clinically meaningful; report stable rather than fabricate a
            // direction from a degenerate baseline.
            return 'stable';
        }
        $ratio = abs($newest - $oldest) / abs($oldest);
        if ($ratio < self::VITAL_TREND_CHANGE_THRESHOLD) {
            return 'stable';
        }
        return $newest > $oldest ? 'up' : 'down';
    }

    /**
     * @param mixed $value
     */
    private static function scalarOrNullInt($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        return null;
    }

    /**
     * @param mixed $value
     */
    private static function scalarOrNullFloat($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        return null;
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
     * Returns [ageInYears, sex] for the given patient.
     *
     * Age is computed from DOB at assembly time so the chart data block can
     * include the patient's current age without exposing the actual DOB (PII).
     * Returns [null, sex] when DOB is absent or unparseable; [null, null] when both are missing.
     *
     * @return array{?int, ?string}
     */
    protected function fetchPatientAgeAndSex(int $pid): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT DOB, sex FROM patient_data WHERE pid = ? LIMIT 1',
            [$pid],
        );

        if (empty($rows) || !is_array($rows[0])) {
            return [null, null];
        }

        $row = $rows[0];
        $sex = is_string($row['sex'] ?? null) && $row['sex'] !== '' ? $row['sex'] : null;

        $dobRaw = $row['DOB'] ?? null;
        if (!is_string($dobRaw) || $dobRaw === '' || $dobRaw === '0000-00-00') {
            return [null, $sex];
        }

        try {
            $dob = new \DateTimeImmutable($dobRaw);
            $now = $this->clock->now();
            $age = (int) $dob->diff($now)->y;
        } catch (\Throwable) {
            return [null, $sex];
        }

        return [$age, $sex];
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
     * Fetches the most recent administration of each CVX vaccine for the patient.
     *
     * Strategy: SELECT all immunizations for the pid; deduplicate by cvx_code
     * keeping only the most-recent administration per CVX. Rows without a
     * cvx_code are kept verbatim (orphan branding/freeform entries). Order is
     * newest-first by `administered_date`.
     *
     * Note: `vaccine_name_at_admin` is not a column in OpenEMR's `immunizations`
     * table; the descriptive name is reached by joining `codes` on cvx_code, but
     * the verifier does not require that — we surface CVX + free-text note here
     * and rely on the prompt section's CVX label to disambiguate. The compressor
     * collapses older same-CVX rows into a summary row.
     *
     * @return list<array{
     *     id: int,
     *     cvx: string|null,
     *     name: string,
     *     date: string|null,
     *     note: string|null
     * }>
     */
    protected function fetchImmunizations(int $pid): array
    {
        $sql = "SELECT
                    i.id,
                    i.cvx_code  AS cvx,
                    i.administered_date,
                    i.note
                FROM immunizations i
                WHERE i.patient_id = ?
                  AND (i.added_erroneously IS NULL OR i.added_erroneously = 0)
                ORDER BY i.administered_date DESC, i.id DESC";

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return $this->dedupeImmunizationsByCvx($rows);
    }

    /**
     * Reduces raw immunization rows to the most-recent administration per CVX.
     * Rows without a cvx_code are passed through (orphan branding/freeform
     * entries). Input must already be ordered newest-first by
     * `administered_date`. Extracted as a protected method so tests can drive
     * it with synthetic input without a live DB.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *     id: int,
     *     cvx: string|null,
     *     name: string,
     *     date: string|null,
     *     note: string|null
     * }>
     */
    protected function dedupeImmunizationsByCvx(array $rows): array
    {
        $seenCvx = [];
        $kept = [];
        foreach ($rows as $row) {
            $cvxRaw = $row['cvx'] ?? null;
            $cvx = (is_string($cvxRaw) && $cvxRaw !== '') ? $cvxRaw : null;
            if ($cvx !== null) {
                if (isset($seenCvx[$cvx])) {
                    continue;
                }
                $seenCvx[$cvx] = true;
            }
            $kept[] = [
                'id'   => (int) ($row['id'] ?? 0),
                'cvx'  => $cvx,
                // Descriptive name not surfaced by this fetcher (requires codes JOIN);
                // we leave 'name' empty so the renderer falls back to the CVX label.
                'name' => '',
                'date' => isset($row['administered_date']) && $row['administered_date'] !== '' ? (string) $row['administered_date'] : null,
                'note' => isset($row['note']) && $row['note'] !== '' ? (string) $row['note'] : null,
            ];
        }
        return $kept;
    }

    /**
     * Fetches the structured family-history rows for the patient.
     *
     * OpenEMR stores family history denormalized in `history_data` as a set of
     * longtext columns: `history_mother`, `history_father`, `history_siblings`,
     * `history_offspring`, `history_spouse`. There is no per-condition
     * structured row in the legacy schema. We expose what exists: one row per
     * non-empty relation column, with the free-text body as `condition`.
     *
     * Empty/null free-text columns are skipped — most charts have sparse family
     * history, so a typical patient yields zero rows here. Age-of-onset and
     * deceased-age are not separately structured in `history_data`; we expose
     * them as null so the prompt renders only the relation + condition body.
     *
     * @return list<array{
     *     relation: string,
     *     condition: string,
     *     age_of_onset: string|null,
     *     deceased_age: string|null
     * }>
     */
    protected function fetchFamilyHistory(int $pid): array
    {
        $columnList = [];
        foreach (array_keys(self::FAMILY_HISTORY_RELATIONS) as $col) {
            $columnList[] = '`history_' . $col . '`';
        }
        $sql = 'SELECT ' . implode(', ', $columnList) . '
                FROM history_data
                WHERE pid = ?
                ORDER BY `date` DESC, id DESC
                LIMIT 1';

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return $this->reshapeFamilyHistoryRow($rows === [] ? null : $rows[0]);
    }

    /**
     * Reshapes a single `history_data` row into structured family-history
     * records, one per non-empty relation column. Extracted as a protected
     * method so tests can drive it with synthetic input without a live DB.
     *
     * @param array<string, mixed>|null $row
     * @return list<array{
     *     relation: string,
     *     condition: string,
     *     age_of_onset: string|null,
     *     deceased_age: string|null
     * }>
     */
    protected function reshapeFamilyHistoryRow(?array $row): array
    {
        if ($row === null) {
            return [];
        }
        $records = [];
        foreach (self::FAMILY_HISTORY_RELATIONS as $colSuffix => $relationLabel) {
            $key = 'history_' . $colSuffix;
            $value = $row[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $records[] = [
                'relation'     => $relationLabel,
                'condition'    => trim($value),
                'age_of_onset' => null,
                'deceased_age' => null,
            ];
        }
        return $records;
    }

    /**
     * Fetches the most recent social-history snapshot for the patient.
     *
     * OpenEMR's `history_data` table holds at most one row per pid in practice
     * (it is a 1:1 demographic-style record); however the schema does not
     * enforce that, so we ORDER BY date/id DESC and LIMIT 1 to be safe.
     *
     * Returns null when the patient has no history_data row at all.
     *
     * @return array{
     *     tobacco_status: string|null,
     *     alcohol_status: string|null,
     *     drugs_status: string|null,
     *     occupation: string|null,
     *     exercise: string|null,
     *     last_updated: string|null
     * }|null
     */
    protected function fetchSocialHistory(int $pid): ?array
    {
        // Note: `occupation` is not a column on `history_data`; OpenEMR stores
        // occupation on `patient_data.occupation`. We pull it via a left join
        // on patient_data.pid so a patient with no history_data row but with
        // occupation on file still surfaces a partial social-history record.
        $sql = 'SELECT
                    h.tobacco,
                    h.alcohol,
                    h.recreational_drugs,
                    h.exercise_patterns,
                    h.`date` AS last_updated,
                    pd.occupation
                FROM patient_data pd
                LEFT JOIN history_data h ON h.pid = pd.pid
                WHERE pd.pid = ?
                ORDER BY h.`date` DESC, h.id DESC
                LIMIT 1';

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return $this->reshapeSocialHistoryRow($rows === [] ? null : $rows[0]);
    }

    /**
     * Reshapes a single joined patient_data + history_data row into the
     * structured social-history snapshot. Returns null when the patient has no
     * row at all OR when every relevant field is empty (renderers should
     * suppress the section). Extracted as a protected method so tests can
     * drive it with synthetic input without a live DB.
     *
     * @param array<string, mixed>|null $row
     * @return array{
     *     tobacco_status: string|null,
     *     alcohol_status: string|null,
     *     drugs_status: string|null,
     *     occupation: string|null,
     *     exercise: string|null,
     *     last_updated: string|null
     * }|null
     */
    protected function reshapeSocialHistoryRow(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        $tobacco    = isset($row['tobacco']) && is_string($row['tobacco']) && $row['tobacco'] !== '' ? $row['tobacco'] : null;
        $alcohol    = isset($row['alcohol']) && is_string($row['alcohol']) && $row['alcohol'] !== '' ? $row['alcohol'] : null;
        $drugs      = isset($row['recreational_drugs']) && is_string($row['recreational_drugs']) && $row['recreational_drugs'] !== '' ? $row['recreational_drugs'] : null;
        $exercise   = isset($row['exercise_patterns']) && is_string($row['exercise_patterns']) && $row['exercise_patterns'] !== '' ? $row['exercise_patterns'] : null;
        $occupation = isset($row['occupation']) && is_string($row['occupation']) && $row['occupation'] !== '' ? $row['occupation'] : null;
        $updated    = isset($row['last_updated']) && $row['last_updated'] !== '' ? (string) $row['last_updated'] : null;

        // If every field is null, the row is effectively empty — return null
        // to signal "nothing on file" so renderers can suppress the section.
        if (
            $tobacco === null && $alcohol === null && $drugs === null
            && $exercise === null && $occupation === null
        ) {
            return null;
        }

        return [
            'tobacco_status' => $tobacco,
            'alcohol_status' => $alcohol,
            'drugs_status'   => $drugs,
            'occupation'     => $occupation,
            'exercise'       => $exercise,
            'last_updated'   => $updated,
        ];
    }

    /**
     * Fetches the last 10 procedure orders + their report status for the patient.
     *
     * Joins `procedure_order` → `procedure_order_code` (1:1 for the primary
     * code) → `procedure_report` (LEFT — order may have no report yet) so a
     * pending order is still visible.
     *
     * @return list<array{
     *     procedure_name: string,
     *     ordered_date: string|null,
     *     result_status: string|null,
     *     report_date: string|null
     * }>
     */
    protected function fetchProcedures(int $pid): array
    {
        $sql = "SELECT
                    poc.procedure_name,
                    po.date_ordered,
                    pr.report_status,
                    pr.date_report
                FROM procedure_order po
                LEFT JOIN procedure_order_code poc
                    ON poc.procedure_order_id = po.procedure_order_id
                LEFT JOIN procedure_report pr
                    ON pr.procedure_order_id = po.procedure_order_id
                WHERE po.patient_id = ?
                  AND po.activity = 1
                ORDER BY po.date_ordered DESC, po.procedure_order_id DESC
                LIMIT " . self::MAX_PROCEDURES;

        /** @var list<array<string, mixed>> $rows */
        $rows = QueryUtils::fetchRecords($sql, [$pid]);

        return $this->reshapeProcedureRows($rows);
    }

    /**
     * Reshapes raw procedure-order joined rows into the structured procedures
     * slice. Caller is responsible for ordering and limiting (the SQL fetcher
     * already orders newest-first and caps at MAX_PROCEDURES). Extracted as a
     * protected method so tests can drive it with synthetic input.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *     procedure_name: string,
     *     ordered_date: string|null,
     *     result_status: string|null,
     *     report_date: string|null
     * }>
     */
    protected function reshapeProcedureRows(array $rows): array
    {
        return array_map(
            /** @param array<string, mixed> $row */
            static function (array $row): array {
                return [
                    'procedure_name' => (string) ($row['procedure_name'] ?? ''),
                    'ordered_date'   => isset($row['date_ordered']) && $row['date_ordered'] !== '' ? (string) $row['date_ordered'] : null,
                    'result_status'  => isset($row['report_status']) && $row['report_status'] !== '' ? (string) $row['report_status'] : null,
                    'report_date'    => isset($row['date_report']) && $row['date_report'] !== '' ? (string) $row['date_report'] : null,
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
