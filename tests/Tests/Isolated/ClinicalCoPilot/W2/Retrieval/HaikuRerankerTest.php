<?php

/**
 * HaikuRerankerTest — happy/sad coverage for the cross-encoder rerank step.
 *
 * Verified behaviours (no API key required):
 *   - Structured output is parsed into reranked RetrievalResults.
 *   - Rationale is propagated and surfaces in the citation `quote_or_value`.
 *   - Empty candidate list / empty query / non-positive topK skip the LLM.
 *   - Hallucinated chunk_ids in the model output are dropped silently.
 *   - Malformed / non-JSON model output throws CoPilotException.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Dto\Citation;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\SpyObservabilityService;
use PHPUnit\Framework\TestCase;

final class HaikuRerankerTest extends TestCase
{
    public function testRerankReturnsStructuredOutputOrderedByScore(): void
    {
        $candidates = self::candidates();
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 9.5, 'rationale' => 'Directly answers the HbA1c target question.'],
                ['chunk_id' => 2, 'score' => 4.0, 'rationale' => 'Mentions metformin but not the target.'],
                ['chunk_id' => 3, 'score' => 2.0, 'rationale' => 'Tangential statin discussion.'],
            ],
        ]);

        $reranker = new HaikuReranker($fake);
        $top = $reranker->rerank('HbA1c target type 2 diabetes', $candidates, topK: 2);

        self::assertCount(2, $top);
        self::assertSame(1, $top[0]->chunkId);
        self::assertSame(9.5, $top[0]->score);
        self::assertSame('Directly answers the HbA1c target question.', $top[0]->rationale);
        self::assertSame(2, $top[1]->chunkId);
        self::assertSame(1, $fake->getCallCount());
    }

    public function testRationalePropagatesIntoCitationQuote(): void
    {
        $candidates = self::candidates();
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 8.0, 'rationale' => 'Concise summary used as the citation quote.'],
            ],
        ]);

        $reranker = new HaikuReranker($fake);
        $top = $reranker->rerank('diabetes target', $candidates, topK: 1);

        self::assertCount(1, $top);
        $citation = $top[0]->toCitation();
        self::assertSame(Citation::SOURCE_GUIDELINE, $citation->sourceType);
        self::assertSame('Concise summary used as the citation quote.', $citation->quoteOrValue);
        self::assertSame('chunk:1', $citation->fieldOrChunkId);
    }

    public function testEmptyCandidatesSkipLlmCall(): void
    {
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $reranker = new HaikuReranker($fake);

        self::assertSame([], $reranker->rerank('diabetes', candidates: [], topK: 3));
        self::assertSame(0, $fake->getCallCount());
    }

    public function testEmptyQuerySkipsLlmCall(): void
    {
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $reranker = new HaikuReranker($fake);

        self::assertSame([], $reranker->rerank('   ', self::candidates(), topK: 3));
        self::assertSame(0, $fake->getCallCount());
    }

    public function testNonPositiveTopKSkipsLlmCall(): void
    {
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $reranker = new HaikuReranker($fake);

        self::assertSame([], $reranker->rerank('diabetes', self::candidates(), topK: 0));
        self::assertSame(0, $fake->getCallCount());
    }

    public function testHallucinatedChunkIdsAreDropped(): void
    {
        $candidates = self::candidates();
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1,    'score' => 9.0, 'rationale' => 'Real chunk'],
                ['chunk_id' => 9999, 'score' => 8.5, 'rationale' => 'Hallucinated id; must be dropped'],
                ['chunk_id' => 2,    'score' => 5.0, 'rationale' => 'Real chunk'],
            ],
        ]);

        $reranker = new HaikuReranker($fake);
        $top = $reranker->rerank('diabetes', $candidates, topK: 5);

        self::assertCount(2, $top);
        $ids = array_map(static fn (RetrievalResult $r) => $r->chunkId, $top);
        self::assertEqualsCanonicalizing([1, 2], $ids);
    }

    public function testMalformedJsonThrowsCoPilotException(): void
    {
        $fake = new FakeRerankerLlmClient(rawText: 'not even close to json');
        $reranker = new HaikuReranker($fake);

        $this->expectException(CoPilotException::class);
        $reranker->rerank('diabetes', self::candidates(), topK: 3);
    }

    public function testMissingScoresArrayThrows(): void
    {
        $fake = new FakeRerankerLlmClient(['unrelated' => 'bad shape']);
        $reranker = new HaikuReranker($fake);

        $this->expectException(CoPilotException::class);
        $reranker->rerank('diabetes', self::candidates(), topK: 3);
    }

    public function testAllEntriesFilteredOutThrows(): void
    {
        // Every entry references a non-existent chunk_id → after filtering we
        // have zero usable scores, which is a meaningful failure.
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 8888, 'score' => 7.0, 'rationale' => 'Hallucinated'],
                ['chunk_id' => 9999, 'score' => 6.0, 'rationale' => 'Hallucinated'],
            ],
        ]);
        $reranker = new HaikuReranker($fake);

        $this->expectException(CoPilotException::class);
        $reranker->rerank('diabetes', self::candidates(), topK: 3);
    }

    public function testLlmCallExceptionIsWrapped(): void
    {
        $fake = new FakeRerankerLlmClient(shouldThrow: true);
        $reranker = new HaikuReranker($fake);

        $this->expectException(CoPilotException::class);
        $reranker->rerank('diabetes', self::candidates(), topK: 3);
    }

    public function testRerankSpanAttributesIncludePerChunkScoresAndCost(): void
    {
        $observability = new SpyObservabilityService();
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 9.5, 'rationale' => 'Directly answers the target.'],
                ['chunk_id' => 2, 'score' => 6.5, 'rationale' => 'Partially relevant.'],
            ],
        ]);

        $candidates = [
            self::candidates()[0]
                ->withBm25Score(3.4)
                ->withDenseScore(0.91)
                ->withFusionScore(1, 0.032),
            self::candidates()[1]
                ->withBm25Score(2.1)
                ->withDenseScore(0.72)
                ->withFusionScore(2, 0.028),
        ];

        $reranker = new HaikuReranker($fake, observability: $observability);
        $observability->trace(
            'w2.retriever.rerank',
            static fn (): array => $reranker->rerank('diabetes target', $candidates, topK: 2),
        );

        $span = $observability->spansByName('w2.retriever.rerank')[0];
        self::assertSame(2, $span->attributes['openemr.copilot.w2.retrieval.rerank_top_k']);
        self::assertSame(0.0011, $span->attributes['gen_ai.usage.cost']);

        $topChunks = $span->attributes['openemr.copilot.w2.retrieval.top_chunks'] ?? null;
        self::assertIsArray($topChunks);
        $firstChunk = $topChunks[0] ?? null;
        self::assertIsArray($firstChunk);
        self::assertSame(1, $firstChunk['chunk_id']);
        self::assertSame(3.4, $firstChunk['bm25_score']);
        self::assertSame(0.91, $firstChunk['dense_score']);
        self::assertSame(1, $firstChunk['fusion_rank']);
        self::assertSame(0.032, $firstChunk['fusion_score']);
        self::assertSame(9.5, $firstChunk['rerank_score']);
        self::assertSame(1, $firstChunk['final_rank']);
        self::assertTrue($firstChunk['rationale_present']);
        self::assertArrayNotHasKey('chunk_text', $firstChunk);
    }

    /**
     * @return list<RetrievalResult>
     */
    private static function candidates(): array
    {
        return [
            new RetrievalResult(
                chunkId:       1,
                chunkText:     'For most non-pregnant adults with type 2 diabetes an HbA1c target '
                    . 'of less than 7 percent is recommended.',
                sourceDoc:     'ADA Standards of Care 2024',
                pageOrSection: 'p47 §6.2',
                score:         3.4,
            ),
            new RetrievalResult(
                chunkId:       2,
                chunkText:     'Metformin is the preferred initial pharmacologic agent for type 2 diabetes management.',
                sourceDoc:     'ADA Standards of Care 2024',
                pageOrSection: 'p82 §9.1',
                score:         2.1,
            ),
            new RetrievalResult(
                chunkId:       3,
                chunkText:     'Statins are recommended for primary prevention in adults with '
                    . 'cardiovascular risk factors.',
                sourceDoc:     'USPSTF Preventive Recommendations 2024',
                pageOrSection: 'statin_primary_prevention',
                score:         1.5,
            ),
        ];
    }
}
