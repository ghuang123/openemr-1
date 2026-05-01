<?php

/**
 * LabsCompressorTest — locks abnormal-result preservation invariant.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\LabsCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class LabsCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new LabsCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testAbnormalsAlwaysRetainedEvenAtTightBudget(): void
    {
        $c = new LabsCompressor();
        $rows = [
            ['name' => 'A1c',     'value' => '9.5', 'units' => '%',     'range' => '4-6',     'abnormal' => 'H',  'date' => '2026-01-01'],
            ['name' => 'A1c',     'value' => '5.5', 'units' => '%',     'range' => '4-6',     'abnormal' => '',   'date' => '2025-01-01'],
            ['name' => 'A1c',     'value' => '5.5', 'units' => '%',     'range' => '4-6',     'abnormal' => '',   'date' => '2024-01-01'],
            ['name' => 'A1c',     'value' => '5.5', 'units' => '%',     'range' => '4-6',     'abnormal' => '',   'date' => '2023-01-01'],
            ['name' => 'A1c',     'value' => '5.5', 'units' => '%',     'range' => '4-6',     'abnormal' => '',   'date' => '2022-01-01'],
            ['name' => 'A1c',     'value' => '5.5', 'units' => '%',     'range' => '4-6',     'abnormal' => '',   'date' => '2021-01-01'],
        ];
        $out = $c->compress($rows, 30, new TokenCounter());
        $hasAbnormal = false;
        foreach ($out as $row) {
            if (($row['abnormal'] ?? '') === 'H') {
                $hasAbnormal = true;
                break;
            }
        }
        $this->assertTrue($hasAbnormal);
        $this->assertLessThan(count($rows), count($out));
    }

    public function testNormalsCapPerPanel(): void
    {
        $c = new LabsCompressor();
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = [
                'name' => 'A1c', 'value' => '5.5', 'units' => '%', 'range' => '4-6',
                'abnormal' => '', 'date' => sprintf('2024-%02d-01', max(1, ($i % 12) + 1)),
            ];
        }
        $out = $c->compress($rows, 25, new TokenCounter());
        $this->assertLessThanOrEqual(3, count($out));
    }
}
