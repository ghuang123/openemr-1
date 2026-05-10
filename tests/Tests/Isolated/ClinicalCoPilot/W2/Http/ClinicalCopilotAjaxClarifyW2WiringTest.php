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
    public function test_clarify_defaults_to_W2_with_explicit_legacy_escape_hatch(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString('function copilot_clarify_via_w2_enabled()', $source);
        self::assertStringContainsString("!in_array(\$raw, ['0', 'false', 'off', 'no'], true)", $source);
        self::assertStringContainsString('if (copilot_clarify_via_w2_enabled())', $source);
        self::assertStringContainsString('X-Copilot-Clarify-Backend: w2', $source);
        self::assertStringContainsString('X-Copilot-Clarify-Backend: legacy', $source);
        self::assertStringContainsString('X-Copilot-Clarify-Backend: legacy-after-w2-fallback', $source);
        self::assertStringContainsString('$service->clarify($token, $userId, $pid, $question, $questionType)', $source);
    }

    public function test_clarify_with_flag_on_calls_W2(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString('W2SupervisorFactory', $source);
        self::assertStringContainsString('new SupervisorContext(', $source);
        self::assertStringContainsString('W2ClarifyResponseMapper::fromSupervisorResult', $source);
        self::assertStringContainsString('copilot_emit_w2_clarify_scores($clarifyObs, $payload, $traceId)', $source);
        self::assertStringContainsString("'copilot_confidence'", $source);
        self::assertStringContainsString("'copilot_has_structured_artifact'", $source);
    }

    public function test_W2_clarify_failure_falls_back_to_legacy_without_service_unavailable(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString('W2: clarify failed; falling back to legacy verified clarify', $source);
        self::assertStringContainsString('catch (\Throwable $w2ClarifyException)', $source);
        self::assertStringContainsString(
            'echo json_encode($service->clarify($token, $userId, $pid, $question, $questionType)->toArray());',
            $source
        );
    }

    public function test_free_text_weather_routes_to_out_of_scope_before_W2(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString('function copilot_derive_safety_question_type(string $question): string', $source);
        self::assertStringContainsString('function copilot_derive_question_type(string $question): string', $source);
        self::assertStringContainsString('weather|forecast|temperature|rain', $source);
        self::assertStringContainsString("return 'out_of_scope';", $source);
    }

    public function test_free_text_latest_lab_questions_route_to_latest_labs_before_W2(): void
    {
        $source = self::ajaxSource();

        self::assertStringContainsString("'latest_labs'", $source);
        self::assertStringContainsString('latest|last|recent|new|updated|current|most recent', $source);
        self::assertStringContainsString('tell me about|show|list|summarize|review|go over|explain', $source);
        self::assertStringContainsString("return 'lab_trend';", $source);
        self::assertStringContainsString('$derivedQuestionType = copilot_derive_question_type($question);', $source);
        self::assertStringContainsString('$questionType = $derivedQuestionType;', $source);
    }

    private static function ajaxSource(): string
    {
        $path = dirname(__DIR__, 6) . '/interface/patient_file/summary/clinical_copilot_ajax.php';
        $source = file_get_contents($path);
        self::assertIsString($source);

        return $source;
    }
}
