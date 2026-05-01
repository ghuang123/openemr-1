<?php

/**
 * TokenCounterTest — locks the v1 char-based token heuristic.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TokenCounterTest extends TestCase
{
    public function testEmptyStringIsZeroTokens(): void
    {
        $counter = new TokenCounter();
        $this->assertSame(0, $counter->count(''));
    }

    #[DataProvider('knownLengthProvider')]
    public function testCharsToTokensCeilingDivision(string $input, int $expectedTokens): void
    {
        $counter = new TokenCounter();
        $this->assertSame($expectedTokens, $counter->count($input));
    }

    /**
     * @return array<string, array{string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function knownLengthProvider(): array
    {
        return [
            'one char'     => ['a', 1],
            'three chars'  => ['abc', 1],
            'four chars'   => ['abcd', 2],
            'seven chars'  => ['abcdefg', 2],
            'eight chars'  => ['abcdefgh', 3],
            'multi-byte'   => ['héllo', 2], // mb_strlen=5, ceil(5/3.6)=2
            'long english' => [str_repeat('a', 360), 100], // 360/3.6 = 100
        ];
    }

    public function testSafeBudgetApplies10PercentMargin(): void
    {
        $counter = new TokenCounter();
        $this->assertSame(0, $counter->safeBudget(0));
        $this->assertSame(0, $counter->safeBudget(-100));
        $this->assertSame(900, $counter->safeBudget(1000));
        $this->assertSame(7200, $counter->safeBudget(8000));
    }

    public function testCountRowsHandlesEmptyAndPopulatedLists(): void
    {
        $counter = new TokenCounter();
        $this->assertSame(0, $counter->countRows([]));

        $rows = [
            ['title' => 'Penicillin', 'severity' => 'severe'],
            ['title' => 'Sulfa', 'severity' => 'moderate'],
        ];
        $cost = $counter->countRows($rows);
        $this->assertGreaterThan(0, $cost);
    }

    public function testVersionConstantIsStableWireString(): void
    {
        $this->assertSame('v1-chars-3.6-margin-10', TokenCounter::VERSION);
    }
}
