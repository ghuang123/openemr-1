<?php

/**
 * EvidenceRetrieverWorkerTest — orchestration test: BM25 → Haiku → top-K.
 *
 * Verified behaviours (no API key required):
 *   - Happy path: BM25 selects candidates, Haiku reranks, citations attach.
 *   - Empty corpus / empty query / non-positive topK return [] without LLM call.
 *   - When BM25 produces ≤topK candidates the rerank is skipped (cost saving).
 *   - The orchestrator preserves Haiku's score order in the final result.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Dto\Citation;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\BM25Retriever;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\DenseRetrieverInterface;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RRFFuser;
use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Spec requires exact Phase 4 test names.
final class EvidenceRetrieverWorkerTest extends TestCase
{
    public function testHappyPathReturnsTopKWithCitations(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        // The BM25 ranking for "diabetes A1c target" picks chunks 1, 2, 9 first.
        // The fake reranker rescores them so chunk 1 wins (most directly relevant).
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 9.5, 'rationale' => 'Direct A1c target.'],
                ['chunk_id' => 2, 'score' => 6.0, 'rationale' => 'Metformin first-line.'],
                ['chunk_id' => 9, 'score' => 3.0, 'rationale' => 'Lipid panel cadence.'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
            bm25TopN: 50,
        );

        $results = $worker->retrieve('diabetes A1c target type 2', topK: 3);

        self::assertCount(3, $results);
        self::assertSame(1, $results[0]->chunkId);
        self::assertSame(9.5, $results[0]->score);
        self::assertGreaterThanOrEqual($results[1]->score, $results[0]->score);
        self::assertGreaterThanOrEqual($results[2]->score, $results[1]->score);

        $citation = $results[0]->toCitation();
        self::assertSame(Citation::SOURCE_GUIDELINE, $citation->sourceType);
        self::assertSame('ADA Standards of Care 2024', $citation->sourceId);
        self::assertSame('chunk:1', $citation->fieldOrChunkId);
    }

    public function testEmptyCorpusReturnsEmptyAndSkipsRerank(): void
    {
        $bm25 = new BM25Retriever([]);
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
        );

        self::assertSame([], $worker->retrieve('anything', topK: 3));
        self::assertSame(0, $fake->getCallCount(), 'Empty corpus must not trigger an LLM call');
    }

    public function testEmptyQueryReturnsEmptyAndSkipsRerank(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
        );

        self::assertSame([], $worker->retrieve('   ', topK: 3));
        self::assertSame(0, $fake->getCallCount(), 'Empty query must not trigger an LLM call');
    }

    public function testNonPositiveTopKReturnsEmpty(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
        );

        self::assertSame([], $worker->retrieve('diabetes', topK: 0));
        self::assertSame(0, $fake->getCallCount());
    }

    public function testRerankIsSkippedWhenBm25CountAlreadyAtOrBelowTopK(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        $fake = new FakeRerankerLlmClient(['scores' => []]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
            bm25TopN: 50,
        );

        // "monofilament tuning fork" is a rare-token query — BM25 returns
        // exactly one matching chunk, which is at-or-below topK=3, so the
        // worker skips the rerank entirely.
        $results = $worker->retrieve('monofilament tuning fork', topK: 3);

        self::assertCount(1, $results);
        self::assertSame(4, $results[0]->chunkId);
        self::assertSame(0, $fake->getCallCount(), 'Rerank must be skipped when BM25 ≤ topK');
    }

    public function testCitationsArePresentForEveryReturnedResult(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 8.0, 'rationale' => 'A1c target rationale.'],
                ['chunk_id' => 2, 'score' => 5.0, 'rationale' => 'Metformin rationale.'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
        );

        $results = $worker->retrieve('diabetes A1c metformin', topK: 2);

        self::assertNotEmpty($results);
        foreach ($results as $r) {
            $citation = $r->toCitation();
            self::assertNotSame('', $citation->sourceId);
            self::assertNotSame('', $citation->pageOrSection);
            self::assertNotSame('', $citation->fieldOrChunkId);
            self::assertNotSame('', $citation->quoteOrValue);
            self::assertSame(Citation::SOURCE_GUIDELINE, $citation->sourceType);
        }
    }

    public function testBadBm25TopNThrows(): void
    {
        $bm25 = new BM25Retriever(self::corpus());
        $fake = new FakeRerankerLlmClient(['scores' => []]);

        $this->expectException(\DomainException::class);
        new EvidenceRetrieverWorker(
            bm25: $bm25,
            reranker: new HaikuReranker($fake),
            bm25TopN: 0,
        );
    }

    public function test_runs_bm25_and_dense_in_parallel(): void
    {
        $dense = self::denseSpy(
            guidelines: [self::denseResult(8, 'dense guideline')],
            patientFacts: [self::denseResult(10, 'dense patient fact')],
        );
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 7.0, 'rationale' => 'bm25'],
                ['chunk_id' => 8, 'score' => 9.0, 'rationale' => 'dense guideline'],
                ['chunk_id' => 10, 'score' => 8.0, 'rationale' => 'dense patient'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
            dense:    $dense,
            fuser:    new RRFFuser(),
        );

        $worker->retrieve('diabetes', 3, 37);

        self::assertSame(1, $dense->guidelineCalls);
        self::assertSame(1, $dense->patientCalls);
    }

    public function test_fuses_results_via_rrf(): void
    {
        $dense = self::denseSpy(guidelines: [self::denseResult(1, 'dense duplicate')]);
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 9.0, 'rationale' => 'fused duplicate'],
                ['chunk_id' => 2, 'score' => 5.0, 'rationale' => 'bm25 only'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
            dense:    $dense,
            fuser:    new RRFFuser(),
        );

        $worker->retrieve('diabetes', 2);

        $prompt = self::lastUserPrompt($fake);
        self::assertStringContainsString('chunk_id=1', $prompt);
        self::assertLessThan(
            strpos($prompt, 'chunk_id=2'),
            strpos($prompt, 'chunk_id=1'),
            'Chunk present in BM25 and dense should be earlier in the fused candidate prompt',
        );
    }

    public function test_passes_top_20_to_haiku_rerank(): void
    {
        $scores = [];
        for ($chunkId = 1; $chunkId <= 20; $chunkId++) {
            $scores[] = ['chunk_id' => $chunkId, 'score' => 10.0 - ($chunkId / 100.0), 'rationale' => 'ranked'];
        }
        $fake = new FakeRerankerLlmClient(['scores' => $scores]);
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::largeCorpus(30)),
            reranker: new HaikuReranker($fake),
            fuser:    new RRFFuser(),
        );

        $worker->retrieve('sharedterm', 3);

        self::assertSame(20, substr_count(self::lastUserPrompt($fake), '--- chunk_id='));
    }

    public function test_dense_throws_falls_back_to_bm25_only(): void
    {
        $dense = self::denseSpy(throw: true);
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 8.0, 'rationale' => 'bm25 fallback'],
                ['chunk_id' => 2, 'score' => 5.0, 'rationale' => 'bm25 fallback'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
            dense:    $dense,
            fuser:    new RRFFuser(),
        );

        $results = $worker->retrieve('diabetes', 2, 37);

        self::assertNotEmpty($results);
        self::assertSame(1, $dense->guidelineCalls);
        self::assertSame(0, $dense->patientCalls, 'Patient dense query is skipped after guideline dense throws');
    }

    public function test_rerank_failure_returns_bm25_candidates_without_throwing(): void
    {
        $fake = new FakeRerankerLlmClient(
            structuredPayload: ['scores' => []],
            shouldThrow: true,
        );
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
            bm25TopN: 50,
        );

        $results = $worker->retrieve('diabetes A1c metformin lipid', 3);

        self::assertCount(3, $results);
        self::assertContains(1, array_map(static fn (RetrievalResult $r): int => $r->chunkId, $results));
        self::assertContains(2, array_map(static fn (RetrievalResult $r): int => $r->chunkId, $results));
    }

    public function test_skips_patient_facts_query_when_pid_null(): void
    {
        $dense = self::denseSpy(guidelines: [self::denseResult(8, 'dense guideline')]);
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 8.0, 'rationale' => 'bm25'],
                ['chunk_id' => 8, 'score' => 9.0, 'rationale' => 'dense'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25:     new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
            dense:    $dense,
            fuser:    new RRFFuser(),
        );

        $worker->retrieve('diabetes', 2);

        self::assertSame(1, $dense->guidelineCalls);
        self::assertSame(0, $dense->patientCalls);
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private static function corpus(): array
    {
        // Same shape as BM25RetrieverTest::tinyCorpus — kept inlined so the
        // two test files have no inter-test coupling.
        return [
            [
                'id'              => 1,
                'chunk_text'      => 'For most non-pregnant adults with type 2 diabetes a hemoglobin A1c '
                    . '(HbA1c) target of less than 7 percent is recommended.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p47 §6.2',
            ],
            [
                'id'              => 2,
                'chunk_text'      => 'Metformin is the preferred initial pharmacologic agent for type 2 '
                    . 'diabetes management in most adults.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p82 §9.1',
            ],
            [
                'id'              => 3,
                'chunk_text'      => 'Statins are recommended for primary prevention of cardiovascular '
                    . 'disease in adults aged 40 to 75.',
                'source_doc'      => 'USPSTF Preventive Recommendations 2024',
                'page_or_section' => 'statin_primary_prevention',
            ],
            [
                'id'              => 4,
                'chunk_text'      => 'Comprehensive foot evaluation in diabetes should test for loss of '
                    . 'protective sensation using a 10-g monofilament plus a tuning fork at 128 Hz.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p150 §11.3',
            ],
            [
                'id'              => 5,
                'chunk_text'      => 'In adults aged 60 and older, JNC8 recommends pharmacologic treatment '
                    . 'to lower blood pressure at systolic 150 mmHg or higher.',
                'source_doc'      => 'JNC8 Hypertension Panel Report',
                'page_or_section' => 'recommendation_1',
            ],
            [
                'id'              => 6,
                'chunk_text'      => 'COPD diagnosis requires post-bronchodilator FEV1/FVC less than 0.70 '
                    . 'confirming persistent airflow limitation.',
                'source_doc'      => 'GOLD COPD Report 2024',
                'page_or_section' => 'ch1_definition',
            ],
            [
                'id'              => 7,
                'chunk_text'      => 'GINA recommends as-needed low-dose ICS-formoterol as the preferred '
                    . 'reliever for asthma in Track 1.',
                'source_doc'      => 'GINA Asthma Strategy 2024',
                'page_or_section' => 'ch3_track1',
            ],
            [
                'id'              => 9,
                'chunk_text'      => 'Lipid panel measurement annually is recommended for all adults with diabetes.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p128 §10.3',
            ],
        ];
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private static function largeCorpus(int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'id'              => $i,
                'chunk_text'      => 'sharedterm clinical guideline chunk ' . $i,
                'source_doc'      => 'Synthetic Guidelines',
                'page_or_section' => 's' . $i,
            ];
        }
        return $rows;
    }

    private static function denseResult(int $chunkId, string $text): RetrievalResult
    {
        return new RetrievalResult(
            chunkId:       $chunkId,
            chunkText:     $text,
            sourceDoc:     'dense',
            pageOrSection: 'dense-' . $chunkId,
            score:         1.0,
        );
    }

    /**
     * @param list<RetrievalResult> $guidelines
     * @param list<RetrievalResult> $patientFacts
     * @return DenseRetrieverInterface&object{guidelineCalls:int,patientCalls:int}
     */
    private static function denseSpy(
        array $guidelines = [],
        array $patientFacts = [],
        bool $throw = false,
    ): DenseRetrieverInterface {
        return new class ($guidelines, $patientFacts, $throw) implements DenseRetrieverInterface {
            public int $guidelineCalls = 0;
            public int $patientCalls = 0;

            /**
             * @param list<RetrievalResult> $guidelines
             * @param list<RetrievalResult> $patientFacts
             */
            public function __construct(
                private readonly array $guidelines,
                private readonly array $patientFacts,
                private readonly bool $throw,
            ) {
            }

            #[\Override]
            public function retrieveGuidelines(string $query, int $topN = 50): array
            {
                $this->guidelineCalls++;
                if ($this->throw) {
                    throw new \RuntimeException('dense unavailable');
                }
                return array_slice($this->guidelines, 0, $topN);
            }

            #[\Override]
            public function retrievePatientFacts(string $query, int $pid, int $topN = 10): array
            {
                $this->patientCalls++;
                return array_slice($this->patientFacts, 0, $topN);
            }
        };
    }

    private static function lastUserPrompt(FakeRerankerLlmClient $fake): string
    {
        foreach ($fake->getLastMessages() as $message) {
            if ($message['role'] === 'user') {
                return $message['content'];
            }
        }
        return '';
    }
}
