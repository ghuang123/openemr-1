<?php

/**
 * LossyFieldTest — locks the LossyField value-object contract.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Lossy;

use OpenEMR\ClinicalCoPilot\Evidence\Lossy\LossyField;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class LossyFieldTest extends TestCase
{
    public function testConstructsWithAllFields(): void
    {
        $field = new LossyField(
            fieldPath: 'allergies[*].severity',
            openEmrShape: 'enum 8',
            fhirShape: 'enum 3',
            reasonLossy: 'collapse',
            mitigationRef: 'ACCEPTED v1',
        );

        self::assertSame('allergies[*].severity', $field->fieldPath);
        self::assertSame('enum 8', $field->openEmrShape);
        self::assertSame('enum 3', $field->fhirShape);
        self::assertSame('collapse', $field->reasonLossy);
        self::assertSame('ACCEPTED v1', $field->mitigationRef);
    }

    public function testIsReadonlyClass(): void
    {
        $reflection = new ReflectionClass(LossyField::class);
        self::assertTrue($reflection->isReadOnly(), 'LossyField must be a readonly class.');
        self::assertTrue($reflection->isFinal(), 'LossyField must be final.');
    }
}
