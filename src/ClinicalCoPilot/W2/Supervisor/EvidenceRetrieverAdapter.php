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

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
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
    private readonly ObservabilityServiceInterface $observability;

    public function __construct(
        private readonly EvidenceRetrieverWorker $worker,
        ?ObservabilityServiceInterface $observability = null,
    ) {
        $this->observability = $observability ?? new NullObservabilityService();
    }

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
        ?int $pid = null,
    ): EvidenceRetrievalBatch {
        $started  = microtime(true);
        $results  = $this->worker->retrieve($query, $topK, $pid);
        $latencyMs = (microtime(true) - $started) * 1000.0;

        // Convert RetrievalResult value objects to the opaque array shape
        // EvidenceRetrievalBatch expects at the supervisor boundary.
        $chunks = array_map(
            static fn (RetrievalResult $r): array => $r->toArray(),
            $results,
        );
        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.w2.retrieval.bm25_count'     => self::countNonNullScores($chunks, 'bm25_score'),
            'openemr.copilot.w2.retrieval.dense_guidelines_count' => self::countDenseGuidelineChunks($chunks),
            'openemr.copilot.w2.retrieval.dense_patient_count' => self::countDensePatientChunks($chunks),
            'openemr.copilot.w2.retrieval.fusion_strategy' => self::hasFusionChunks($chunks) ? 'rrf' : 'none',
            'openemr.copilot.w2.retrieval.fusion_union_size' => count($chunks),
            'openemr.copilot.w2.retrieval.rerank_top_k'  => count($chunks),
            'openemr.copilot.w2.retrieval.top_chunks'    => self::topChunkAttributes($chunks),
        ]);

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

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private static function countNonNullScores(array $chunks, string $key): int
    {
        $count = 0;
        foreach ($chunks as $chunk) {
            if (($chunk[$key] ?? null) !== null) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private static function countDenseGuidelineChunks(array $chunks): int
    {
        $count = 0;
        foreach ($chunks as $chunk) {
            if (($chunk['dense_score'] ?? null) === null) {
                continue;
            }
            $sourceDoc = $chunk['source_doc'] ?? null;
            if (!is_string($sourceDoc) || !str_starts_with($sourceDoc, 'patient_fact:')) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private static function countDensePatientChunks(array $chunks): int
    {
        $count = 0;
        foreach ($chunks as $chunk) {
            if (($chunk['dense_score'] ?? null) === null) {
                continue;
            }
            $sourceDoc = $chunk['source_doc'] ?? null;
            if (is_string($sourceDoc) && str_starts_with($sourceDoc, 'patient_fact:')) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private static function hasFusionChunks(array $chunks): bool
    {
        foreach ($chunks as $chunk) {
            if (($chunk['fusion_rank'] ?? null) !== null || ($chunk['fusion_score'] ?? null) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array<string, mixed>> $chunks
     * @return list<array{
     *     chunk_id: int,
     *     bm25_score: ?float,
     *     dense_score: ?float,
     *     fusion_rank: ?int,
     *     fusion_score: ?float,
     *     rerank_score: float,
     *     rationale_present: bool,
     *     final_rank: int
     * }>
     */
    private static function topChunkAttributes(array $chunks): array
    {
        $out = [];
        foreach ($chunks as $idx => $chunk) {
            $chunkId = $chunk['chunk_id'] ?? 0;
            $score = $chunk['score'] ?? 0.0;
            $rationale = $chunk['rationale'] ?? '';

            $out[] = [
                'chunk_id'          => is_int($chunkId) ? $chunkId : 0,
                'bm25_score'        => self::nullableFloat($chunk['bm25_score'] ?? null),
                'dense_score'       => self::nullableFloat($chunk['dense_score'] ?? null),
                'fusion_rank'       => self::nullableInt($chunk['fusion_rank'] ?? null),
                'fusion_score'      => self::nullableFloat($chunk['fusion_score'] ?? null),
                'rerank_score'      => is_numeric($score) ? (float) $score : 0.0,
                'rationale_present' => is_string($rationale) && trim($rationale) !== '',
                'final_rank'        => $idx + 1,
            ];
        }

        return $out;
    }

    private static function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
