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
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use PHPUnit\Framework\TestCase;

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
                'chunk_text'      => 'For most non-pregnant adults with type 2 diabetes a hemoglobin A1c (HbA1c) target of less than 7 percent is recommended.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p47 §6.2',
            ],
            [
                'id'              => 2,
                'chunk_text'      => 'Metformin is the preferred initial pharmacologic agent for type 2 diabetes management in most adults.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p82 §9.1',
            ],
            [
                'id'              => 3,
                'chunk_text'      => 'Statins are recommended for primary prevention of cardiovascular disease in adults aged 40 to 75.',
                'source_doc'      => 'USPSTF Preventive Recommendations 2024',
                'page_or_section' => 'statin_primary_prevention',
            ],
            [
                'id'              => 4,
                'chunk_text'      => 'Comprehensive foot evaluation in diabetes should test for loss of protective sensation using a 10-g monofilament plus a tuning fork at 128 Hz.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p150 §11.3',
            ],
            [
                'id'              => 5,
                'chunk_text'      => 'In adults aged 60 and older, JNC8 recommends pharmacologic treatment to lower blood pressure at systolic 150 mmHg or higher.',
                'source_doc'      => 'JNC8 Hypertension Panel Report',
                'page_or_section' => 'recommendation_1',
            ],
            [
                'id'              => 6,
                'chunk_text'      => 'COPD diagnosis requires post-bronchodilator FEV1/FVC less than 0.70 confirming persistent airflow limitation.',
                'source_doc'      => 'GOLD COPD Report 2024',
                'page_or_section' => 'ch1_definition',
            ],
            [
                'id'              => 7,
                'chunk_text'      => 'GINA recommends as-needed low-dose ICS-formoterol as the preferred reliever for asthma in Track 1.',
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
}
