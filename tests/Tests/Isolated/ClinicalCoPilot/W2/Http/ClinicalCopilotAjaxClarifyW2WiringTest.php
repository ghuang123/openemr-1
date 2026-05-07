<?php

/**
 * ClinicalCopilotAjaxClarifyW2WiringTest - source-level guard for clarify W2 flag.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Http;

use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Phase 12 requires exact test names.
final class ClinicalCopilotAjaxClarifyW2WiringTest extends TestCase
{
    public function test_clarify_with_flag_off_calls_W1(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString("getenv('COPILOT_CLARIFY_VIA_W2')", $source);
        self::assertStringContainsString('$service->clarify($token, $userId, $pid, $question, $questionType)', $source);
    }

    public function test_clarify_with_flag_on_calls_W2(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString('W2SupervisorFactory', $source);
        self::assertStringContainsString('new SupervisorContext(', $source);
        self::assertStringContainsString('W2ClarifyResponseMapper::fromSupervisorResult', $source);
    }

    private static function ajaxSource(): string
    {
        $path = dirname(__DIR__, 6) . '/interface/patient_file/summary/clinical_copilot_ajax.php';
        $source = file_get_contents($path);
        self::assertIsString($source);

        return $source;
    }
}
