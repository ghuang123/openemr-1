<?php

/**
 * ProblemCompressorTest — locks active-problem retention invariant.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\ProblemCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class ProblemCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new ProblemCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testActiveBeforeResolvedAndDescByDate(): void
    {
        $c = new ProblemCompressor();
        $rows = [
            ['title' => 'Old GERD', 'activity' => 0, 'begdate' => '2010-01-01'],
            ['title' => 'T2DM',     'activity' => 1, 'begdate' => '2020-01-01'],
            ['title' => 'HTN',      'activity' => 1, 'begdate' => '2018-01-01'],
        ];
        $out = $c->compress($rows, 1000, new TokenCounter());
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertSame(['T2DM', 'HTN', 'Old GERD'], $titles);
    }

    public function testActiveProblemsRetainedEvenUnderTightBudget(): void
    {
        $c = new ProblemCompressor();
        $rows = [
            ['title' => 'T2DM',  'activity' => 1, 'begdate' => '2020-01-01'],
            ['title' => 'HTN',   'activity' => 1, 'begdate' => '2018-01-01'],
            ['title' => 'CKD',   'activity' => 1, 'begdate' => '2022-01-01'],
            ['title' => 'GERD',  'activity' => 0, 'begdate' => '2010-01-01'],
            ['title' => 'Cough', 'activity' => 0, 'begdate' => '2015-01-01'],
        ];
        $out = $c->compress($rows, 10, new TokenCounter());
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertContains('T2DM', $titles);
        $this->assertContains('HTN', $titles);
        $this->assertContains('CKD', $titles);
    }
}
