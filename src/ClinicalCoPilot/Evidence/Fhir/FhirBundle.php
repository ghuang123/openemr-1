<?php

/**
 * FhirBundle — internal DTO carrying the 4 raw FHIR resource collections that
 * FhirResourceFetcher returns and FhirEvidenceSource consumes.
 *
 * Each collection is a `list<array<string, mixed>>` of decoded JSON resources
 * exactly as returned by the SMART client (no mapping yet). Mapping into the
 * OpenEMR evidence shape happens downstream in FhirEvidenceSource.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Fhir;

final readonly class FhirBundle
{
    /**
     * @param array<string, mixed>|null    $patient        Single Patient resource (null when 404).
     * @param list<array<string, mixed>>   $conditions     Active conditions (clinical-status filtered upstream).
     * @param list<array<string, mixed>>   $allergies      AllergyIntolerance resources.
     * @param list<array<string, mixed>>   $labObservations Observation (category=laboratory) resources.
     */
    public function __construct(
        public ?array $patient,
        public array $conditions,
        public array $allergies,
        public array $labObservations,
    ) {}
}
