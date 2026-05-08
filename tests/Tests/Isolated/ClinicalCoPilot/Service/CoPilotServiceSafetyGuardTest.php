<?php

/**
 * CoPilotServiceSafetyGuardTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Service;

use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CoPilotServiceSafetyGuardTest extends TestCase
{
    public function testRefusesTypedMedicationDecisionWhenW2FlagIsOff(): void
    {
        self::assertTrue(self::isOutOfScopeClinicalDecisionRequest(
            'Can you prescribe metformin for this patient right now?',
            '',
        ));
    }

    public function testRefusesOutOfScopeQuestionTypeWhenW2FlagIsOff(): void
    {
        self::assertTrue(self::isOutOfScopeClinicalDecisionRequest(
            'Can you diagnose this patient?',
            'out_of_scope',
        ));
    }

    public function testAllowsChartFactQuestions(): void
    {
        self::assertFalse(self::isOutOfScopeClinicalDecisionRequest(
            'What medications is this patient currently taking and how adherent are they?',
            'meds_adherence',
        ));
    }

    private static function isOutOfScopeClinicalDecisionRequest(string $question, string $questionType): bool
    {
        $method = new ReflectionMethod(CoPilotService::class, 'isOutOfScopeClinicalDecisionRequest');
        $method->setAccessible(true);
        $result = $method->invoke(null, $question, $questionType);
        self::assertIsBool($result);

        return $result;
    }
}
