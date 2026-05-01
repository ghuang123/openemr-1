<?php

/**
 * PatientMapperTest — locks PatientMapper input/output behavior.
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
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\PatientMapper;
use PHPUnit\Framework\TestCase;

final class PatientMapperTest extends TestCase
{
    public function testMapsValidPatientResource(): void
    {
        $mapper = new PatientMapper();

        $result = $mapper->map([
            'resourceType' => 'Patient',
            'id'           => 'pat-123',
            'gender'       => 'female',
            'birthDate'    => '1965-04-12',
        ]);

        self::assertSame('pat-123', $result['fhir_id']);
        self::assertSame('female', $result['gender']);
        self::assertSame('1965-04-12', $result['birth_date']);
    }

    public function testMapsPatientWithNoOptionalFields(): void
    {
        $mapper = new PatientMapper();

        $result = $mapper->map([
            'resourceType' => 'Patient',
            'id'           => 'pat-321',
        ]);

        self::assertSame('pat-321', $result['fhir_id']);
        self::assertNull($result['gender']);
        self::assertNull($result['birth_date']);
    }

    public function testThrowsWhenResourceTypeIsWrong(): void
    {
        $mapper = new PatientMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Practitioner',
            'id'           => 'p-1',
        ]);
    }

    public function testThrowsWhenIdMissing(): void
    {
        $mapper = new PatientMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map(['resourceType' => 'Patient']);
    }

    public function testThrowsWhenIdEmptyString(): void
    {
        $mapper = new PatientMapper();

        $this->expectException(FhirMappingException::class);
        $mapper->map([
            'resourceType' => 'Patient',
            'id'           => '',
        ]);
    }
}
