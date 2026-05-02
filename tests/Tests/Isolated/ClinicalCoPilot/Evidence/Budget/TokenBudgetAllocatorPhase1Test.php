<?php

/**
 * TokenBudgetAllocatorPhase1Test — locks the allocator's handling of the
 * four Phase 1 evidence-type slices.
 *
 * Each new slice is registered in SliceRegistry. The allocator must:
 *  - extract the slice payload from the bundle,
 *  - apply the appropriate compressor (NullCompressor for social/procedures,
 *    ImmunizationCompressor for imms, FamilyHistoryCompressor for family hx),
 *  - rebuild the bundle with the compressed/passed-through payload intact,
 *  - account for the slice's tokens in BudgetReport.perSliceConsumed.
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
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class TokenBudgetAllocatorPhase1Test extends TestCase
{
    public function testPhase1SlicesPassThroughWhenWithinBudget(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = $this->bundleWithPhase1Slices();

        $result = $allocator->allocate($bundle, 8000);

        // Generous budget — every Phase 1 slice should pass through verbatim.
        self::assertCount(2, $result->bundle->immunizations);
        self::assertCount(2, $result->bundle->familyHistory);
        self::assertNotNull($result->bundle->socialHistory);
        self::assertCount(2, $result->bundle->procedures);

        // Each Phase 1 slice should be reflected in the consumption report.
        self::assertArrayHasKey('immunizations',  $result->report->perSliceConsumed);
        self::assertArrayHasKey('family_history', $result->report->perSliceConsumed);
        self::assertArrayHasKey('social_history', $result->report->perSliceConsumed);
        self::assertArrayHasKey('procedures',     $result->report->perSliceConsumed);
    }

    public function testEmptyPhase1SlicesContributeZeroConsumption(): void
    {
        $allocator = $this->buildAllocator();
        $bundle = new EvidenceBundle(
            pid: 1,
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

        $result = $allocator->allocate($bundle, 8000);

        self::assertSame(0, $result->report->perSliceConsumed['immunizations']  ?? -1);
        self::assertSame(0, $result->report->perSliceConsumed['family_history'] ?? -1);
        self::assertSame(0, $result->report->perSliceConsumed['social_history'] ?? -1);
        self::assertSame(0, $result->report->perSliceConsumed['procedures']     ?? -1);
        self::assertFalse($result->report->overflow);
    }

    public function testRebuildPreservesSocialHistoryRoundTrip(): void
    {
        // The allocator wraps social_history into a 1-element list internally
        // and must unwrap it back to the original associative shape.
        $allocator = $this->buildAllocator();
        $bundle = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new DateTimeImmutable('2026-05-01T12:00:00+00:00'),
            socialHistory: [
                'tobacco_status' => 'Never smoker',
                'alcohol_status' => null,
                'drugs_status'   => null,
                'occupation'     => 'Engineer',
                'exercise'       => null,
                'last_updated'   => '2026-04-01',
            ],
        );

        $result = $allocator->allocate($bundle, 8000);

        self::assertNotNull($result->bundle->socialHistory);
        self::assertSame('Never smoker', $result->bundle->socialHistory['tobacco_status']);
        self::assertSame('Engineer',     $result->bundle->socialHistory['occupation']);
    }

    private function buildAllocator(): TokenBudgetAllocator
    {
        return new TokenBudgetAllocator(
            tokenCounter: new TokenCounter(),
            config: new TokenBudgetConfig(8000),
            clock: new class implements ClockInterface {
                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('2026-05-01T12:00:00+00:00');
                }
            },
            logger: new NullLogger(),
        );
    }

    private function bundleWithPhase1Slices(): EvidenceBundle
    {
        return new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new DateTimeImmutable('2026-05-01T12:00:00+00:00'),
            immunizations: [
                ['id' => 1, 'cvx' => '141', 'name' => '', 'date' => '2024-10-01', 'note' => null],
                ['id' => 2, 'cvx' => '20',  'name' => '', 'date' => '2010-04-12', 'note' => null],
            ],
            familyHistory: [
                ['relation' => 'mother', 'condition' => 'HTN', 'age_of_onset' => null, 'deceased_age' => null],
                ['relation' => 'father', 'condition' => 'CAD', 'age_of_onset' => null, 'deceased_age' => null],
            ],
            socialHistory: [
                'tobacco_status' => 'Former smoker',
                'alcohol_status' => null,
                'drugs_status'   => null,
                'occupation'     => 'Retired',
                'exercise'       => null,
                'last_updated'   => '2026-04-01',
            ],
            procedures: [
                ['procedure_name' => 'Lipid Panel', 'ordered_date' => '2026-04-15', 'result_status' => 'complete', 'report_date' => '2026-04-16'],
                ['procedure_name' => 'CBC',         'ordered_date' => '2026-03-10', 'result_status' => 'complete', 'report_date' => '2026-03-11'],
            ],
        );
    }
}
