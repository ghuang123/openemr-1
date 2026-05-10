<?php

/**
 * DirectObservabilityServiceTest — covers trace-level Langfuse fields that
 * make production sessions searchable in the Langfuse UI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Observability;

use OpenEMR\ClinicalCoPilot\Observability\DirectObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseIngestionEmitter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;

final class DirectObservabilityServiceTest extends TestCase
{
    public function testTraceCreateUsesLangfuseSessionAndUserAttributes(): void
    {
        $emitter = new LangfuseIngestionEmitter(
            'http://example.invalid/api/public/ingestion',
            'pk-test',
            'sk-test',
            1.0,
            new NullLogger(),
        );
        $service = new DirectObservabilityService($emitter, null, ['service.name' => 'test-service']);

        $service->trace(
            'clinical_copilot.voice_scribe.insight',
            static fn (): string => 'ok',
            [
                'langfuse.session.id' => 'workflow-session-1',
                'langfuse.user.id'    => '7',
            ],
        );

        $batch = $this->queuedBatch($emitter);
        self::assertSame('trace-create', $batch[0]['type']);
        $body = $batch[0]['body'] ?? null;
        self::assertIsArray($body);
        $metadata = $body['metadata'] ?? null;
        self::assertIsArray($metadata);
        self::assertSame('workflow-session-1', $body['sessionId']);
        self::assertSame('7', $body['userId']);
        self::assertSame('test-service', $metadata['service.name']);
    }

    public function testSpanPreviewInputAndOutputFieldsAreMappedFromReservedAttributes(): void
    {
        $emitter = new LangfuseIngestionEmitter(
            'http://example.invalid/api/public/ingestion',
            'pk-test',
            'sk-test',
            1.0,
            new NullLogger(),
        );
        $service = new DirectObservabilityService($emitter);

        $service->trace(
            'w2.retriever',
            function () use ($service): string {
                $service->setCurrentSpanAttributes([
                    'langfuse.observation.output' => [
                        'chunk_count' => 3,
                        'sources'     => [['id' => 'pf-42-1', 'page_or_section' => 'p1']],
                    ],
                    'openemr.copilot.w2.latency_ms' => 12.5,
                ]);
                return 'ok';
            },
            [
                'langfuse.observation.input' => [
                    'decision_reason' => 'retrieval_patient_facts_only',
                    'query_hash'      => 'abc123',
                    'top_k'           => 8,
                ],
                'openemr.copilot.w2.handoff_type' => 'retriever',
            ],
        );

        $batch = $this->queuedBatch($emitter);
        $spanCreate = $this->firstBodyOfType($batch, 'span-create');
        $spanUpdate = $this->firstBodyOfType($batch, 'span-update');

        self::assertSame('w2.retriever', $spanCreate['name'] ?? null);
        self::assertSame(
            [
                'decision_reason' => 'retrieval_patient_facts_only',
                'query_hash'      => 'abc123',
                'top_k'           => 8,
            ],
            $spanCreate['input'] ?? null,
        );
        self::assertSame('retriever', $spanCreate['metadata']['openemr.copilot.w2.handoff_type'] ?? null);
        self::assertArrayNotHasKey('langfuse.observation.input', $spanCreate['metadata'] ?? []);
        self::assertSame(3, $spanCreate['output']['chunk_count'] ?? null);
        self::assertSame('pf-42-1', $spanCreate['output']['sources'][0]['id'] ?? null);
        self::assertArrayNotHasKey('langfuse.observation.output', $spanCreate['metadata'] ?? []);

        self::assertSame(3, $spanUpdate['output']['chunk_count'] ?? null);
        self::assertSame('pf-42-1', $spanUpdate['output']['sources'][0]['id'] ?? null);
        self::assertSame(12.5, $spanUpdate['metadata']['openemr.copilot.w2.latency_ms'] ?? null);
        self::assertArrayNotHasKey('langfuse.observation.output', $spanUpdate['metadata'] ?? []);
    }

    public function testTraceScoresAlsoAttachToLatestGenerationObservation(): void
    {
        $emitter = new LangfuseIngestionEmitter(
            'http://example.invalid/api/public/ingestion',
            'pk-test',
            'sk-test',
            1.0,
            new NullLogger(),
        );
        $service = new DirectObservabilityService($emitter);

        $service->trace(
            'w2.synthesis',
            function () use ($service): string {
                $service->emitGeneration('w2.synthesis.llm', 'claude-sonnet-4-6', 100, 20, 250.0, 0.01);
                return 'ok';
            },
        );
        $service->emitTraceScore('copilot_confidence', 85, 'NUMERIC', 'clarify_w2 | high confidence');

        $batch = $this->queuedBatch($emitter);
        $generation = $this->firstBodyOfType($batch, 'generation-create');
        $scores = array_values(array_filter(
            $batch,
            static fn (array $event): bool => ($event['type'] ?? null) === 'score-create',
        ));

        self::assertCount(2, $scores, 'Score should be emitted at trace level and linked to the latest generation.');
        self::assertArrayNotHasKey('observationId', $scores[0]['body'] ?? []);
        self::assertSame($generation['id'], $scores[1]['body']['observationId'] ?? null);
        self::assertSame('copilot_confidence', $scores[1]['body']['name'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queuedBatch(LangfuseIngestionEmitter $emitter): array
    {
        $prop = new ReflectionProperty(LangfuseIngestionEmitter::class, 'batch');
        $value = $prop->getValue($emitter);
        self::assertIsArray($value);

        /** @var list<array<string, mixed>> $batch */
        $batch = array_values($value);
        return $batch;
    }

    /**
     * @param list<array<string, mixed>> $batch
     * @return array<string, mixed>
     */
    private function firstBodyOfType(array $batch, string $type): array
    {
        foreach ($batch as $event) {
            if (($event['type'] ?? null) !== $type) {
                continue;
            }
            $body = $event['body'] ?? null;
            self::assertIsArray($body);
            return $body;
        }

        self::fail('Missing Langfuse event type: ' . $type);
    }
}
