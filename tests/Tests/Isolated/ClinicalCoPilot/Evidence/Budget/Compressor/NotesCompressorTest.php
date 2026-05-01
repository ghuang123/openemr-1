<?php

/**
 * NotesCompressorTest — locks oldest-first drop invariant + no body truncation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\NotesCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class NotesCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new NotesCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testNewestNoteRetainedWhenBudgetForcesDrop(): void
    {
        $c = new NotesCompressor();
        $newest = ['id' => 2, 'date' => '2024-01-01', 'body' => 'newest note body.'];
        $rows = [
            ['id' => 1, 'date' => '2020-01-01', 'body' => str_repeat('older note text. ', 20)],
            $newest,
        ];
        // Budget large enough for newest only.
        $newestCost = (new TokenCounter())->countRows([$newest]);
        $out = $c->compress($rows, $newestCost, new TokenCounter());
        $ids = array_map(
            static fn (array $r): int => is_int($r['id'] ?? null) ? $r['id'] : 0,
            $out,
        );
        $this->assertContains(2, $ids); // newest retained
        $this->assertNotContains(1, $ids); // oldest dropped
    }

    public function testRetainedNoteBodyIsByte_ForByte_Equal(): void
    {
        $c = new NotesCompressor();
        $body = 'A: Patient reports dizziness. P: Order BMP.';
        $rows = [
            ['id' => 1, 'date' => '2024-01-01', 'body' => $body],
        ];
        $out = $c->compress($rows, 100, new TokenCounter());
        $this->assertSame($body, $out[0]['body']);
    }
}
