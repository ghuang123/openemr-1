<?php

/**
 * RRFFuser - Reciprocal Rank Fusion for sparse and dense retrieval lists.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

final class RRFFuser
{
    /**
     * @param array<string, float> $weights
     */
    public function __construct(
        private readonly int $k = 60,
        private readonly array $weights = [
            'bm25'             => 1.0,
            'dense_guidelines' => 1.0,
            'dense_patient'    => 1.0,
        ],
    ) {
    }

    /**
     * @param array<string, list<RetrievalResult>> $rankedLists
     * @return list<RetrievalResult>
     */
    public function fuse(array $rankedLists, int $topN): array
    {
        if ($topN <= 0 || $rankedLists === []) {
            return [];
        }

        /** @var array<int, float> $scores */
        $scores = [];
        /** @var array<int, RetrievalResult> $baseResults */
        $baseResults = [];

        foreach ($rankedLists as $sourceName => $results) {
            $weight = $this->weightFor($sourceName);
            foreach ($results as $zeroBasedRank => $result) {
                $rank = $zeroBasedRank + 1;
                $chunkId = $result->chunkId;
                $scores[$chunkId] = ($scores[$chunkId] ?? 0.0) + ($weight / ($this->k + $rank));
                $baseResults[$chunkId] ??= $result;
            }
        }

        if ($scores === []) {
            return [];
        }

        uksort(
            $scores,
            static function (int $a, int $b) use ($scores): int {
                $scoreCmp = $scores[$b] <=> $scores[$a];
                return $scoreCmp !== 0 ? $scoreCmp : $a <=> $b;
            },
        );

        $fused = [];
        $rank = 1;
        foreach (array_slice(array_keys($scores), 0, $topN) as $chunkId) {
            $base = $baseResults[$chunkId];
            $fused[] = $base
                ->withScoreAndRationale($scores[$chunkId], $base->rationale)
                ->withFusionScore($rank, $scores[$chunkId]);
            $rank++;
        }

        return $fused;
    }

    private function weightFor(string $sourceName): float
    {
        return $this->weights[$sourceName] ?? 1.0;
    }
}
