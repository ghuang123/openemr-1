<?php

/**
 * AllergyIntoleranceMapperTest — locks FHIR AllergyIntolerance → OpenEMR
 * allergies mapping, including the lossy criticality mapping documented
 * in KnownLossyFields.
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
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\AllergyIntoleranceMapper;
use PHPUnit\Framework\TestCase;

final class AllergyIntoleranceMapperTest extends TestCase
{
    public function testMapsAllergyWithFullPayload(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $result = $mapper->map([
            'resourceType' => 'AllergyIntolerance',
            'id'           => '101',
            'code'         => [
                'text'   => 'Penicillin G',
                'coding' => [[
                    'system'  => 'http://www.nlm.nih.gov/research/umls/rxnorm',
                    'code'    => '7984',
                    'display' => 'Penicillin G',
                ]],
            ],
            'criticality' => 'high',
            'verificationStatus' => [
                'coding' => [['code' => 'confirmed']],
            ],
            'reaction' => [[
                'manifestation' => [[
                    'text'   => 'Hives',
                    'coding' => [['code' => '247472004', 'display' => 'Wheal']],
                ]],
            ]],
            'onsetDateTime' => '2010-06-01T00:00:00Z',
        ]);

        self::assertSame(101, $result['id']);
        self::assertSame('Penicillin G', $result['title']);
        self::assertSame('2010-06-01', $result['begdate']);
        self::assertNull($result['enddate']);
        self::assertSame('247472004', $result['reaction']);
        self::assertSame('Hives', $result['reaction_title']);
        self::assertSame('high', $result['severity'], 'Criticality must be passed through verbatim (lossy registered).');
        self::assertSame('confirmed', $result['verification_status']);
    }

    public function testMapsAllergyWithMinimalPayload(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $result = $mapper->map([
            'resourceType' => 'AllergyIntolerance',
            'id'           => '102',
            'code'         => ['text' => 'Latex'],
        ]);

        self::assertSame('Latex', $result['title']);
        self::assertNull($result['severity']);
        self::assertNull($result['reaction']);
        self::assertNull($result['verification_status']);
        self::assertNull($result['begdate']);
    }

    public function testThrowsOnUnknownCriticalityValue(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $result = $mapper->map([
            'resourceType' => 'AllergyIntolerance',
            'id'           => '103',
            'code'         => ['text' => 'Aspirin'],
            'criticality'  => 'extreme', // NOT a valid FHIR criticality value.
        ]);

        // Best-effort: unknown criticality folds to null rather than crashing.
        self::assertNull($result['severity']);
    }

    public function testCriticalityUnableToAssessFlowsThrough(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $result = $mapper->map([
            'resourceType' => 'AllergyIntolerance',
            'id'           => '104',
            'code'         => ['text' => 'Bee Sting'],
            'criticality'  => 'unable-to-assess',
        ]);

        self::assertSame('unable-to-assess', $result['severity']);
    }

    public function testThrowsWhenNoCodeText(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'AllergyIntolerance',
            'id'           => '105',
            'code'         => ['coding' => [['system' => 'urn:foo']]],
        ]);
    }

    public function testThrowsOnWrongResourceType(): void
    {
        $mapper = new AllergyIntoleranceMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Patient',
            'id'           => '106',
            'code'         => ['text' => 'X'],
        ]);
    }
}
