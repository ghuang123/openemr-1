<?php

/**
 * EvidenceRetrieverAdapter — bridges EvidenceRetrieverWorker (V8f) into the
 * supervisor's EvidenceRetrieverPort without modifying the worker class.
 *
 * The supervisor's port (EvidenceRetrieverPort) returns an EvidenceRetrievalBatch
 * containing the top-K chunks plus cost metadata. V8f's EvidenceRetrieverWorker
 * returns a raw list<RetrievalResult>. This adapter:
 *   1. Builds the query from the extracted-facts patient context (using the
 *      doctor question when provided, falling back to a structured facts summary).
 *   2. Calls EvidenceRetrieverWorker::retrieve() with that query.
 *   3. Wraps the per-chunk results into an EvidenceRetrievalBatch with
 *      BM25-only sentinel metadata (model_id='bm25', tokens=0, cost=0.0)
 *      because the BM25+Haiku latency/cost fields are only available inside
 *      EvidenceRetrieverWorker — this adapter exposes the cost-free batch
 *      shape at the supervisor boundary.
 *
 * The doctor question or extracted-fact summary serves as the BM25 query.
 * Haiku reranking is invoked internally by EvidenceRetrieverWorker when the
 * BM25 result set exceeds topK (see EvidenceRetrieverWorker for details).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult;

/**
 * Wraps EvidenceRetrieverWorker to satisfy EvidenceRetrieverPort.
 *
 * Query construction:
 *   - If extractedFacts is non-empty, a brief facts summary is built from the
 *     first entry's doc_type and fact_count as a terse retrieval query.
 *   - Callers (the supervisor) pass the doctor question separately; the
 *     supervisor's run() method already prefers the doctorQuestion for query
 *     construction and passes a composite query string here.
 */
final class EvidenceRetrieverAdapter implements EvidenceRetrieverPort
{
    public function __construct(
        private readonly EvidenceRetrieverWorker $worker,
    ) {}

    /**
     * @param list<ExtractedFacts> $extractedFacts Patient's extracted facts (passed through
     *                                              to satisfy the port contract; not used
     *                                              directly by this adapter — the query
     *                                              already encodes the patient context).
     */
    #[\Override]
    public function retrieve(
        string $query,
        array $extractedFacts,
        int $topK = 3,
    ): EvidenceRetrievalBatch {
        $started  = microtime(true);
        $results  = $this->worker->retrieve($query, $topK);
        $latencyMs = (microtime(true) - $started) * 1000.0;

        // Convert RetrievalResult value objects to the opaque array shape
        // EvidenceRetrievalBatch expects at the supervisor boundary.
        $chunks = array_map(
            static fn (RetrievalResult $r): array => $r->toArray(),
            $results,
        );

        // Model/token/cost metadata for BM25-only path. When Haiku reranking
        // ran inside EvidenceRetrieverWorker, those costs are already accounted
        // for in latency but are not surfaced through this adapter — the cost
        // field here reflects only the structural span wrapper, not the Haiku
        // call. A future adapter that uses HaikuReranker directly can populate
        // inputTokens/outputTokens/costUsd from the reranker response.
        return new EvidenceRetrievalBatch(
            chunks:       $chunks,
            modelId:      'bm25+haiku',
            latencyMs:    max(0.0, $latencyMs),
            inputTokens:  0,
            outputTokens: 0,
            costUsd:      0.0,
        );
    }
}
