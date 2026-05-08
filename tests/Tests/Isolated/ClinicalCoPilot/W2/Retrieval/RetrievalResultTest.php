<?php

/**
 * RetrievalResultTest - per-source score fields and withers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult;
use PHPUnit\Framework\TestCase;

final class RetrievalResultTest extends TestCase
{
    public function testToArrayIncludesNullablePerSourceScores(): void
    {
        $array = self::makeResult()->toArray();

        self::assertNull($array['bm25_score']);
        self::assertNull($array['dense_score']);
        self::assertNull($array['fusion_rank']);
        self::assertNull($array['fusion_score']);
    }

    public function testWithBm25ScoreReturnsCopyAndKeepsOriginal(): void
    {
        $original = self::makeResult();
        $copy = $original->withBm25Score(3.14);

        self::assertNull($original->bm25Score);
        self::assertSame(3.14, $copy->bm25Score);
        self::assertSame($original->score, $copy->score);
    }

    public function testWithDenseScoreReturnsCopy(): void
    {
        $copy = self::makeResult()->withDenseScore(0.82);

        self::assertSame(0.82, $copy->denseScore);
    }

    public function testWithFusionScoreReturnsCopyWithRankAndScore(): void
    {
        $copy = self::makeResult()->withFusionScore(2, 0.031);

        self::assertSame(2, $copy->fusionRank);
        self::assertSame(0.031, $copy->fusionScore);
    }

    public function testWithScoreAndRationalePreservesPerSourceScores(): void
    {
        $reranked = self::makeResult()
            ->withBm25Score(2.0)
            ->withDenseScore(0.75)
            ->withFusionScore(1, 0.04)
            ->withScoreAndRationale(9.5, 'Directly answers');

        self::assertSame(9.5, $reranked->score);
        self::assertSame('Directly answers', $reranked->rationale);
        self::assertSame(2.0, $reranked->bm25Score);
        self::assertSame(0.75, $reranked->denseScore);
        self::assertSame(1, $reranked->fusionRank);
        self::assertSame(0.04, $reranked->fusionScore);
    }

    private static function makeResult(): RetrievalResult
    {
        return new RetrievalResult(
            chunkId:       42,
            chunkText:     'guideline chunk',
            sourceDoc:     'ADA',
            pageOrSection: 'p42',
            score:         1.23,
        );
    }
}
