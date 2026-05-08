<?php

/**
 * EvidenceRetrieverPort — supervisor's port to the guideline-retrieval worker.
 *
 * The supervisor (V8e) talks to the retrieval pipeline (V8f) through this
 * narrow port: free-text query + extracted-facts patient context → batched
 * reranked guideline chunks with rerank-cost metadata. V8f's
 * `EvidenceRetrieverWorker` is the production implementation; isolated
 * tests inject a fake (`FakeEvidenceRetriever`).
 *
 * Renamed from `W2\Retriever\RetrieverInterface` to
 * `W2\Supervisor\EvidenceRetrieverPort` during V8 integration to disambiguate
 * from V8f's lower-level `W2\Retrieval\RetrieverInterface` (which returns
 * per-chunk results, not a batched supervisor-friendly result).
 *
 * **Why a separate port at this layer.** The architecture (W2_ARCHITECTURE.md
 * §5) lists the supervisor↔retrieval boundary as an explicit swap point so
 * dense retrieval can replace BM25 later without rewriting the supervisor.
 * Keeping the port in the Supervisor namespace makes the boundary obvious.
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

interface EvidenceRetrieverPort
{
    /**
     * Retrieves the top-K most relevant guideline chunks for a clinical
     * query and patient context.
     *
     * Implementations MUST be deterministic for the same inputs (modulo
     * upstream model non-determinism on the rerank pass) so the eval
     * regression test is reproducible. Implementations MUST NOT mutate any
     * caller-owned state.
     *
     * @param string                $query           Free-text clinical query.
     * @param list<ExtractedFacts>  $extractedFacts  Patient's freshly extracted
     *                                               facts (lab PDFs + intake
     *                                               forms). Used by the rerank
     *                                               pass as `patientContext`
     *                                               (de-identified — codes and
     *                                               age band only, no name/MRN).
     * @param int                   $topK            Maximum number of chunks
     *                                               to return.
     * @param ?int                  $pid             Patient id for per-patient
     *                                               dense namespace retrieval.
     */
    public function retrieve(
        string $query,
        array $extractedFacts,
        int $topK = 3,
        ?int $pid = null,
    ): EvidenceRetrievalBatch;
}
