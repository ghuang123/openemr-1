<?php

/**
 * NullCompressorTest — confirms identity behavior.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\NullCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\TestCase;

final class NullCompressorTest extends TestCase
{
    public function testReturnsInputUnchanged(): void
    {
        $c = new NullCompressor();
        $rows = [
            ['category' => 'rule', 'item' => 'A1c', 'due_status' => 'past_due'],
            ['category' => 'rule', 'item' => 'BP',  'due_status' => 'due'],
        ];
        $this->assertSame($rows, $c->compress($rows, 5, new TokenCounter()));
        $this->assertSame($rows, $c->compress($rows, 5000, new TokenCounter()));
    }
}
