<?php

/**
 * FhirObservation — minimal FHIR R4 Observation projection of a lab fact.
 *
 * Not an FHIR resource server — just the subset of fields the briefing UI
 * and eval rubric need to render and validate. Each instance carries a
 * `derivedFrom` reference to the originating DocumentReference, satisfying
 * the W2 spec's "round-trip through OpenEMR without duplicate or untraceable
 * records" requirement (W2_ARCHITECTURE.md §4).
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

final readonly class FhirObservation
{
    /**
     * @param string             $code             Test name, e.g. "HbA1c", "LDL Cholesterol".
     * @param string|null        $loincCode        e.g. "4548-4"; null when source omitted it.
     * @param string|float|int   $value            Numeric or stringified result (e.g. "<150").
     * @param string             $unit             May be empty for unit-less ratios.
     * @param string|null        $referenceRange   Free-text range as printed on the lab.
     * @param string             $abnormalFlag     One of N|H|L|HH|LL|A|B (lab schema enum).
     * @param string             $derivedFrom      FHIR reference, e.g. "DocumentReference/123".
     * @param Citation           $citation         The 5-field citation contract.
     * @param \DateTimeImmutable $effective        Specimen collection datetime (preferred) or extraction time fallback.
     */
    public function __construct(
        public string $code,
        public ?string $loincCode,
        public string|float|int $value,
        public string $unit,
        public ?string $referenceRange,
        public string $abnormalFlag,
        public string $derivedFrom,
        public Citation $citation,
        public \DateTimeImmutable $effective,
    ) {}

    /**
     * @return array{
     *     resourceType: string,
     *     code: array{text: string, coding?: list<array{system: string, code: string}>},
     *     valueQuantity?: array{value: float, unit: string},
     *     valueString?: string,
     *     referenceRange?: list<array{text: string}>,
     *     interpretation: list<array{coding: list<array{system: string, code: string}>}>,
     *     effectiveDateTime: string,
     *     derivedFrom: list<array{reference: string}>,
     *     citation: array<string, string>,
     * }
     */
    public function toArray(): array
    {
        $code = ['text' => $this->code];
        if ($this->loincCode !== null) {
            $code['coding'] = [['system' => 'http://loinc.org', 'code' => $this->loincCode]];
        }

        $out = [
            'resourceType'  => 'Observation',
            'code'          => $code,
            'interpretation' => [[
                'coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-ObservationInterpretation', 'code' => $this->abnormalFlag]],
            ]],
            'effectiveDateTime' => $this->effective->format(\DateTimeInterface::ATOM),
            'derivedFrom'       => [['reference' => $this->derivedFrom]],
            'citation'          => $this->citation->toArray(),
        ];

        if (is_string($this->value)) {
            $out['valueString'] = $this->value;
        } else {
            $out['valueQuantity'] = ['value' => (float) $this->value, 'unit' => $this->unit];
        }

        if ($this->referenceRange !== null && $this->referenceRange !== '') {
            $out['referenceRange'] = [['text' => $this->referenceRange]];
        }

        return $out;
    }
}
