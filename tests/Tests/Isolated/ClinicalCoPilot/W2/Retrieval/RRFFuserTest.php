<?php

/**
 * RRFFuserTest - reciprocal rank fusion behavior.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\RetrievalResult;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RRFFuser;
use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Spec requires exact Phase 3 test names.
final class RRFFuserTest extends TestCase
{
    public function test_fuses_three_lists_into_top_N(): void
    {
        $fuser = new RRFFuser();

        $results = $fuser->fuse([
            'bm25'             => [self::chunk(1), self::chunk(2)],
            'dense_guidelines' => [self::chunk(3), self::chunk(2)],
            'dense_patient'    => [self::chunk(4)],
        ], 3);

        self::assertCount(3, $results);
        self::assertSame([2, 1, 3], array_map(static fn (RetrievalResult $r): int => $r->chunkId, $results));
    }

    public function test_chunk_in_all_three_lists_ranks_highest(): void
    {
        $fuser = new RRFFuser();

        $results = $fuser->fuse([
            'bm25'             => [self::chunk(1), self::chunk(9)],
            'dense_guidelines' => [self::chunk(2), self::chunk(9)],
            'dense_patient'    => [self::chunk(3), self::chunk(9)],
        ], 3);

        self::assertSame(9, $results[0]->chunkId);
    }

    public function test_chunk_in_only_one_list_still_appears_with_lower_score(): void
    {
        $fuser = new RRFFuser();

        $results = $fuser->fuse([
            'bm25'             => [self::chunk(1)],
            'dense_guidelines' => [self::chunk(1), self::chunk(7)],
            'dense_patient'    => [],
        ], 5);

        self::assertSame([1, 7], array_map(static fn (RetrievalResult $r): int => $r->chunkId, $results));
        self::assertLessThan($results[0]->score, $results[1]->score);
    }

    public function test_empty_input_lists_handled_gracefully(): void
    {
        $fuser = new RRFFuser();

        self::assertSame([], $fuser->fuse([], 10));
        self::assertSame([], $fuser->fuse(['bm25' => []], 10));
        self::assertSame([], $fuser->fuse(['bm25' => [self::chunk(1)]], 0));
    }

    public function test_default_k_is_60(): void
    {
        $fuser = new RRFFuser();

        $results = $fuser->fuse(['bm25' => [self::chunk(1)]], 1);

        self::assertSame(1 / 61, $results[0]->score);
    }

    public function test_equal_weights_default(): void
    {
        $fuser = new RRFFuser();

        $bm25Only = $fuser->fuse(['bm25' => [self::chunk(1)]], 1)[0]->score;
        $denseOnly = $fuser->fuse(['dense_guidelines' => [self::chunk(1)]], 1)[0]->score;

        self::assertSame($bm25Only, $denseOnly);
    }

    private static function chunk(int $chunkId): RetrievalResult
    {
        return new RetrievalResult(
            chunkId:       $chunkId,
            chunkText:     'chunk text ' . $chunkId,
            sourceDoc:     'source',
            pageOrSection: 'p' . $chunkId,
            score:         1.0,
        );
    }
}
