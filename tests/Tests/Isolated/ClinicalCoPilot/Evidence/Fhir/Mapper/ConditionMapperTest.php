<?php

/**
 * ConditionMapperTest — locks FHIR Condition → OpenEMR problems mapping.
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
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\ConditionMapper;
use PHPUnit\Framework\TestCase;

final class ConditionMapperTest extends TestCase
{
    public function testMapsActiveConditionWithCodeText(): void
    {
        $mapper = new ConditionMapper();

        $result = $mapper->map([
            'resourceType' => 'Condition',
            'id'           => '42',
            'clinicalStatus' => [
                'coding' => [['code' => 'active']],
            ],
            'code' => [
                'text' => 'Type 2 diabetes mellitus',
                'coding' => [[
                    'system'  => 'http://snomed.info/sct',
                    'code'    => '44054006',
                    'display' => 'Diabetes mellitus type 2',
                ]],
            ],
            'onsetDateTime' => '2018-03-15',
        ]);

        self::assertSame(42, $result['id']);
        self::assertSame('Type 2 diabetes mellitus', $result['title']);
        self::assertSame('2018-03-15', $result['begdate']);
        self::assertNull($result['enddate']);
        self::assertSame('http://snomed.info/sct|44054006', $result['diagnosis']);
        self::assertSame(1, $result['activity']);
    }

    public function testMapsResolvedConditionAsInactive(): void
    {
        $mapper = new ConditionMapper();

        $result = $mapper->map([
            'resourceType'  => 'Condition',
            'id'            => '7',
            'clinicalStatus' => [
                'coding' => [['code' => 'resolved']],
            ],
            'code' => ['text' => 'Acute bronchitis'],
            'abatementDateTime' => '2024-12-01T00:00:00Z',
        ]);

        self::assertSame(0, $result['activity']);
        self::assertSame('2024-12-01', $result['enddate']);
        self::assertSame('Acute bronchitis', $result['title']);
    }

    public function testFallsBackToCodingDisplayWhenTextMissing(): void
    {
        $mapper = new ConditionMapper();

        $result = $mapper->map([
            'resourceType' => 'Condition',
            'id'           => '8',
            'code' => [
                'coding' => [[
                    'system'  => 'http://snomed.info/sct',
                    'code'    => 'X',
                    'display' => 'Hypertension',
                ]],
            ],
        ]);

        self::assertSame('Hypertension', $result['title']);
    }

    public function testThrowsWhenNoTitleResolvable(): void
    {
        $mapper = new ConditionMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Condition',
            'id'           => '9',
            'code'         => ['coding' => [['system' => 'urn:foo']]],
        ]);
    }

    public function testThrowsWhenWrongResourceType(): void
    {
        $mapper = new ConditionMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Observation',
            'id'           => '1',
            'code'         => ['text' => 'X'],
        ]);
    }

    public function testThrowsWhenIdMissing(): void
    {
        $mapper = new ConditionMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Condition',
            'code'         => ['text' => 'X'],
        ]);
    }

    public function testNonNumericIdIsHashedDeterministically(): void
    {
        $mapper = new ConditionMapper();

        $resource = [
            'resourceType' => 'Condition',
            'id'           => 'urn-uuid-abc',
            'code'         => ['text' => 'X'],
        ];

        $first = $mapper->map($resource);
        $second = $mapper->map($resource);

        self::assertSame($first['id'], $second['id'], 'Non-numeric ids must hash deterministically.');
        self::assertNotSame(0, $first['id']);
    }

    public function testUnknownClinicalStatusYieldsNullActivity(): void
    {
        $mapper = new ConditionMapper();

        $result = $mapper->map([
            'resourceType' => 'Condition',
            'id'           => '11',
            'code'         => ['text' => 'X'],
            'clinicalStatus' => ['coding' => [['code' => 'pending']]],
        ]);

        self::assertNull($result['activity']);
    }
}
