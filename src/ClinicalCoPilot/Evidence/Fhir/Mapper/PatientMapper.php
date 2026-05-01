<?php

/**
 * PatientMapper — FHIR R4 Patient resource → OpenEMR Co-Pilot demographics shape.
 *
 * The Co-Pilot SQL bundle does NOT carry a standalone demographics slice; the
 * Patient fetch is performed primarily to validate the SMART access grant for
 * this patient and to extract a stable FHIR id we can attach to the bundle as
 * provenance. This mapper therefore returns a small `array{fhir_id, gender,
 * birth_date}` rather than the full demographic record.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper;

use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Exception\FhirMappingException;

final class PatientMapper
{
    /**
     * Map a single FHIR Patient resource. Throws FhirMappingException when
     * the resource type is not Patient or when `id` is missing.
     *
     * @param  array<string, mixed> $resource Raw decoded FHIR resource JSON.
     * @return array{fhir_id: string, gender: string|null, birth_date: string|null}
     */
    public function map(array $resource): array
    {
        $resourceType = $resource['resourceType'] ?? null;
        if ($resourceType !== 'Patient') {
            throw new FhirMappingException(
                message: 'Expected resourceType=Patient',
                resourceType: is_string($resourceType) ? $resourceType : '(missing)',
            );
        }

        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new FhirMappingException(
                message: 'Patient resource missing required field id',
                resourceType: 'Patient',
            );
        }

        $gender = null;
        if (isset($resource['gender']) && is_string($resource['gender']) && $resource['gender'] !== '') {
            $gender = $resource['gender'];
        }

        $birthDate = null;
        if (isset($resource['birthDate']) && is_string($resource['birthDate']) && $resource['birthDate'] !== '') {
            $birthDate = $resource['birthDate'];
        }

        return [
            'fhir_id'    => $id,
            'gender'     => $gender,
            'birth_date' => $birthDate,
        ];
    }
}
