<?php

/**
 * EvidenceRetrievalBatch — output of the supervisor's evidence-retrieval handoff.
 *
 * Wraps the reranked top-K guideline chunks plus the metadata the supervisor
 * needs for span tagging (model id, latency, cost). The chunks themselves
 * are the per-chunk {@see \OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult}
 * value objects produced by V8f's BM25 + Haiku reranker pipeline; this batch
 * wrapper sits at the supervisor↔retriever boundary so the supervisor can
 * tag the rerank cost on its handoff span without leaking per-chunk shape
 * into the supervisor's domain.
 *
 * Renamed from `W2\Retriever\RetrievalResult` to `W2\Supervisor\EvidenceRetrievalBatch`
 * during V8 integration to disambiguate from V8f's per-chunk
 * `W2\Retrieval\RetrievalResult`.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

final readonly class EvidenceRetrievalBatch
{
    /**
     * @param list<array<string, mixed>> $chunks       Reranked top-K guideline chunks.
     *                                                  Each chunk SHOULD contain at
     *                                                  least `id`, `chunk_text`,
     *                                                  `source`, `score`,
     *                                                  `rationale`. The supervisor
     *                                                  treats the list as opaque.
     * @param string                     $modelId      The Haiku model id used for
     *                                                  the rerank pass, or 'bm25'
     *                                                  when only the lexical pass
     *                                                  ran.
     * @param float                      $latencyMs    End-to-end retrieval latency.
     * @param int                        $inputTokens  Rerank-pass input tokens (0
     *                                                  for BM25-only).
     * @param int                        $outputTokens Rerank-pass output tokens.
     * @param float                      $costUsd      USD cost for THIS retrieval.
     */
    public function __construct(
        public array $chunks,
        public string $modelId,
        public float $latencyMs,
        public int $inputTokens,
        public int $outputTokens,
        public float $costUsd,
    ) {
        if ($latencyMs < 0.0) {
            throw new \DomainException('EvidenceRetrievalBatch: latencyMs must be non-negative');
        }
        if ($inputTokens < 0 || $outputTokens < 0) {
            throw new \DomainException('EvidenceRetrievalBatch: token counts must be non-negative');
        }
        if ($costUsd < 0.0) {
            throw new \DomainException('EvidenceRetrievalBatch: costUsd must be non-negative');
        }
    }

    public function chunkCount(): int
    {
        return count($this->chunks);
    }
}
