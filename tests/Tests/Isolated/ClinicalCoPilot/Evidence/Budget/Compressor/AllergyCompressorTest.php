<?php

/**
 * AllergyCompressorTest — locks severe/moderate preservation + mild summarization.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\AllergyCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class AllergyCompressorTest extends TestCase
{
    public function testEmptySliceReturnsEmpty(): void
    {
        $c = new AllergyCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testUnderBudgetSliceReturnedSortedBySeverityThenDate(): void
    {
        $c = new AllergyCompressor();
        $rows = [
            ['title' => 'Latex',      'severity' => 'mild',     'begdate' => '2020-01-01'],
            ['title' => 'Penicillin', 'severity' => 'severe',   'begdate' => '2010-05-01'],
            ['title' => 'Sulfa',      'severity' => 'moderate', 'begdate' => '2018-06-15'],
        ];
        $out = $c->compress($rows, 1000, new TokenCounter());
        $this->assertSame('Penicillin', $out[0]['title']);
        $this->assertSame('Sulfa', $out[1]['title']);
        $this->assertSame('Latex', $out[2]['title']);
    }

    public function testOverBudgetCompressesMildIntoSummary(): void
    {
        $c = new AllergyCompressor();
        $rows = [
            ['title' => 'Penicillin', 'severity' => 'severe',   'begdate' => '2010-01-01'],
            ['title' => 'Sulfa',      'severity' => 'moderate', 'begdate' => '2012-01-01'],
            ['title' => 'Latex',      'severity' => 'mild',     'begdate' => '2014-01-01'],
            ['title' => 'Pollen',     'severity' => 'mild',     'begdate' => '2015-01-01'],
            ['title' => 'Dust',       'severity' => 'mild',     'begdate' => '2016-01-01'],
            ['title' => 'Peanut',     'severity' => 'mild',     'begdate' => '2017-01-01'],
        ];
        // Force the summary path with a deliberately tight target.
        $out = $c->compress($rows, 30, new TokenCounter());

        // Severe + moderate retained verbatim.
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertContains('Penicillin', $titles);
        $this->assertContains('Sulfa', $titles);

        // Mild allergies collapsed into a summary row.
        $hasSummary = false;
        foreach ($out as $row) {
            if (isset($row['summary'])) {
                $hasSummary = true;
                $this->assertSame(4, $row['count']);
                $this->assertIsArray($row['agents']);
                $this->assertLessThanOrEqual(5, count($row['agents']));
            }
        }
        $this->assertTrue($hasSummary, 'Expected a summary row for mild allergies');
    }

    public function testSevereAndModerateNeverDroppedEvenWhenBudgetIsTiny(): void
    {
        $c = new AllergyCompressor();
        $rows = [
            ['title' => 'Penicillin', 'severity' => 'severe',   'begdate' => '2010-01-01'],
            ['title' => 'Sulfa',      'severity' => 'moderate', 'begdate' => '2012-01-01'],
            ['title' => 'Latex',      'severity' => 'mild',     'begdate' => '2014-01-01'],
        ];
        $out = $c->compress($rows, 1, new TokenCounter()); // absurdly tight
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertContains('Penicillin', $titles);
        $this->assertContains('Sulfa', $titles);
    }
}
