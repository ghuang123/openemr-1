<?php

/**
 * EvidenceRetrieverAdapterTest - supervisor-bound retrieval span attributes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\BM25Retriever;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrieverAdapter;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval\FakeRerankerLlmClient;
use PHPUnit\Framework\TestCase;

final class EvidenceRetrieverAdapterTest extends TestCase
{
    public function testRetrieveSetsPhiSafeTopChunkScoreAttributes(): void
    {
        $observability = new SpyObservabilityService();
        $fake = new FakeRerankerLlmClient([
            'scores' => [
                ['chunk_id' => 1, 'score' => 9.0, 'rationale' => 'Directly answers.'],
                ['chunk_id' => 2, 'score' => 5.0, 'rationale' => 'Less direct.'],
                ['chunk_id' => 3, 'score' => 1.0, 'rationale' => 'Off topic.'],
            ],
        ]);
        $worker = new EvidenceRetrieverWorker(
            bm25: new BM25Retriever(self::corpus()),
            reranker: new HaikuReranker($fake),
        );
        $adapter = new EvidenceRetrieverAdapter($worker, observability: $observability);

        $observability->trace(
            'w2.retriever',
            static fn (): object => $adapter->retrieve('diabetes A1c target metformin asthma', [], 2),
        );

        $span = $observability->spansByName('w2.retriever')[0];
        self::assertSame(2, $span->attributes['openemr.copilot.w2.retrieval.rerank_top_k']);
        self::assertSame(2, $span->attributes['openemr.copilot.w2.retrieval.bm25_count']);

        $topChunks = $span->attributes['openemr.copilot.w2.retrieval.top_chunks'] ?? null;
        self::assertIsArray($topChunks);
        self::assertCount(2, $topChunks);
        $firstChunk = $topChunks[0] ?? null;
        self::assertIsArray($firstChunk);
        self::assertSame(1, $firstChunk['chunk_id']);
        self::assertArrayHasKey('bm25_score', $firstChunk);
        self::assertSame(9.0, $firstChunk['rerank_score']);
        self::assertSame(1, $firstChunk['final_rank']);
        self::assertArrayNotHasKey('chunk_text', $firstChunk);
        self::assertArrayNotHasKey('source_doc', $firstChunk);
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private static function corpus(): array
    {
        return [
            [
                'id'              => 1,
                'chunk_text'      => 'Type 2 diabetes HbA1c target guidance for most adults.',
                'source_doc'      => 'ADA Standards',
                'page_or_section' => 'p47',
            ],
            [
                'id'              => 2,
                'chunk_text'      => 'Metformin is a common first-line medication in type 2 diabetes.',
                'source_doc'      => 'ADA Standards',
                'page_or_section' => 'p82',
            ],
            [
                'id'              => 3,
                'chunk_text'      => 'Asthma reliever inhaler guidance.',
                'source_doc'      => 'GINA',
                'page_or_section' => 'track1',
            ],
        ];
    }
}
