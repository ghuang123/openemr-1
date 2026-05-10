<?php

/**
 * EvidenceRetrieverWorker — orchestrates BM25 + Haiku rerank.
 *
 * Flow:
 *   1. BM25Retriever returns top-N candidates (default N=50).
 *   2. HaikuReranker reranks to top-K (default K=3) with per-chunk rationale.
 *   3. The worker attaches a citation block per result via
 *      RetrievalResult::toCitation().
 *
 * Empty-input guarantees:
 *   - Empty corpus (BM25 returns []) → returns []; never invokes Haiku.
 *   - Empty / whitespace-only query → returns []; never invokes Haiku.
 *   - $topK <= 0 → returns []; never invokes Haiku.
 *
 * Latency budget = BM25 (~30ms) + Haiku (~1.5s) ≈ 1.6s per call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class EvidenceRetrieverWorker implements RetrieverInterface
{
    public const DEFAULT_BM25_TOP_N = 50;
    public const DEFAULT_FUSION_TOP_N = 20;
    public const DEFAULT_FINAL_TOP_K = 3;

    public function __construct(
        private readonly BM25Retriever $bm25,
        private readonly HaikuReranker $reranker,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $bm25TopN = self::DEFAULT_BM25_TOP_N,
        private readonly ?DenseRetrieverInterface $dense = null,
        private readonly ?RRFFuser $fuser = null,
        private readonly int $fusionTopN = self::DEFAULT_FUSION_TOP_N,
    ) {
        if ($bm25TopN <= 0) {
            throw new \DomainException('EvidenceRetrieverWorker: bm25TopN must be positive');
        }
        if ($fusionTopN <= 0) {
            throw new \DomainException('EvidenceRetrieverWorker: fusionTopN must be positive');
        }
    }

    /**
     * @return list<RetrievalResult>
     */
    public function retrieve(string $query, int $topK = self::DEFAULT_FINAL_TOP_K, ?int $pid = null): array
    {
        if (trim($query) === '' || $topK <= 0) {
            return [];
        }

        $bm25Started = microtime(true);
        $bm25Candidates  = $this->bm25->retrieve($query, $this->bm25TopN);
        $bm25LatencyMs = (microtime(true) - $bm25Started) * 1000.0;

        $denseGuidelines = [];
        $densePatient = [];
        if ($this->dense !== null) {
            try {
                $denseGuidelines = $this->dense->retrieveGuidelines($query, $this->bm25TopN);
                if ($pid !== null) {
                    $densePatient = $this->dense->retrievePatientFacts($query, $pid, 10);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('EvidenceRetrieverWorker: dense retrieval failed; falling back to BM25 only', [
                    'exception' => $e::class,
                ]);
                $denseGuidelines = [];
                $densePatient = [];
            }
        }

        $candidates = $this->fusionCandidates($bm25Candidates, $denseGuidelines, $densePatient);

        if (count($candidates) === 0) {
            $this->logger->info('EvidenceRetrieverWorker: retrieval returned no candidates', [
                'bm25_latency_ms' => round($bm25LatencyMs, 1),
                'corpus_size'     => $this->bm25->corpusSize(),
                'dense_enabled'   => $this->dense !== null,
            ]);
            return [];
        }

        // If BM25 already produced fewer than topK candidates, we can skip
        // the rerank entirely — there is nothing to reorder. Skipping saves
        // a $0.011 LLM call when the corpus is small or the query niche.
        if (count($candidates) <= $topK) {
            $this->logger->info('EvidenceRetrieverWorker: BM25 candidates ≤ topK, skipping rerank', [
                'bm25_count'      => count($candidates),
                'top_k'           => $topK,
                'bm25_latency_ms' => round($bm25LatencyMs, 1),
            ]);
            return $candidates;
        }

        $rerankStarted = microtime(true);
        try {
            $reranked = $this->reranker->rerank($query, $candidates, $topK);
        } catch (\Throwable $e) {
            $rerankLatency = (microtime(true) - $rerankStarted) * 1000.0;
            $this->logger->warning('EvidenceRetrieverWorker: rerank failed; returning fused candidates', [
                'exception'         => $e::class,
                'candidate_count'    => count($candidates),
                'returned_count'     => min($topK, count($candidates)),
                'rerank_latency_ms'  => round($rerankLatency, 1),
            ]);
            return array_slice($candidates, 0, $topK);
        }
        $rerankLatency = (microtime(true) - $rerankStarted) * 1000.0;

        $this->logger->info('EvidenceRetrieverWorker: rerank completed', [
            'bm25_count'        => count($bm25Candidates),
            'dense_guidelines'  => count($denseGuidelines),
            'dense_patient'     => count($densePatient),
            'fusion_count'      => count($candidates),
            'returned_count'    => count($reranked),
            'top_k'             => $topK,
            'bm25_latency_ms'   => round($bm25LatencyMs, 1),
            'rerank_latency_ms' => round($rerankLatency, 1),
        ]);

        return $reranked;
    }

    /**
     * @param list<RetrievalResult> $bm25Candidates
     * @param list<RetrievalResult> $denseGuidelines
     * @param list<RetrievalResult> $densePatient
     * @return list<RetrievalResult>
     */
    private function fusionCandidates(
        array $bm25Candidates,
        array $denseGuidelines,
        array $densePatient,
    ): array {
        if ($this->fuser === null) {
            return $bm25Candidates;
        }

        return $this->fuser->fuse([
            'bm25'             => $bm25Candidates,
            'dense_guidelines' => $denseGuidelines,
            'dense_patient'    => $densePatient,
        ], $this->fusionTopN);
    }
}
