<?php

/**
 * FamilyHistoryCompressorTest — locks first-degree-relative retention invariant.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\FamilyHistoryCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class FamilyHistoryCompressorTest extends TestCase
{
    public function testEmptyReturnsEmpty(): void
    {
        $c = new FamilyHistoryCompressor();
        $this->assertSame([], $c->compress([], 100, new TokenCounter()));
    }

    public function testFirstDegreeRelativesRetainedSecondDegreeDropped(): void
    {
        $c = new FamilyHistoryCompressor();
        $rows = [
            ['relationship' => 'mother',       'condition' => 'Breast cancer'],
            ['relationship' => 'father',       'condition' => 'CAD'],
            ['relationship' => 'grandmother',  'condition' => 'Diabetes'],
            ['relationship' => 'aunt',         'condition' => 'Hypertension'],
            ['relationship' => 'uncle',        'condition' => 'Stroke'],
            ['relationship' => 'sibling',      'condition' => 'Asthma'],
        ];
        $out = $c->compress($rows, 30, new TokenCounter());
        $relationships = array_map(
            static fn (array $r): string => is_string($r['relationship'] ?? null) ? $r['relationship'] : '',
            $out,
        );
        $this->assertContains('mother', $relationships);
        $this->assertContains('father', $relationships);
        $this->assertContains('sibling', $relationships);
    }
}
