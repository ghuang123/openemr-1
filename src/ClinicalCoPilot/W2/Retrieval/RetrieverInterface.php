<?php

/**
 * RetrieverInterface — strategy contract for guideline-chunk retrieval.
 *
 * Implementations:
 *   - {@see BM25Retriever}    sparse, lexical, deterministic, sub-30ms
 *   - {@see HaikuReranker}    cross-encoder rerank over a candidate set
 *   - {@see EvidenceRetrieverWorker} composes the two
 *
 * All implementations return a list of {@see RetrievalResult} ordered by
 * descending score. Empty corpora and empty queries return an empty list
 * without throwing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

interface RetrieverInterface
{
    /**
     * Retrieves the top-K most relevant guideline chunks for the query.
     *
     * @param string $query Free-text clinical question (already
     *                      abbreviation-expanded by ClinicalQueryNormalizer
     *                      if applicable; the retriever does not re-normalize).
     * @param int    $topK  Maximum results to return. Implementations clamp
     *                      to the available corpus size; passing a value ≤0
     *                      yields an empty list.
     * @return list<RetrievalResult>
     */
    public function retrieve(string $query, int $topK): array;
}
