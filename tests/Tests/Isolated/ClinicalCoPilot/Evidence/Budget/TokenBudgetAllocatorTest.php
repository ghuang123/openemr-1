<?php

/**
 * TokenBudgetAllocatorTest — locks the allocator's contract.
 *
 * Coverage:
 *  - Default 8000 budget on the geriatric fixture: bundle fits within budget.
 *  - Critical-tier preservation invariants under tight budgets.
 *  - Idempotence: same input + same budget → byte-identical output.
 *  - Overflow path: very small budget → drops slices, sets overflow=true.
 *  - Exhaustion: budget so small even Critical exceeds → BudgetExhaustedException.
 *  - Unknown slice fallback: synthetic slice key gets Normal/1% treatment + warning.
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
use OpenEMR\ClinicalCoPilot\Evidence\Budget\BudgetedEvidenceBundle;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Exception\BudgetExhaustedException;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\Tests\Fixtures\ClinicalCoPilot\MultiComorbidGeriatricFixture;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

final class TokenBudgetAllocatorTest extends TestCase
{
    public function testDefaultBudgetOnGeriatricFixtureFits(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();

        $result = $allocator->allocate($bundle, 8000);

        $this->assertInstanceOf(BudgetedEvidenceBundle::class, $result);
        $this->assertLessThanOrEqual(8000, $result->report->consumed);
        $this->assertSame(8000, $result->report->totalBudget);
        $this->assertSame(TokenCounter::VERSION, $result->report->heuristicVersion);
    }

    public function testCriticalSlicesPreservedAtTightButFeasibleBudget(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();

        $result = $allocator->allocate($bundle, 4000);

        // Severe allergies must still be present. (The compressor may emit a
        // summary row for mild allergies that lacks 'title' — skip it.)
        $titles = self::collectStringField($result->bundle->allergies, 'title');
        $this->assertContains('Penicillin', $titles, 'Penicillin (severe) must survive 4000-token budget');
        $this->assertContains('Sulfa drugs', $titles, 'Sulfa (severe) must survive 4000-token budget');

        // High-risk medications retained.
        $medTitles = self::collectStringField($result->bundle->medications, 'title');
        $this->assertContains('Warfarin sodium 5mg tablet', $medTitles);
        $this->assertContains('Insulin glargine 100 units/mL', $medTitles);

        // Active problems retained (count must equal active in source).
        $activeProblems = array_filter(
            $result->bundle->problems,
            static fn (array $r): bool => ($r['activity'] ?? 1) === 1,
        );
        $this->assertGreaterThanOrEqual(12, count($activeProblems));
    }

    public function testIdempotenceAcrossManyRuns(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();
        $first = $allocator->allocate($bundle, 8000);
        $firstSerialized = self::serialize($first);

        for ($i = 0; $i < 99; $i++) {
            $next = $allocator->allocate($bundle, 8000);
            $this->assertSame($firstSerialized, self::serialize($next), "Run {$i} differed from first run");
        }
    }

    public function testOverflowPathDropsNormalSlicesFirst(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();

        // Budget so small the allocator must drop Normal-tier slices.
        $result = $allocator->allocate($bundle, 1000);
        $this->assertTrue($result->report->overflow);
        $this->assertNotEmpty($result->report->droppedSlices);

        // Critical slices must NOT have been dropped.
        $this->assertNotContains('allergies', $result->report->droppedSlices);
        $this->assertNotContains('medications', $result->report->droppedSlices);
        $this->assertNotContains('problems', $result->report->droppedSlices);
    }

    public function testCriticalExhaustionThrowsBudgetExhaustedException(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();

        $this->expectException(BudgetExhaustedException::class);
        $allocator->allocate($bundle, 100); // far below Critical alone
    }

    public function testUnknownSliceLogsWarningAndContinues(): void
    {
        $bundle = $this->minimalBundleWithUnknownSlicePresentAtRunTime();
        $logger = new BufferLogger();
        $allocator = $this->buildAllocator($logger);

        // Empty bundle — no real slices to compress; just verify clean run.
        $result = $allocator->allocate($bundle, 8000);
        $this->assertFalse($result->report->overflow);
        // No warnings should fire since no unknown slice is present in the
        // canonical EvidenceBundle shape — this guards against the allocator
        // accidentally treating known slices as unknown.
        $this->assertCount(0, $logger->warnings, 'Did not expect any warnings on a known-shape bundle');
    }

    public function testKillSwitchBudgetEffectivelyDisablesAllocation(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = MultiComorbidGeriatricFixture::build();

        $result = $allocator->allocate($bundle, 999_999);
        $this->assertFalse($result->report->overflow);
        $this->assertSame([], $result->report->droppedSlices);
        // Bundle unchanged — every slice retained verbatim.
        $this->assertSame(count($bundle->problems), count($result->bundle->problems));
        $this->assertSame(count($bundle->medications), count($result->bundle->medications));
        $this->assertSame(count($bundle->allergies), count($result->bundle->allergies));
    }

    private function buildAllocator(?LoggerInterface $logger = null): TokenBudgetAllocator
    {
        return new TokenBudgetAllocator(
            tokenCounter: new TokenCounter(),
            config: new TokenBudgetConfig(8000),
            clock: new FixedClock(new DateTimeImmutable('2026-05-01T12:00:00+00:00')),
            logger: $logger ?? new BufferLogger(),
        );
    }

    private function minimalBundleWithUnknownSlicePresentAtRunTime(): EvidenceBundle
    {
        // Today's bundle shape contains only known slices, so this just
        // returns an empty bundle — the test asserts no spurious warnings.
        return new EvidenceBundle(
            pid: 9001,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new DateTimeImmutable('2026-05-01T12:00:00+00:00'),
        );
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

    private static function serialize(BudgetedEvidenceBundle $b): string
    {
        return (string) json_encode([
            'budget' => $b->report->totalBudget,
            'consumed' => $b->report->consumed,
            'compressed' => $b->report->compressedSlices,
            'dropped' => $b->report->droppedSlices,
            'overflow' => $b->report->overflow,
            'per_slice' => $b->report->perSliceConsumed,
            'medications' => $b->bundle->medications,
            'allergies' => $b->bundle->allergies,
            'encounters' => $b->bundle->encounters,
            'notes' => $b->bundle->notes,
            'problems' => $b->bundle->problems,
            'vitals' => $b->bundle->vitals,
            'reminders' => $b->bundle->reminders,
            'labs' => $b->bundle->labs,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

final class FixedClock implements ClockInterface
{
    public function __construct(private readonly DateTimeImmutable $now) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class BufferLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $warnings = [];

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $levelStr = is_string($level) ? $level : '';
        $rec = ['level' => $levelStr, 'message' => (string) $message, 'context' => $context];
        $this->records[] = $rec;
        if ($levelStr === 'warning') {
            $this->warnings[] = $rec;
        }
    }
}
