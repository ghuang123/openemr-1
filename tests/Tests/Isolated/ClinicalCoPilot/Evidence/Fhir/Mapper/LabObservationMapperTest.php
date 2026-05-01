<?php

/**
 * LabObservationMapperTest — locks FHIR Observation (laboratory) → OpenEMR
 * labs mapping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Fhir\Mapper;

use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Exception\FhirMappingException;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\LabObservationMapper;
use PHPUnit\Framework\TestCase;

final class LabObservationMapperTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private function laboratoryCategory(): array
    {
        return [[
            'coding' => [[
                'system' => 'http://terminology.hl7.org/CodeSystem/observation-category',
                'code'   => 'laboratory',
            ]],
        ]];
    }

    public function testMapsLabWithQuantityValue(): void
    {
        $mapper = new LabObservationMapper();

        $result = $mapper->map([
            'resourceType' => 'Observation',
            'id'           => 'obs-1',
            'category'     => $this->laboratoryCategory(),
            'code' => [
                'text' => 'Hemoglobin A1c',
                'coding' => [['system' => 'http://loinc.org', 'code' => '4548-4', 'display' => 'HbA1c']],
            ],
            'valueQuantity' => [
                'value' => 7.2,
                'unit'  => '%',
                'code'  => '%',
            ],
            'effectiveDateTime' => '2026-04-21T08:00:00Z',
            'referenceRange'    => [[
                'low'  => ['value' => 4.0],
                'high' => ['value' => 5.7],
            ]],
            'interpretation' => [[
                'coding' => [['code' => 'H']],
            ]],
        ]);

        self::assertSame('Hemoglobin A1c', $result['name']);
        self::assertSame('7.2', $result['value']);
        self::assertSame('%', $result['units']);
        self::assertSame('4-5.7', $result['range']);
        self::assertSame('H', $result['abnormal']);
        self::assertSame('2026-04-21', $result['date']);
    }

    public function testMapsLabWithStringValue(): void
    {
        $mapper = new LabObservationMapper();

        $result = $mapper->map([
            'resourceType' => 'Observation',
            'id'           => 'obs-2',
            'category'     => $this->laboratoryCategory(),
            'code'         => ['text' => 'Urine appearance'],
            'valueString'  => 'Clear',
        ]);

        self::assertSame('Clear', $result['value']);
        self::assertSame('', $result['units']);
        self::assertNull($result['range']);
    }

    public function testMapsLabWithReferenceRangeText(): void
    {
        $mapper = new LabObservationMapper();

        $result = $mapper->map([
            'resourceType'   => 'Observation',
            'id'             => 'obs-3',
            'category'       => $this->laboratoryCategory(),
            'code'           => ['text' => 'Sodium'],
            'valueQuantity'  => ['value' => 140, 'unit' => 'mmol/L'],
            'referenceRange' => [[
                'text' => '136-145 mmol/L',
            ]],
        ]);

        self::assertSame('136-145 mmol/L', $result['range']);
    }

    public function testThrowsWhenNotLaboratoryCategory(): void
    {
        $mapper = new LabObservationMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Observation',
            'id'           => 'obs-4',
            'category'     => [[
                'coding' => [[
                    'code' => 'vital-signs',
                ]],
            ]],
            'code' => ['text' => 'Heart rate'],
        ]);
    }

    public function testThrowsWhenWrongResourceType(): void
    {
        $mapper = new LabObservationMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'DiagnosticReport',
            'id'           => 'r-1',
            'category'     => $this->laboratoryCategory(),
            'code'         => ['text' => 'X'],
        ]);
    }

    public function testThrowsWhenNoCodeText(): void
    {
        $mapper = new LabObservationMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Observation',
            'id'           => 'obs-5',
            'category'     => $this->laboratoryCategory(),
            'code'         => ['coding' => [['system' => 'urn:foo']]],
        ]);
    }

    public function testEmptyValueIsAcceptable(): void
    {
        $mapper = new LabObservationMapper();

        $result = $mapper->map([
            'resourceType' => 'Observation',
            'id'           => 'obs-6',
            'category'     => $this->laboratoryCategory(),
            'code'         => ['text' => 'Pending'],
        ]);

        self::assertSame('', $result['value']);
        self::assertSame('', $result['units']);
    }
}
