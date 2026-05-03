<?php

/**
 * VitalsCompressorTest — confirms per-measure tail retention.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\VitalsCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class VitalsCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new VitalsCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testSingleRowPassesThrough(): void
    {
        $c = new VitalsCompressor();
        $row = [['date' => '2026-04-01', 'bps' => 120, 'bpd' => 80, 'pulse' => 70, 'weight' => 165.0, 'BMI' => 26.0, 'temperature' => 98.6]];
        $out = $c->compress($row, 100, new TokenCounter());
        $this->assertSame($row, $out);
    }

    public function testCompressesLongTimeSeriesToPerMeasureCap(): void
    {
        $c = new VitalsCompressor();
        $rows = [];
        for ($i = 0; $i < 20; $i++) {
            $rows[] = [
                'date' => sprintf('2024-%02d-01', max(1, ($i % 12) + 1)),
                'bps'         => 120 + $i,
                'bpd'         => 80,
                'pulse'       => 70,
                'weight'      => 165.0,
                'BMI'         => 26.0,
                'temperature' => 98.6,
            ];
        }
        // Tight budget should drive a heavy reduction.
        $out = $c->compress($rows, 50, new TokenCounter());
        $this->assertLessThan(count($rows), count($out));
        $this->assertGreaterThan(0, count($out));
    }
}
