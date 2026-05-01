<?php

/**
 * ImmunizationCompressorTest — locks per-CVX summarization behavior.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\ImmunizationCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class ImmunizationCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new ImmunizationCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testGroupsByCvxAndSummarizesOlderEntries(): void
    {
        $c = new ImmunizationCompressor();
        $rows = [
            ['cvx' => '140', 'name' => 'Influenza', 'administered_date' => '2026-10-15'],
            ['cvx' => '140', 'name' => 'Influenza', 'administered_date' => '2025-10-01'],
            ['cvx' => '140', 'name' => 'Influenza', 'administered_date' => '2024-10-01'],
            ['cvx' => '140', 'name' => 'Influenza', 'administered_date' => '2023-10-01'],
            ['cvx' => '20',  'name' => 'DTaP',      'administered_date' => '2010-04-01'],
        ];
        $out = $c->compress($rows, 25, new TokenCounter());
        $hasFluLatest = false;
        $hasFluSummary = false;
        foreach ($out as $row) {
            if (($row['cvx'] ?? '') === '140' && ($row['administered_date'] ?? '') === '2026-10-15') {
                $hasFluLatest = true;
            }
            if (($row['cvx'] ?? '') === '140' && isset($row['summary'])) {
                $hasFluSummary = true;
            }
        }
        $this->assertTrue($hasFluLatest, 'Most-recent influenza must be retained');
        $this->assertTrue($hasFluSummary, 'Older influenza rows must collapse into a summary row');
    }
}
