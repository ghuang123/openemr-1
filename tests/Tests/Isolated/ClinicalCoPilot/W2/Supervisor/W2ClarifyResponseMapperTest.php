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
                artifact: ['type' => 'lab_trend', 'series' => []],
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

        self::assertSame('Lab trend signals from the chart are shown below.', $payload['answer']);
        self::assertArrayHasKey('verification_status', $payload);
        self::assertArrayHasKey('citations', $payload);
        self::assertArrayHasKey('trust_status', $payload);
        self::assertArrayHasKey('flags', $payload);
        self::assertArrayHasKey('routing_decisions', $payload);
        self::assertArrayHasKey('handoff_count', $payload);
        self::assertArrayHasKey('latency_ms', $payload);
        self::assertArrayHasKey('cost_usd', $payload);
        self::assertSame(['type' => 'lab_trend', 'series' => []], $payload['artifact']);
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

    public function test_patient_fact_citation_maps_to_chart_source_contract(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2ClarifyResponseMapper';
        self::assertTrue(class_exists($class), 'W2ClarifyResponseMapper class must exist');

        $result = new SupervisorRunResult(
            synthesis: new SynthesisResult(
                briefingText: 'From [pf-42-8], Total cholesterol was 238.',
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
                    'chunk_id' => 8,
                    'chunk_text' => 'Total cholesterol 238 mg/dL observed 2026-04-30.',
                    'source_doc' => 'patient_fact:30007',
                    'page_or_section' => 'pf-42-8',
                    'score' => 0.82,
                    'rationale' => 'Relevant patient history fact.',
                ]],
                modelId: 'bm25+haiku',
                latencyMs: 10.0,
                inputTokens: 0,
                outputTokens: 0,
                costUsd: 0.0,
            ),
            handoffs: [
                self::handoff(RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY),
                self::handoff(RoutingDecision::SYNTHESIS_READY_TO_ANSWER),
                self::handoff(RoutingDecision::CRITIC_RAN),
            ],
        );

        $payload = $class::fromSupervisorResult($result, traceId: 'trace-1', latencyMs: 42.5);
        $citation = $payload['citations'][0] ?? [];

        self::assertSame('patient_fact', $citation['source_type'] ?? null);
        self::assertSame('30007', $citation['source_id'] ?? null);
        self::assertSame('30007', $citation['document_id'] ?? null);
        self::assertSame('pf-42-8', $citation['field_or_chunk_id'] ?? null);
        self::assertSame('Relevant patient history fact.', $citation['quote_or_value'] ?? null);
    }

    public function test_latest_labs_source_backed_artifact_stays_supported_even_when_prose_fallback_triggered(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2ClarifyResponseMapper';
        self::assertTrue(class_exists($class), 'W2ClarifyResponseMapper class must exist');

        $result = new SupervisorRunResult(
            synthesis: new SynthesisResult(
                briefingText: 'Fallback prose that the UI will not render for this artifact.',
                modelId: 'fake-sonnet',
                latencyMs: 25.0,
                inputTokens: 100,
                outputTokens: 20,
                costUsd: 0.002,
                usedFallback: true,
                artifact: [
                    'type' => 'latest_labs',
                    'rows' => [[
                        'name' => 'LDL cholesterol',
                        'value' => '148',
                        'citation' => [
                            'source_type' => 'lab_pdf',
                            'source_id' => '30005',
                            'field_or_chunk_id' => '/tests/1/value',
                            'quote_or_value' => '148',
                        ],
                    ]],
                ],
            ),
            extractedFacts: [],
            retrieval: null,
            handoffs: [
                self::handoff(RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY),
                self::handoff(RoutingDecision::SYNTHESIS_READY_TO_ANSWER),
                self::handoff(RoutingDecision::CRITIC_RAN),
            ],
        );

        $payload = $class::fromSupervisorResult($result, traceId: 'trace-3', latencyMs: 42.5);

        self::assertSame('supported', $payload['verification_status']);
        self::assertSame('Latest available lab/source rows from the chart are shown below.', $payload['answer']);
        self::assertFalse($payload['used_fallback']);
        self::assertSame('Cited evidence', $payload['trust_status']);
        self::assertSame([], $payload['flags']);
        self::assertSame(85, $payload['confidence_signal']['score'] ?? null);
        self::assertStringContainsString(
            'Structured artifact rows include source-backed citation chips.',
            (string) ($payload['confidence_signal']['rationale'] ?? ''),
        );
    }

    public function test_starter_chip_artifact_clamps_critic_fallback_prose(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2ClarifyResponseMapper';
        self::assertTrue(class_exists($class), 'W2ClarifyResponseMapper class must exist');

        $result = new SupervisorRunResult(
            synthesis: new SynthesisResult(
                briefingText: "I'm not able to make that clinical decision.\n\n## Top Unresolved Signal Before Today's Visit\n\nLong fallback prose should not render before this starter-chip artifact.",
                modelId: 'fake-sonnet',
                latencyMs: 25.0,
                inputTokens: 100,
                outputTokens: 20,
                costUsd: 0.002,
                usedFallback: true,
                artifact: [
                    'type' => 'top_risk',
                    'signals' => [[
                        'title' => 'Past-due reminder',
                        'severity' => 'urgent',
                        'why' => 'Tobacco assessment is past due.',
                    ]],
                ],
            ),
            extractedFacts: [],
            retrieval: null,
            handoffs: [
                self::handoff(RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY),
                self::handoff(RoutingDecision::SYNTHESIS_READY_TO_ANSWER),
                self::handoff(RoutingDecision::CRITIC_RAN),
            ],
        );

        $payload = $class::fromSupervisorResult($result, traceId: 'trace-4', latencyMs: 42.5);

        self::assertSame('Top unresolved chart signals found in the record are shown below.', $payload['answer']);
        self::assertStringNotContainsString("I'm not able", (string) $payload['answer']);
        self::assertStringNotContainsString('##', (string) $payload['answer']);
        self::assertSame('top_risk', $payload['artifact']['type'] ?? null);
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
        self::assertNull($payload['artifact']);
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
