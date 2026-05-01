<?php

/**
 * AllergyIntoleranceMapper — FHIR R4 AllergyIntolerance resource → OpenEMR
 * `allergies` shape.
 *
 * Target shape (from EvidenceAssembler::fetchAllergies):
 *
 *   array{
 *       id: int,
 *       title: string,
 *       begdate: string|null,
 *       enddate: string|null,
 *       reaction: string|null,
 *       reaction_title: string|null,
 *       severity: string|null,
 *       verification_status: string|null
 *   }
 *
 * The severity collapse (FHIR criticality 3 buckets ← OpenEMR 8 severities)
 * is the canonical lossy mapping; see KnownLossyFields entry #1. This mapper
 * emits the FHIR criticality bucket verbatim so the parity rig can register
 * the divergence rather than hide it. The SQL adapter side keeps the raw
 * severity_al string.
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

final class AllergyIntoleranceMapper
{
    /**
     * @param  array<string, mixed> $resource Raw decoded FHIR AllergyIntolerance JSON.
     * @return array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     reaction: string|null,
     *     reaction_title: string|null,
     *     severity: string|null,
     *     verification_status: string|null
     * }
     */
    public function map(array $resource): array
    {
        $resourceType = $resource['resourceType'] ?? null;
        if ($resourceType !== 'AllergyIntolerance') {
            throw new FhirMappingException(
                message: 'Expected resourceType=AllergyIntolerance',
                resourceType: is_string($resourceType) ? $resourceType : '(missing)',
            );
        }

        $id = $resource['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new FhirMappingException(
                message: 'AllergyIntolerance resource missing required field id',
                resourceType: 'AllergyIntolerance',
            );
        }

        $title = $this->extractCodeText($resource['code'] ?? null);
        if ($title === '') {
            // No allergen text at all — reject this row.
            throw new FhirMappingException(
                message: 'AllergyIntolerance has no resolvable allergen code/text',
                resourceType: 'AllergyIntolerance',
                resourceId: $id,
            );
        }

        return [
            'id'                  => $this->stableInt($id),
            'title'               => $title,
            'begdate'             => $this->dateOnly($resource['onsetDateTime'] ?? $resource['recordedDate'] ?? null),
            'enddate'             => $this->dateOnly($resource['lastOccurrence'] ?? null),
            'reaction'            => $this->extractReactionCode($resource['reaction'] ?? null),
            'reaction_title'      => $this->extractReactionTitle($resource['reaction'] ?? null),
            // Lossy by design — registered in KnownLossyFields. Emit FHIR
            // criticality verbatim; never attempt to upcast to OpenEMR's 8 buckets.
            'severity'            => $this->extractCriticality($resource['criticality'] ?? null),
            'verification_status' => $this->extractVerificationStatus($resource['verificationStatus'] ?? null),
        ];
    }

    private function stableInt(string $fhirId): int
    {
        if (ctype_digit($fhirId)) {
            return (int) $fhirId;
        }
        return crc32($fhirId);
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
     * @param mixed $reactions The AllergyIntolerance.reaction array (0..*).
     */
    private function extractReactionCode(mixed $reactions): ?string
    {
        if (!is_array($reactions)) {
            return null;
        }
        foreach ($reactions as $reaction) {
            if (!is_array($reaction)) {
                continue;
            }
            $manifestation = $reaction['manifestation'] ?? null;
            if (!is_array($manifestation)) {
                continue;
            }
            foreach ($manifestation as $codeable) {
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
        }
        return null;
    }

    /**
     * @param mixed $reactions The AllergyIntolerance.reaction array (0..*).
     */
    private function extractReactionTitle(mixed $reactions): ?string
    {
        if (!is_array($reactions)) {
            return null;
        }
        foreach ($reactions as $reaction) {
            if (!is_array($reaction)) {
                continue;
            }
            $manifestation = $reaction['manifestation'] ?? null;
            if (!is_array($manifestation)) {
                continue;
            }
            foreach ($manifestation as $codeable) {
                if (!is_array($codeable)) {
                    continue;
                }
                if (isset($codeable['text']) && is_string($codeable['text']) && $codeable['text'] !== '') {
                    return $codeable['text'];
                }
                $coding = $codeable['coding'] ?? null;
                if (!is_array($coding)) {
                    continue;
                }
                foreach ($coding as $entry) {
                    if (is_array($entry) && isset($entry['display']) && is_string($entry['display']) && $entry['display'] !== '') {
                        return $entry['display'];
                    }
                }
            }
        }
        return null;
    }

    /**
     * Returns the FHIR criticality verbatim (low|high|unable-to-assess) or null.
     */
    private function extractCriticality(mixed $criticality): ?string
    {
        if (!is_string($criticality) || $criticality === '') {
            return null;
        }
        return match ($criticality) {
            'low', 'high', 'unable-to-assess' => $criticality,
            default => null,
        };
    }

    /**
     * @param mixed $status A FHIR CodeableConcept (verificationStatus).
     */
    private function extractVerificationStatus(mixed $status): ?string
    {
        if (!is_array($status)) {
            return null;
        }
        $coding = $status['coding'] ?? null;
        if (!is_array($coding)) {
            return null;
        }
        foreach ($coding as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['code']) && is_string($entry['code']) && $entry['code'] !== '') {
                return $entry['code'];
            }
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
