<?php

/**
 * TelemetryAllowlistTest — PHI canary for the single PHI guard on the telemetry path.
 *
 * Locks the behavior of CoPilotService::isAllowedTelemetryKey() and the
 * ALLOWED_EVENT_NAMES constant so a future refactor cannot silently expand
 * the allowlist (which would risk PHI leaking to Langfuse).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class TelemetryAllowlistTest extends TestCase
{
    private function callIsAllowedKey(string $key): bool
    {
        $instance = (new ReflectionClass(CoPilotService::class))
            ->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(CoPilotService::class, 'isAllowedTelemetryKey');

        return (bool) $method->invoke($instance, $key);
    }

    #[DataProvider('allowedKeyProvider')]
    public function testAllowedKeysPass(string $key): void
    {
        self::assertTrue(
            $this->callIsAllowedKey($key),
            sprintf('Expected key "%s" to be allowed by isAllowedTelemetryKey', $key),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowedKeyProvider(): array
    {
        return [
            'openemr.copilot.request_type'      => ['openemr.copilot.request_type'],
            'openemr.copilot.confidence_score'  => ['openemr.copilot.confidence_score'],
            'openemr.copilot.workflow_session_id' => ['openemr.copilot.workflow_session_id'],
            'openemr.copilot.cache_hit'         => ['openemr.copilot.cache_hit'],
            'openemr.copilot.evidence_source'   => ['openemr.copilot.evidence_source'],
            // Track 3 (SMART-on-FHIR outbound client) span attributes flow
            // through the same openemr.copilot.* prefix allowlist.
            'openemr.copilot.smart.token_state'   => ['openemr.copilot.smart.token_state'],
            'openemr.copilot.smart.refresh_event' => ['openemr.copilot.smart.refresh_event'],
            'openemr.copilot.smart.fhir_iss'      => ['openemr.copilot.smart.fhir_iss'],
            'openemr.copilot.smart.resource_type' => ['openemr.copilot.smart.resource_type'],
            'openemr.copilot.smart.error_class'   => ['openemr.copilot.smart.error_class'],
            // Track 2 FHIR adapter span attributes use the same prefix.
            'openemr.copilot.fhir.resource_type'     => ['openemr.copilot.fhir.resource_type'],
            'openemr.copilot.fhir.fetch_duration_ms' => ['openemr.copilot.fhir.fetch_duration_ms'],
            'openemr.copilot.fhir.row_count'         => ['openemr.copilot.fhir.row_count'],
            'openemr.copilot.fhir.mapping_status'    => ['openemr.copilot.fhir.mapping_status'],
            'openemr.copilot.fhir.lossy_fields_hit'  => ['openemr.copilot.fhir.lossy_fields_hit'],
            'openemr.copilot.fhir.skipped_rows'      => ['openemr.copilot.fhir.skipped_rows'],
            // W2 dense retrieval span attributes from the 2026-05-07 design
            // spec §5.2 use the same PHI-safe OpenEMR metadata prefix.
            'openemr.copilot.w2.retrieval.bm25_count' => ['openemr.copilot.w2.retrieval.bm25_count'],
            'openemr.copilot.w2.retrieval.bm25_latency_ms' => [
                'openemr.copilot.w2.retrieval.bm25_latency_ms',
            ],
            'openemr.copilot.w2.retrieval.dense_guidelines_count' => [
                'openemr.copilot.w2.retrieval.dense_guidelines_count',
            ],
            'openemr.copilot.w2.retrieval.dense_guidelines_latency_ms' => [
                'openemr.copilot.w2.retrieval.dense_guidelines_latency_ms',
            ],
            'openemr.copilot.w2.retrieval.dense_patient_count' => [
                'openemr.copilot.w2.retrieval.dense_patient_count',
            ],
            'openemr.copilot.w2.retrieval.dense_patient_latency_ms' => [
                'openemr.copilot.w2.retrieval.dense_patient_latency_ms',
            ],
            'openemr.copilot.w2.retrieval.embed_tokens' => ['openemr.copilot.w2.retrieval.embed_tokens'],
            'openemr.copilot.w2.retrieval.embed_cost_usd' => [
                'openemr.copilot.w2.retrieval.embed_cost_usd',
            ],
            'openemr.copilot.w2.retrieval.fusion_strategy' => [
                'openemr.copilot.w2.retrieval.fusion_strategy',
            ],
            'openemr.copilot.w2.retrieval.fusion_union_size' => [
                'openemr.copilot.w2.retrieval.fusion_union_size',
            ],
            'openemr.copilot.w2.retrieval.rerank_top_k' => ['openemr.copilot.w2.retrieval.rerank_top_k'],
            'openemr.copilot.w2.retrieval.degraded' => ['openemr.copilot.w2.retrieval.degraded'],
            'openemr.copilot.w2.retrieval.top_chunks' => ['openemr.copilot.w2.retrieval.top_chunks'],
            'gen_ai.system'                     => ['gen_ai.system'],
            'gen_ai.usage.input_tokens'         => ['gen_ai.usage.input_tokens'],
            'gen_ai.usage.cost'                 => ['gen_ai.usage.cost'],
            'gen_ai.request.model'              => ['gen_ai.request.model'],
            'gen_ai.response.finish_reason'     => ['gen_ai.response.finish_reason'],
            // Narrow Langfuse-specific allowlist (exact-match, not prefix).
            'langfuse.session.id'               => ['langfuse.session.id'],
            'langfuse.user.id'                  => ['langfuse.user.id'],
        ];
    }

    #[DataProvider('forbiddenKeyProvider')]
    public function testForbiddenKeysAreBlocked(string $key): void
    {
        self::assertFalse(
            $this->callIsAllowedKey($key),
            sprintf('Expected key "%s" to be BLOCKED by isAllowedTelemetryKey', $key),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function forbiddenKeyProvider(): array
    {
        return [
            'patient name'       => ['patient.name'],
            'patient dob'        => ['patient.dob'],
            'patient mrn'        => ['patient.mrn'],
            'chart note text'    => ['chart.note_text'],
            'llm prompt'         => ['llm.prompt'],
            'llm completion'     => ['llm.completion'],
            'user email'         => ['user.email'],
            'http request body'  => ['http.request.body'],
            'db statement'       => ['db.statement'],
            'plain word'         => ['name'],
            'capital prefix'     => ['OPENEMR.copilot.x'],
            // Langfuse allowlist is narrow exact-match, not prefix —
            // arbitrary langfuse.* keys must still be blocked.
            'langfuse arbitrary' => ['langfuse.tag.foo'],
            'langfuse trace id'  => ['langfuse.trace.id'],
            'leading whitespace' => [' openemr.copilot.x'],
        ];
    }

    public function testForbiddenEventNamesAreNotInAllowedConstant(): void
    {
        $allowed = $this->allowedEventNames();

        self::assertNotContains('chart.read', $allowed);
        self::assertNotContains('llm.prompt_sent', $allowed);
        self::assertNotContains('user.login', $allowed);
    }

    public function testKnownClinicalCopilotEventsAreAllowed(): void
    {
        $allowed = $this->allowedEventNames();

        self::assertContains('clinical_copilot.briefing_generated', $allowed);
        self::assertContains('clinical_copilot.fallback_used', $allowed);
        self::assertContains('clinical_copilot.cache_hit', $allowed);
    }

    /**
     * @return list<string>
     */
    private function allowedEventNames(): array
    {
        $reflection = new ReflectionClass(CoPilotService::class);
        $constant = $reflection->getConstant('ALLOWED_EVENT_NAMES');
        self::assertIsArray($constant, 'ALLOWED_EVENT_NAMES must be a class constant array');

        return array_values(array_filter($constant, 'is_string'));
    }
}
