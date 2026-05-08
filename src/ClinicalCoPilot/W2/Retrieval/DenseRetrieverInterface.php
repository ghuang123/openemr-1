<?php

/**
 * DenseRetrieverInterface - Pinecone-backed dense retrieval contract.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

interface DenseRetrieverInterface
{
    /**
     * @return list<RetrievalResult>
     */
    public function retrieveGuidelines(string $query, int $topN = 50): array;

    /**
     * @return list<RetrievalResult>
     */
    public function retrievePatientFacts(string $query, int $pid, int $topN = 10): array;
}
