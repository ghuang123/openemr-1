<?php

/**
 * FhirObservationProjector — projects ExtractedFacts (lab_pdf) into FHIR
 * Observations, one per test row.
 *
 * The projection is pure: same ExtractedFacts → same list. No DB writes; the
 * source of truth is `copilot_extracted_facts`. This keeps the round-trip
 * traceable (no second authoritative store) while still letting the briefing
 * UI and eval rubric consume FHIR-shaped data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Fhir;

use OpenEMR\ClinicalCoPilot\W2\Dto\Citation;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

final class FhirObservationProjector
{
    /**
     * @return list<FhirObservation>
     */
    public function project(ExtractedFacts $facts): array
    {
        if ($facts->docType !== ExtractedFacts::DOC_TYPE_LAB_PDF) {
            // Intake forms don't produce Observations in MVP; their data lands
            // in Conditions/AllergyIntolerance/MedicationStatement projections,
            // which are V4+ scope.
            return [];
        }

        $derivedFrom = 'DocumentReference/' . $facts->documentId;
        $effective   = $this->extractSpecimenDate($facts->payload, $facts->extractedAt);

        $observations = [];
        foreach ($facts->labTests() as $test) {
            $observations[] = $this->projectOne($test, $derivedFrom, $effective);
        }
        return $observations;
    }

    /**
     * @param array<string, mixed> $test
     */
    private function projectOne(array $test, string $derivedFrom, \DateTimeImmutable $effective): FhirObservation
    {
        $name = is_string($test['test_name'] ?? null) ? (string) $test['test_name'] : 'unknown';

        /** @var mixed $rawValue */
        $rawValue = $test['value'] ?? '';
        $value = match (true) {
            is_int($rawValue), is_float($rawValue) => $rawValue,
            is_string($rawValue)                   => $rawValue,
            default                                => (string) ($rawValue === null ? '' : json_encode($rawValue)),
        };

        $unit            = is_string($test['unit'] ?? null) ? (string) $test['unit'] : '';
        $loinc           = is_string($test['loinc_code'] ?? null) ? (string) $test['loinc_code'] : null;
        $referenceRange  = is_string($test['reference_range'] ?? null) ? (string) $test['reference_range'] : null;
        $abnormalFlag    = is_string($test['abnormal_flag'] ?? null) ? (string) $test['abnormal_flag'] : 'A';

        /** @var mixed $rawCitation */
        $rawCitation = $test['citation'] ?? null;
        if (!is_array($rawCitation)) {
            throw new \DomainException('FhirObservationProjector: lab test missing citation block (' . $name . ')');
        }
        /** @var array<string, mixed> $rawCitation */
        $citation = Citation::fromArray($rawCitation);

        return new FhirObservation(
            code:           $name,
            loincCode:      $loinc,
            value:          $value,
            unit:           $unit,
            referenceRange: $referenceRange,
            abnormalFlag:   $abnormalFlag,
            derivedFrom:    $derivedFrom,
            citation:       $citation,
            effective:      $effective,
        );
    }

    /**
     * Extracts specimen.collected_date from the lab payload if present;
     * falls back to extraction time so the DTO never has a null effective.
     *
     * @param array<string, mixed> $payload
     */
    private function extractSpecimenDate(array $payload, \DateTimeImmutable $fallback): \DateTimeImmutable
    {
        $specimen = $payload['specimen'] ?? null;
        if (!is_array($specimen)) {
            return $fallback;
        }
        $raw = $specimen['collected_date'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return $fallback;
        }
        try {
            return new \DateTimeImmutable($raw);
        } catch (\Exception) {
            // \DateTimeImmutable throws \DateMalformedStringException (PHP 8.3+) which
            // extends \Exception; narrowing away \Error subclasses satisfies forbiddenCatchType.
            return $fallback;
        }
    }
}
