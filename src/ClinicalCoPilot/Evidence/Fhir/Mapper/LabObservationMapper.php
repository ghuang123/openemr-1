<?php

/**
 * LabObservationMapper — FHIR R4 Observation (category=laboratory) →
 * OpenEMR `labs` shape.
 *
 * Target shape (from EvidenceAssembler::fetchRecentLabs):
 *
 *   array{
 *       name: string,
 *       value: string,
 *       units: string,
 *       range: string|null,
 *       abnormal: string|null,
 *       date: string|null
 *   }
 *
 * Mapping notes:
 *  - `name`     — `code.text` first, then the first coding's `display`.
 *  - `value`    — `valueQuantity.value` as string, or `valueString`,
 *                 or fall back to the first coded `valueCodeableConcept.text`.
 *  - `units`    — `valueQuantity.unit` (or `code` as fallback).
 *  - `range`    — first `referenceRange[].text`, otherwise low–high formatted
 *                 from referenceRange.low/high quantities when both present.
 *  - `abnormal` — first `interpretation` coding `code` (HL7 abnormal flag).
 *  - `date`     — `effectiveDateTime` (date portion).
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

final class LabObservationMapper
{
    /**
     * @param  array<string, mixed> $resource Raw decoded FHIR Observation JSON.
     * @return array{
     *     name: string,
     *     value: string,
     *     units: string,
     *     range: string|null,
     *     abnormal: string|null,
     *     date: string|null
     * }
     */
    public function map(array $resource): array
    {
        $resourceType = $resource['resourceType'] ?? null;
        if ($resourceType !== 'Observation') {
            throw new FhirMappingException(
                message: 'Expected resourceType=Observation',
                resourceType: is_string($resourceType) ? $resourceType : '(missing)',
            );
        }

        if (!$this->isLaboratoryCategory($resource['category'] ?? null)) {
            throw new FhirMappingException(
                message: 'Observation is not in the laboratory category',
                resourceType: 'Observation',
                resourceId: is_string($resource['id'] ?? null) ? $resource['id'] : null,
            );
        }

        $name = $this->extractCodeText($resource['code'] ?? null);
        if ($name === '') {
            throw new FhirMappingException(
                message: 'Observation has no resolvable code.text or coding.display',
                resourceType: 'Observation',
                resourceId: is_string($resource['id'] ?? null) ? $resource['id'] : null,
            );
        }

        $valueAndUnits = $this->extractValueAndUnits($resource);

        return [
            'name'     => $name,
            'value'    => $valueAndUnits['value'],
            'units'    => $valueAndUnits['units'],
            'range'    => $this->extractRange($resource['referenceRange'] ?? null),
            'abnormal' => $this->extractAbnormal($resource['interpretation'] ?? null),
            'date'     => $this->dateOnly($resource['effectiveDateTime'] ?? null),
        ];
    }

    /**
     * @param mixed $category Observation.category list.
     */
    private function isLaboratoryCategory(mixed $category): bool
    {
        if (!is_array($category)) {
            return false;
        }
        foreach ($category as $codeable) {
            if (!is_array($codeable)) {
                continue;
            }
            $coding = $codeable['coding'] ?? null;
            if (!is_array($coding)) {
                continue;
            }
            foreach ($coding as $entry) {
                if (is_array($entry) && ($entry['code'] ?? null) === 'laboratory') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param mixed $codeable A FHIR CodeableConcept.
     */
    private function extractCodeText(mixed $codeable): string
    {
        if (!is_array($codeable)) {
            return '';
        }
        if (isset($codeable['text']) && is_string($codeable['text']) && $codeable['text'] !== '') {
            return $codeable['text'];
        }
        $coding = $codeable['coding'] ?? null;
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
     * @param  array<string, mixed> $resource
     * @return array{value: string, units: string}
     */
    private function extractValueAndUnits(array $resource): array
    {
        $valueQty = $resource['valueQuantity'] ?? null;
        if (is_array($valueQty)) {
            $value = $valueQty['value'] ?? null;
            $units = '';
            if (isset($valueQty['unit']) && is_string($valueQty['unit']) && $valueQty['unit'] !== '') {
                $units = $valueQty['unit'];
            } elseif (isset($valueQty['code']) && is_string($valueQty['code']) && $valueQty['code'] !== '') {
                $units = $valueQty['code'];
            }
            if (is_int($value) || is_float($value)) {
                return ['value' => (string) $value, 'units' => $units];
            }
            if (is_string($value) && $value !== '') {
                return ['value' => $value, 'units' => $units];
            }
        }

        if (isset($resource['valueString']) && is_string($resource['valueString']) && $resource['valueString'] !== '') {
            return ['value' => $resource['valueString'], 'units' => ''];
        }

        $valueCodeable = $resource['valueCodeableConcept'] ?? null;
        if (is_array($valueCodeable)) {
            $text = $this->extractCodeText($valueCodeable);
            if ($text !== '') {
                return ['value' => $text, 'units' => ''];
            }
        }

        return ['value' => '', 'units' => ''];
    }

    /**
     * @param mixed $referenceRange Observation.referenceRange list.
     */
    private function extractRange(mixed $referenceRange): ?string
    {
        if (!is_array($referenceRange)) {
            return null;
        }
        foreach ($referenceRange as $range) {
            if (!is_array($range)) {
                continue;
            }
            if (isset($range['text']) && is_string($range['text']) && $range['text'] !== '') {
                return $range['text'];
            }
            $low = $this->quantityValue($range['low'] ?? null);
            $high = $this->quantityValue($range['high'] ?? null);
            if ($low !== null && $high !== null) {
                return $low . '-' . $high;
            }
        }
        return null;
    }

    /**
     * @param mixed $interpretation Observation.interpretation list (R4 0..*).
     */
    private function extractAbnormal(mixed $interpretation): ?string
    {
        if (!is_array($interpretation)) {
            return null;
        }
        foreach ($interpretation as $codeable) {
            if (!is_array($codeable)) {
                continue;
            }
            $coding = $codeable['coding'] ?? null;
            if (!is_array($coding)) {
                continue;
            }
            foreach ($coding as $entry) {
                if (is_array($entry) && isset($entry['code']) && is_string($entry['code']) && $entry['code'] !== '') {
                    return $entry['code'];
                }
            }
        }
        return null;
    }

    private function quantityValue(mixed $quantity): ?string
    {
        if (!is_array($quantity)) {
            return null;
        }
        $value = $quantity['value'] ?? null;
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value) && $value !== '') {
            return $value;
        }
        return null;
    }

    private function dateOnly(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) === 1) {
            return $matches[1];
        }
        return null;
    }
}
