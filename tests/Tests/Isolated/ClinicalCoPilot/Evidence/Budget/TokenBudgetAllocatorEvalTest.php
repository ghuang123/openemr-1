<?php

/**
 * TokenBudgetAllocatorEvalTest — golden-cohort eval at 8000/4000/2000/1000 tokens.
 *
 * For each tier the allocator runs against the multi-comorbid geriatric
 * fixture and the test asserts the hard invariants from the spec §8 risk #1:
 *  - severe allergies retained
 *  - high-risk medications retained
 *  - active problems retained
 *  - returned bundle's serialized cost <= total budget (or overflow=true with critical preserved)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget;

use DateTimeImmutable;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\Tests\Fixtures\ClinicalCoPilot\MultiComorbidGeriatricFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TokenBudgetAllocatorEvalTest extends TestCase
{
    #[DataProvider('budgetTiers')]
    public function testGoldenCohortInvariantsAcrossBudgetTiers(int $budget, string $tierLabel): void
    {
        $allocator = new TokenBudgetAllocator(
            tokenCounter: new TokenCounter(),
            config: new TokenBudgetConfig($budget),
            clock: new FixedClock(new DateTimeImmutable('2026-05-01T12:00:00+00:00')),
            logger: new BufferLogger(),
        );

        $result = $allocator->allocate(MultiComorbidGeriatricFixture::build(), $budget);

        // Invariant 1: severe allergies retained. The compressor may emit a
        // summary row for mild allergies that has no 'title' key — skip it.
        $allergyTitles = self::collectStringField($result->bundle->allergies, 'title');
        $this->assertContains('Penicillin', $allergyTitles, "[{$tierLabel}] Penicillin (severe) must be retained");
        $this->assertContains('Sulfa drugs', $allergyTitles, "[{$tierLabel}] Sulfa (severe) must be retained");

        // Invariant 2: high-risk medications retained.
        $medTitles = self::collectStringField($result->bundle->medications, 'title');
        $this->assertContains('Warfarin sodium 5mg tablet', $medTitles, "[{$tierLabel}] warfarin must be retained");
        $this->assertContains('Insulin glargine 100 units/mL', $medTitles, "[{$tierLabel}] insulin must be retained");
        $this->assertContains('Oxycodone 5mg PRN', $medTitles, "[{$tierLabel}] oxycodone must be retained");

        // Invariant 3: active problem count preserved.
        $activeProblems = array_filter(
            $result->bundle->problems,
            static fn (array $r): bool => ($r['activity'] ?? 1) === 1,
        );
        $this->assertGreaterThanOrEqual(12, count($activeProblems), "[{$tierLabel}] all 12 active problems must be retained");

        // Invariant 4: consumed must respect the budget cap (after any drops).
        $this->assertLessThanOrEqual($budget, $result->report->consumed, "[{$tierLabel}] consumed exceeds budget");

        // Heuristic version stamped into the report.
        $this->assertSame(TokenCounter::VERSION, $result->report->heuristicVersion);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function collectStringField(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) {
            $value = $row[$key] ?? null;
            if (is_string($value)) {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * @return array<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function budgetTiers(): array
    {
        return [
            'budget 8000' => [8000, '8000'],
            'budget 4000' => [4000, '4000'],
            'budget 2000' => [2000, '2000'],
            'budget 1000' => [1000, '1000'],
        ];
    }
}
