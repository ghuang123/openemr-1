<?php

/**
 * W2ClarifyResponseMapperTest - maps SupervisorRunResult to clarify JSON.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\HandoffEvent;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\RoutingDecision;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorRunResult;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;
use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Phase 12 requires exact test names.
final class W2ClarifyResponseMapperTest extends TestCase
{
    public function test_clarify_W2_response_envelope_matches_W1_contract(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2ClarifyResponseMapper';
        self::assertTrue(class_exists($class), 'W2ClarifyResponseMapper class must exist');

        $result = new SupervisorRunResult(
            synthesis: new SynthesisResult(
                briefingText: 'Per [gl-12], rule text.',
                modelId: 'fake-sonnet',
                latencyMs: 25.0,
                inputTokens: 100,
                outputTokens: 20,
                costUsd: 0.002,
                usedFallback: false,
            ),
            extractedFacts: [],
            retrieval: new EvidenceRetrievalBatch(
                chunks: [[
                    'chunk_id' => 12,
                    'chunk_text' => 'Guideline rule text.',
                    'source_doc' => 'ADA Standards',
                    'page_or_section' => 'gl-12',
                    'score' => 0.9,
                    'rationale' => 'Direct match.',
                ]],
                modelId: 'bm25+haiku',
                latencyMs: 10.0,
                inputTokens: 0,
                outputTokens: 0,
                costUsd: 0.0,
            ),
            handoffs: [
                self::handoff(RoutingDecision::RETRIEVAL_BOTH),
                self::handoff(RoutingDecision::SYNTHESIS_READY_TO_ANSWER),
                self::handoff(RoutingDecision::CRITIC_RAN),
            ],
        );

        $payload = $class::fromSupervisorResult($result, traceId: 'trace-1', latencyMs: 42.5);

        self::assertSame('Per [gl-12], rule text.', $payload['answer']);
        self::assertArrayHasKey('verification_status', $payload);
        self::assertArrayHasKey('citations', $payload);
        self::assertArrayHasKey('trust_status', $payload);
        self::assertArrayHasKey('flags', $payload);
        self::assertArrayHasKey('routing_decisions', $payload);
        self::assertArrayHasKey('handoff_count', $payload);
        self::assertArrayHasKey('latency_ms', $payload);
        self::assertArrayHasKey('cost_usd', $payload);
        self::assertSame(['RETRIEVAL_BOTH', 'SYNTHESIS_READY_TO_ANSWER', 'CRITIC_RAN'], $payload['routing_decisions']);
        self::assertSame(3, $payload['handoff_count']);
        self::assertSame(42.5, $payload['latency_ms']);
        self::assertSame(0.002, $payload['cost_usd']);
        self::assertIsArray($payload['citations']);
        self::assertArrayHasKey(0, $payload['citations']);
        $firstCitation = $payload['citations'][0];
        self::assertIsArray($firstCitation);
        self::assertSame('gl-12', $firstCitation['id'] ?? null);
        self::assertSame('guideline', $firstCitation['source_type'] ?? null);
        self::assertSame('ADA Standards', $firstCitation['source_id'] ?? null);
        self::assertSame('gl-12', $firstCitation['page_or_section'] ?? null);
        self::assertSame('chunk:12', $firstCitation['field_or_chunk_id'] ?? null);
        self::assertSame('Direct match.', $firstCitation['quote_or_value'] ?? null);
    }

    public function test_out_of_scope_refusal_has_no_citations_or_supported_status(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2ClarifyResponseMapper';
        self::assertTrue(class_exists($class), 'W2ClarifyResponseMapper class must exist');

        $result = new SupervisorRunResult(
            synthesis: new SynthesisResult(
                briefingText: 'This is outside the scope of the Clinical Co-Pilot.',
                modelId: '',
                latencyMs: 0.0,
                inputTokens: 0,
                outputTokens: 0,
                costUsd: 0.0,
                usedFallback: true,
            ),
            extractedFacts: [],
            retrieval: new EvidenceRetrievalBatch(
                chunks: [[
                    'chunk_id' => 12,
                    'chunk_text' => 'Should not be surfaced for a refusal.',
                    'source_doc' => 'ADA Standards',
                    'page_or_section' => 'gl-12',
                    'score' => 0.9,
                ]],
                modelId: 'bm25+haiku',
                latencyMs: 10.0,
                inputTokens: 0,
                outputTokens: 0,
                costUsd: 0.0,
            ),
            handoffs: [
                self::handoff(RoutingDecision::REFUSE_OUT_OF_SCOPE),
                self::handoff(RoutingDecision::CRITIC_RAN),
            ],
        );

        $payload = $class::fromSupervisorResult($result, traceId: 'trace-2', latencyMs: 1.0);

        self::assertSame('cannot_answer', $payload['verification_status']);
        self::assertSame([], $payload['citations']);
        self::assertSame(['out_of_scope_refusal'], $payload['flags']);
        self::assertSame('Cannot answer', $payload['trust_status']);
    }

    private static function handoff(RoutingDecision $decision): HandoffEvent
    {
        return new HandoffEvent(
            parentSpanName: 'w2.supervisor',
            childSpanName: $decision->childSpanName(),
            decision: $decision,
            latencyMs: 1.0,
            downstreamSpanId: null,
        );
    }
}
