<?php

/**
 * ExtractedFactsSource — V8d adapter that pipes facts extracted from uploaded
 * documents (lab PDFs, intake forms) into the W1 EvidenceBundle.
 *
 * Pattern: decorator. Wraps an inner EvidenceSourceInterface (the chart-side
 * source returned by EvidenceSourceFactory), delegates the chart fetch, then
 * concatenates extracted-facts slices onto the bundle BEFORE returning.
 *
 * Slot mapping (locked for v1):
 *  - lab_pdf row    → each `tests[]` entry → an entry in `labs`
 *  - intake_form    → `current_medications` → `medications`
 *                   → `allergies`           → `allergies`
 *                   → `active_problems`     → `problems`
 *                   → `family_history`      → `familyHistory`
 *
 * The slot shapes match the canonical phpstan-types in EvidenceBundle so the
 * downstream verifier and renderer code consume them without per-source
 * narrowing. Citation metadata is preserved on each entry under the
 * `_extracted_meta` key (extracted_meta is intentionally additive and ignored
 * by existing verifier rules; W2 verification surfaces it via the W2 path).
 *
 * Temporal layering (D13 — most-recent wins per concept) is NOT this class's
 * concern; the assembler/verification layer dedupes by concept across the
 * concatenated list. Here we simply append, preserving the order of the
 * inner chart source and then extracted-facts rows newest-first.
 *
 * Failure model:
 *  - Inner source throw → propagate (chart fetch is load-bearing).
 *  - DB read of copilot_extracted_facts fails → log + return inner bundle
 *    unchanged (extracted facts are an enrichment, not a hard requirement).
 *  - Per-row JSON decode failure → log + skip that row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @phpstan-import-type AllergyRecord       from EvidenceBundle as AllergyEntry
 * @phpstan-import-type FamilyHistoryRecord from EvidenceBundle as FamilyEntry
 * @phpstan-import-type LabRecord           from EvidenceBundle as LabEntry
 * @phpstan-import-type MedicationRecord    from EvidenceBundle as MedicationEntry
 * @phpstan-import-type ProblemRecord       from EvidenceBundle as ProblemEntry
 */
final class ExtractedFactsSource implements EvidenceSourceInterface
{
    private const TABLE = 'copilot_extracted_facts';

    public function __construct(
        private readonly EvidenceSourceInterface $inner,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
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

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        $chart = $this->inner->assembleForPatient($pid);

        $rows = $this->fetchExtractedRows($pid);
        if ($rows === []) {
            return $chart;
        }

        /** @var list<MedicationEntry>    $extraMeds */
        $extraMeds      = [];
        /** @var list<AllergyEntry>       $extraAllergies */
        $extraAllergies = [];
        /** @var list<ProblemEntry>       $extraProblems */
        $extraProblems  = [];
        /** @var list<LabEntry>           $extraLabs */
        $extraLabs      = [];
        /** @var list<FamilyEntry> $extraFamily */
        $extraFamily    = [];

        foreach ($rows as $row) {
            $facts = $this->factsFromRow($row);
            if ($facts === null) {
                continue;
            }

            if ($facts->docType === ExtractedFacts::DOC_TYPE_LAB_PDF) {
                foreach ($this->projectLabTests($facts) as $entry) {
                    $extraLabs[] = $entry;
                }
                continue;
            }

            if ($facts->docType === ExtractedFacts::DOC_TYPE_INTAKE_FORM) {
                foreach ($this->projectIntakeMedications($facts) as $entry) {
                    $extraMeds[] = $entry;
                }
                foreach ($this->projectIntakeAllergies($facts) as $entry) {
                    $extraAllergies[] = $entry;
                }
                foreach ($this->projectIntakeProblems($facts) as $entry) {
                    $extraProblems[] = $entry;
                }
                foreach ($this->projectIntakeFamilyHistory($facts) as $entry) {
                    $extraFamily[] = $entry;
                }
            }
        }

        return new EvidenceBundle(
            pid:             $chart->pid,
            medications:     array_merge($chart->medications, $extraMeds),
            allergies:       array_merge($chart->allergies, $extraAllergies),
            encounters:      $chart->encounters,
            notes:           $chart->notes,
            problems:        array_merge($chart->problems, $extraProblems),
            vitals:          $chart->vitals,
            reminders:       $chart->reminders,
            labs:            array_merge($chart->labs, $extraLabs),
            assembledAt:     $chart->assembledAt,
            immunizations:   $chart->immunizations,
            familyHistory:   array_merge($chart->familyHistory, $extraFamily),
            socialHistory:   $chart->socialHistory,
            procedures:      $chart->procedures,
            patientAgeYears: $chart->patientAgeYears,
            patientSex:      $chart->patientSex,
        );
    }

    /**
     * Fetches all extracted-facts rows for the pid, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchExtractedRows(int $pid): array
    {
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = QueryUtils::fetchRecords(
                'SELECT pdf_hash, doc_type, document_id, prompt_version, model_id,'
                . ' extracted_json, fact_count, has_ambiguity, extracted_at'
                . ' FROM ' . self::TABLE
                . ' WHERE pid = ?'
                . ' ORDER BY extracted_at DESC, id DESC',
                [$pid],
                noLog: true,
            );
            return $rows;
        } catch (\RuntimeException $e) {
            // QueryUtils throws SqlQueryException (extends \RuntimeException);
            // matches the BriefingCache narrowing pattern.
            $this->logger->warning(
                'ExtractedFactsSource: read failed; bundle returned without extracted facts',
                ['exception' => $e],
            );
            return [];
        }
    }

    /**
     * Reconstructs an ExtractedFacts DTO from a raw DB row, or null if the row
     * is unusable (bad JSON, missing fields, schema rejection by the DTO).
     *
     * @param array<string, mixed> $row
     */
    private function factsFromRow(array $row): ?ExtractedFacts
    {
        $hashRaw  = $row['pdf_hash']   ?? null;
        $typeRaw  = $row['doc_type']   ?? null;
        $jsonRaw  = $row['extracted_json'] ?? null;
        if (!is_string($hashRaw) || !is_string($typeRaw) || !is_string($jsonRaw)) {
            return null;
        }
        if (
            $typeRaw !== ExtractedFacts::DOC_TYPE_LAB_PDF
            && $typeRaw !== ExtractedFacts::DOC_TYPE_INTAKE_FORM
        ) {
            return null;
        }

        /** @var mixed $payloadRaw */
        $payloadRaw = json_decode($jsonRaw, true);
        if (!is_array($payloadRaw)) {
            return null;
        }
        /** @var array<string, mixed> $payload */
        $payload = $payloadRaw;

        $documentId    = is_numeric($row['document_id'] ?? null) ? (int) $row['document_id'] : 0;
        $promptVersion = is_string($row['prompt_version'] ?? null) ? (string) $row['prompt_version'] : 'v1';
        $modelId       = is_string($row['model_id'] ?? null) ? (string) $row['model_id'] : 'unknown';
        $factCount     = is_numeric($row['fact_count'] ?? null) ? (int) $row['fact_count'] : 0;
        $hasAmbiguity  = (bool) ($row['has_ambiguity'] ?? false);
        $extractedAtRaw = is_string($row['extracted_at'] ?? null) ? (string) $row['extracted_at'] : 'now';

        try {
            $extractedAt = new \DateTimeImmutable($extractedAtRaw, new \DateTimeZone('UTC'));
        } catch (\DateMalformedStringException) {
            // PHP 8.3+: bad date string surfaces as this specific subclass.
            // Older minor versions emit a plain \Exception here, but PHP 8.5
            // (the production runtime) is well into the
            // DateMalformedStringException era. Falling back to a sentinel
            // beats letting the row tank the whole bundle.
            $extractedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        try {
            return new ExtractedFacts(
                docType:       $typeRaw,
                sourceDocHash: $hashRaw,
                documentId:    $documentId,
                payload:       $payload,
                promptVersion: $promptVersion,
                modelId:       $modelId,
                extractedAt:   $extractedAt,
                cacheHit:      true,
                inputTokens:   0,
                outputTokens:  0,
                latencyMs:     0.0,
                costUsd:       0.0,
                factCount:     $factCount,
                hasAmbiguity:  $hasAmbiguity,
            );
        } catch (\DomainException $e) {
            $this->logger->warning(
                'ExtractedFactsSource: skipping row that failed DTO validation',
                ['exception' => $e],
            );
            return null;
        }
    }

    /**
     * Projects a lab_pdf ExtractedFacts into LabRecord-shaped entries.
     *
     * @return list<LabEntry>
     */
    private function projectLabTests(ExtractedFacts $facts): array
    {
        $sourceDate = $this->labSpecimenDate($facts);
        $out = [];
        foreach ($facts->labTests() as $test) {
            $name = isset($test['test_name']) && is_string($test['test_name']) ? $test['test_name'] : '';
            if ($name === '') {
                continue;
            }
            $value = $test['value'] ?? null;
            if (is_int($value) || is_float($value)) {
                $valueStr = (string) $value;
            } elseif (is_string($value)) {
                $valueStr = $value;
            } else {
                $valueStr = '';
            }
            $unit  = isset($test['unit']) && is_string($test['unit']) ? $test['unit'] : '';
            $range = isset($test['reference_range']) && is_string($test['reference_range']) && $test['reference_range'] !== ''
                ? $test['reference_range']
                : null;
            $abnormal = isset($test['abnormal_flag']) && is_string($test['abnormal_flag']) && $test['abnormal_flag'] !== ''
                ? $test['abnormal_flag']
                : null;
            $citation = $this->normaliseCitation(
                isset($test['citation']) && is_array($test['citation']) ? $test['citation'] : null,
            );

            $out[] = [
                'name'           => $name,
                'value'          => $valueStr,
                'units'          => $unit,
                'range'          => $range,
                'abnormal'       => $abnormal,
                'date'           => $sourceDate,
                '_extracted_meta' => [
                    'source'        => 'extracted_facts',
                    'doc_type'      => $facts->docType,
                    'document_id'   => $facts->documentId,
                    'pdf_hash'      => $facts->sourceDocHash,
                    'citation'      => $citation,
                ],
            ];
        }
        return $out;
    }

    /**
     * Coerces a possibly-null citation array to a string-keyed array, or
     * null. The W2 schema guarantees string keys, but PHP's `is_array`
     * narrowing yields `array<int|string, mixed>` which the bundle's
     * `array<string, mixed>` shape rejects without normalisation.
     *
     * @param array<int|string, mixed>|null $citation
     * @return array<string, mixed>|null
     */
    private function normaliseCitation(?array $citation): ?array
    {
        if ($citation === null) {
            return null;
        }
        $out = [];
        foreach ($citation as $key => $value) {
            $out[(string) $key] = $value;
        }
        return $out;
    }

    /**
     * Pulls the specimen.collected_date from a lab_pdf payload, or null.
     */
    private function labSpecimenDate(ExtractedFacts $facts): ?string
    {
        $specimen = $facts->payload['specimen'] ?? null;
        if (!is_array($specimen)) {
            return null;
        }
        $date = $specimen['collected_date'] ?? null;
        return is_string($date) && $date !== '' ? $date : null;
    }

    /**
     * Projects intake_form medications into MedicationRecord-shaped entries.
     *
     * @return list<MedicationEntry>
     */
    private function projectIntakeMedications(ExtractedFacts $facts): array
    {
        $list = $facts->payload['current_medications'] ?? [];
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = isset($row['name']) && is_string($row['name']) ? $row['name'] : '';
            if ($name === '') {
                continue;
            }
            $dose      = isset($row['dose']) && is_string($row['dose']) && $row['dose'] !== '' ? $row['dose'] : null;
            $route     = isset($row['route_frequency']) && is_string($row['route_frequency']) && $row['route_frequency'] !== ''
                ? $row['route_frequency']
                : null;
            $started   = isset($row['started']) && is_string($row['started']) && $row['started'] !== '' ? $row['started'] : null;
            $citation  = $this->normaliseCitation(isset($row['citation']) && is_array($row['citation']) ? $row['citation'] : null);

            $out[] = [
                'id'       => 0,
                'title'    => $name,
                'begdate'  => $started,
                'enddate'  => null,
                'dosage'   => $dose,
                'route'    => $route,
                'size'     => null,
                'interval' => null,
                'drug_id'  => null,
                'active'   => 1,
                '_extracted_meta' => [
                    'source'      => 'extracted_facts',
                    'doc_type'    => $facts->docType,
                    'document_id' => $facts->documentId,
                    'pdf_hash'    => $facts->sourceDocHash,
                    'citation'    => $citation,
                ],
            ];
        }
        return $out;
    }

    /**
     * Projects intake_form allergies into AllergyRecord-shaped entries.
     *
     * @return list<AllergyEntry>
     */
    private function projectIntakeAllergies(ExtractedFacts $facts): array
    {
        $list = $facts->payload['allergies'] ?? [];
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $substance = isset($row['substance']) && is_string($row['substance']) ? $row['substance'] : '';
            if ($substance === '') {
                continue;
            }
            $reaction  = isset($row['reaction']) && is_string($row['reaction']) && $row['reaction'] !== '' ? $row['reaction'] : null;
            $severity  = isset($row['severity']) && is_string($row['severity']) && $row['severity'] !== '' ? $row['severity'] : null;
            $ambiguous = (bool) ($row['ambiguity_flag'] ?? false);
            $citation  = $this->normaliseCitation(isset($row['citation']) && is_array($row['citation']) ? $row['citation'] : null);

            $out[] = [
                'id'                  => 0,
                'title'               => $substance,
                'begdate'             => null,
                'enddate'             => null,
                'reaction'            => $reaction,
                'reaction_title'      => $reaction,
                'severity'            => $severity,
                // Ambiguous allergies are NOT auto-confirmed; surface as
                // unverified so the verification layer can flag for clinician
                // review (PostGenerationValidator's safe_refusal rubric).
                'verification_status' => $ambiguous ? 'unconfirmed' : null,
                '_extracted_meta'     => [
                    'source'         => 'extracted_facts',
                    'doc_type'       => $facts->docType,
                    'document_id'    => $facts->documentId,
                    'pdf_hash'       => $facts->sourceDocHash,
                    'ambiguity_flag' => $ambiguous,
                    'citation'       => $citation,
                ],
            ];
        }
        return $out;
    }

    /**
     * Projects intake_form active_problems into ProblemRecord-shaped entries.
     *
     * @return list<ProblemEntry>
     */
    private function projectIntakeProblems(ExtractedFacts $facts): array
    {
        $list = $facts->payload['active_problems'] ?? [];
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $condition = isset($row['condition']) && is_string($row['condition']) ? $row['condition'] : '';
            if ($condition === '') {
                continue;
            }
            $onset    = isset($row['onset']) && is_string($row['onset']) && $row['onset'] !== '' ? $row['onset'] : null;
            $icd10    = isset($row['icd10_code']) && is_string($row['icd10_code']) && $row['icd10_code'] !== '' ? $row['icd10_code'] : null;
            $citation = $this->normaliseCitation(isset($row['citation']) && is_array($row['citation']) ? $row['citation'] : null);

            $out[] = [
                'id'        => 0,
                'title'     => $condition,
                'begdate'   => $onset,
                'enddate'   => null,
                'diagnosis' => $icd10,
                'activity'  => 1,
                '_extracted_meta' => [
                    'source'      => 'extracted_facts',
                    'doc_type'    => $facts->docType,
                    'document_id' => $facts->documentId,
                    'pdf_hash'    => $facts->sourceDocHash,
                    'citation'    => $citation,
                ],
            ];
        }
        return $out;
    }

    /**
     * Projects intake_form family_history into FamilyHistoryRecord-shaped entries.
     *
     * @return list<FamilyEntry>
     */
    private function projectIntakeFamilyHistory(ExtractedFacts $facts): array
    {
        $list = $facts->payload['family_history'] ?? [];
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $relation  = isset($row['relation']) && is_string($row['relation']) ? $row['relation'] : '';
            $condition = isset($row['condition']) && is_string($row['condition']) ? $row['condition'] : '';
            if ($relation === '' || $condition === '') {
                continue;
            }
            $onsetAge   = isset($row['onset_age']) && is_int($row['onset_age']) ? (string) $row['onset_age'] : null;
            $citation   = $this->normaliseCitation(isset($row['citation']) && is_array($row['citation']) ? $row['citation'] : null);

            $out[] = [
                'relation'     => $relation,
                'condition'    => $condition,
                'age_of_onset' => $onsetAge,
                'deceased_age' => null,
                '_extracted_meta' => [
                    'source'      => 'extracted_facts',
                    'doc_type'    => $facts->docType,
                    'document_id' => $facts->documentId,
                    'pdf_hash'    => $facts->sourceDocHash,
                    'citation'    => $citation,
                ],
            ];
        }
        return $out;
    }
}
