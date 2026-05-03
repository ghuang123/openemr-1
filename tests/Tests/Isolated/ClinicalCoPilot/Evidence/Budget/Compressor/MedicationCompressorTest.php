<?php

/**
 * MedicationCompressorTest — locks high-risk preservation invariants.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\MedicationCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class MedicationCompressorTest extends TestCase
{
    public function testEmptySliceReturnsEmpty(): void
    {
        $c = new MedicationCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testHighRiskAlwaysSortedFirst(): void
    {
        $c = new MedicationCompressor();
        $rows = [
            ['title' => 'Acetaminophen 500mg', 'active' => 1, 'begdate' => '2025-01-01'],
            ['title' => 'Warfarin 5mg',         'active' => 1, 'begdate' => '2020-01-01'],
            ['title' => 'Lisinopril 10mg',      'active' => 1, 'begdate' => '2024-01-01'],
            ['title' => 'Insulin glargine',     'active' => 1, 'begdate' => '2022-01-01'],
        ];
        $out = $c->compress($rows, 1000, new TokenCounter());
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        // Warfarin + Insulin should appear before non-high-risk meds.
        $warfarinIdx = array_search('Warfarin 5mg', $titles, true);
        $insulinIdx  = array_search('Insulin glargine', $titles, true);
        $acetIdx     = array_search('Acetaminophen 500mg', $titles, true);
        $this->assertIsInt($warfarinIdx);
        $this->assertIsInt($insulinIdx);
        $this->assertIsInt($acetIdx);
        $this->assertLessThan($acetIdx, $warfarinIdx);
        $this->assertLessThan($acetIdx, $insulinIdx);
    }

    public function testInactiveDroppedBeforeActiveUnderBudget(): void
    {
        $c = new MedicationCompressor();
        $rows = [
            ['title' => 'Acetaminophen', 'active' => 0, 'begdate' => '2020-01-01'],
            ['title' => 'Lisinopril',    'active' => 1, 'begdate' => '2024-01-01'],
        ];
        // Budget large enough for ONE row but not both.
        $oneRowCost = (new TokenCounter())->countRows([$rows[1]]);
        $out = $c->compress($rows, $oneRowCost, new TokenCounter());
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertContains('Lisinopril', $titles);
        $this->assertNotContains('Acetaminophen', $titles);
    }

    public function testHighRiskNeverDroppedEvenAtTightBudget(): void
    {
        $c = new MedicationCompressor();
        $rows = [
            ['title' => 'Warfarin 5mg',     'active' => 1, 'begdate' => '2020-01-01'],
            ['title' => 'Lisinopril 10mg',  'active' => 1, 'begdate' => '2024-01-01'],
            ['title' => 'Acetaminophen',    'active' => 1, 'begdate' => '2023-01-01'],
            ['title' => 'Atorvastatin 40',  'active' => 1, 'begdate' => '2022-01-01'],
        ];
        $out = $c->compress($rows, 5, new TokenCounter());
        $titles = array_map(
            static fn (array $r): string => is_string($r['title'] ?? null) ? $r['title'] : '',
            $out,
        );
        $this->assertContains('Warfarin 5mg', $titles);
    }
}
