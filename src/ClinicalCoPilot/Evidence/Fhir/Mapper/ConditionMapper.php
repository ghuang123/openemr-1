<?php

/**
 * ConditionMapper — FHIR R4 Condition resource → OpenEMR `problems` shape.
 *
 * Target shape (from EvidenceAssembler::fetchProblems):
 *
 *   array{
 *       id: int,
 *       title: string,
 *       begdate: string|null,
 *       enddate: string|null,
 *       diagnosis: string|null,
 *       activity: int|null
 *   }
 *
 * Mapping notes:
 *  - `id`        — derived from the FHIR resource id via crc32 since the SQL
 *                  shape demands an int but FHIR ids are strings/UUIDs. The
 *                  parity rig recognises this is non-comparable across adapters
 *                  for non-OpenEMR-native servers; for our own FHIR endpoint
 *                  the FHIR id IS a stringified int.
 *  - `title`     — `code.text` first, then the first coding's `display`.
 *  - `begdate`   — `onsetDateTime` (date portion).
 *  - `enddate`   — `abatementDateTime` (date portion) when present.
 *  - `diagnosis` — concatenated `system|code` from the first coding.
 *  - `activity`  — derived from `clinicalStatus`:
 *                  active|recurrence|relapse → 1; resolved|inactive|remission → 0;
 *                  null when status is missing.
 *
 * Best-effort: when a required field is missing or malformed, throws
 * FhirMappingException so the fetcher can skip + warn (not abort the bundle).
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

final class ConditionMapper
{
    /**
     * @param  array<string, mixed> $resource Raw decoded FHIR Condition JSON.
     * @return array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     diagnosis: string|null,
     *     activity: int|null
     * }
     */
    public function map(array $resource): array
    {
        $resourceType = $resource['resourceType'] ?? null;
        if ($resourceType !== 'Condition') {
            throw new FhirMappingException(
                message: 'Expected resourceType=Condition',
                resourceType: is_string($resourceType) ? $resourceType : '(missing)',
            );
        }

        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new FhirMappingException(
                message: 'Condition resource missing required field id',
                resourceType: 'Condition',
            );
        }

        $title = $this->extractTitle($resource['code'] ?? null);
        if ($title === '') {
            throw new FhirMappingException(
                message: 'Condition resource has no resolvable code.text or coding.display',
                resourceType: 'Condition',
                resourceId: $id,
            );
        }

        return [
            'id'        => $this->stableInt($id),
            'title'     => $title,
            'begdate'   => $this->dateOnly($resource['onsetDateTime'] ?? null),
            'enddate'   => $this->dateOnly($resource['abatementDateTime'] ?? null),
            'diagnosis' => $this->extractDiagnosisCode($resource['code'] ?? null),
            'activity'  => $this->extractActivity($resource['clinicalStatus'] ?? null),
        ];
    }

    private function stableInt(string $fhirId): int
    {
        // FHIR ids may be stringified ints (OpenEMR's own surface) or UUIDs.
        // When the id is a clean int, use it directly so OpenEMR-on-OpenEMR
        // parity is exact; otherwise fold via crc32 for a stable surrogate.
        if (ctype_digit($fhirId)) {
            return (int) $fhirId;
        }
        return crc32($fhirId);
    }

    /**
     * @param mixed $code The Condition.code CodeableConcept.
     */
    private function extractTitle(mixed $code): string
    {
        if (!is_array($code)) {
            return '';
        }
        if (isset($code['text']) && is_string($code['text']) && $code['text'] !== '') {
            return $code['text'];
        }
        $coding = $code['coding'] ?? null;
        if (!is_array($coding)) {
            return '';
        }
        foreach ($coding as $entry) {
            if (is_array($entry) && isset($entry['display']) && is_string($entry['display']) && $entry['display'] !== '') {
                return $entry['display'];
            }
        }
        return '';
    }

    /**
     * @param mixed $code The Condition.code CodeableConcept.
     */
    private function extractDiagnosisCode(mixed $code): ?string
    {
        if (!is_array($code)) {
            return null;
        }
        $coding = $code['coding'] ?? null;
        if (!is_array($coding)) {
            return null;
        }
        foreach ($coding as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $system = $entry['system'] ?? null;
            $codeVal = $entry['code'] ?? null;
            if (is_string($system) && $system !== '' && is_string($codeVal) && $codeVal !== '') {
                return $system . '|' . $codeVal;
            }
            if (is_string($codeVal) && $codeVal !== '') {
                return $codeVal;
            }
        }
        return null;
    }

    /**
     * @param mixed $clinicalStatus The Condition.clinicalStatus CodeableConcept.
     */
    private function extractActivity(mixed $clinicalStatus): ?int
    {
        if (!is_array($clinicalStatus)) {
            return null;
        }
        $coding = $clinicalStatus['coding'] ?? null;
        if (!is_array($coding)) {
            return null;
        }
        foreach ($coding as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $codeVal = $entry['code'] ?? null;
            if (!is_string($codeVal) || $codeVal === '') {
                continue;
            }
            return match ($codeVal) {
                'active', 'recurrence', 'relapse' => 1,
                'inactive', 'remission', 'resolved' => 0,
                default => null,
            };
        }
        return null;
    }

    private function dateOnly(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        // FHIR date or dateTime: keep YYYY-MM-DD prefix only.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) === 1) {
            return $matches[1];
        }
        return null;
    }
}
