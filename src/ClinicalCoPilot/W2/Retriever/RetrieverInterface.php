<?php

/**
 * RetrieverInterface — port for the BM25 + Haiku-rerank guideline retriever.
 *
 * V8e (supervisor) depends on this contract; V8f owns the production
 * implementation. While V8f is in flight the supervisor is wired with a
 * fake (`FakeEvidenceRetriever` in the isolated test suite) that satisfies
 * the same shape. When V8f ships, swapping in the real BM25/Haiku
 * retriever is a one-line change at the DI boundary.
 *
 * **Why a separate stub here.** The architecture (W2_ARCHITECTURE.md §5)
 * lists `RetrieverInterface` as an explicit swap point so dense retrieval
 * can replace BM25 later without rewriting the supervisor. Keeping the
 * interface in `W2/Retriever/` rather than the supervisor namespace makes
 * the boundary obvious and pre-positions the file for V8f to populate the
 * sibling concrete implementations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retriever;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

interface RetrieverInterface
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
     *                                               to return. Implementations
     *                                               MAY return fewer if the
     *                                               corpus has no matches above
     *                                               the rerank threshold.
     */
    public function retrieve(
        string $query,
        array $extractedFacts,
        int $topK = 3,
    ): RetrievalResult;
}
