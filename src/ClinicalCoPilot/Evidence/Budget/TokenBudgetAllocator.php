<?php

/**
 * TokenBudgetAllocator — deterministic token-budget enforcement for chart evidence.
 *
 * Caps the chart-context block at the configured token budget (default 8000).
 * Without this allocator, multi-comorbid patients can blow past model context
 * windows and silently degrade briefing quality. **Phase 1 evidence types
 * (Track 6) cannot ship before this allocator is wired** — that is the
 * gating contract.
 *
 * Determinism guarantees: same input + same budget → byte-identical output.
 * The allocator never invokes the LLM; compression is structural row dropping
 * + summary-row replacement, never substring truncation.
 *
 * Failure modes:
 *  - Critical-tier exhaustion (allergies + medications + problems alone exceed
 *    the budget) → throw `BudgetExhaustedException`. Caller routes to
 *    `VerificationStatus::CannotAnswer`.
 *  - Overflow (compression insufficient; one or more Normal/High slices were
 *    dropped to fit) → returns a non-overflow bundle but `BudgetReport.overflow=true`.
 *  - Unknown slice (a key in the bundle that the registry does not list) →
 *    logs a warning, treats as `Normal` tier with a 1% share fallback.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\NullCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Exception\BudgetExhaustedException;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class TokenBudgetAllocator
{
    /** Fallback share applied to slices missing from the registry. */
    private const UNKNOWN_SLICE_SHARE = 0.01;

    /** @var array<string, SliceCompressor> */
    private array $compressorCache = [];

    /**
     * The clock is injected (per CLAUDE.md's PSR-20 rule) but not consumed
     * in v1 — the allocator is fully deterministic and time-independent.
     * It is kept on the dependency surface so future audit-timestamping
     * features (e.g. emitting allocator-run timestamps into telemetry)
     * have a clock available without changing the constructor signature.
     */
    public function __construct(
        private readonly TokenCounter $tokenCounter,
        private readonly TokenBudgetConfig $config,
        private readonly ClockInterface $clock, // @phpstan-ignore property.onlyWritten
        private readonly LoggerInterface $logger,
    ) {}

    public function config(): TokenBudgetConfig
    {
        return $this->config;
    }

    /**
     * Apply the budget to the bundle. Returns a (possibly compressed) clone
     * plus a metadata-only report. Idempotent over repeated runs.
     */
    public function allocate(EvidenceBundle $bundle, int $totalBudget): BudgetedEvidenceBundle
    {
        if ($totalBudget < 0) {
            $totalBudget = 0;
        }

        // Step 1: extract slice payloads as list-of-rows (vitals wraps to a 1-element list).
        $slicePayloads = $this->extractSlicePayloads($bundle);

        // Step 2: compute per-slice baseline allocations.
        $allocations = [];
        foreach ($slicePayloads as $sliceName => $rows) {
            $allocations[$sliceName] = $this->resolveAllocation($sliceName, $totalBudget);
        }

        // Step 3: measure current consumption + invoke compressor where needed.
        $compressedSlices = [];
        $perSliceConsumed = [];
        $compressedPayloads = [];
        foreach ($slicePayloads as $sliceName => $rows) {
            $allocation = $allocations[$sliceName];
            $compressor = $this->compressorFor($allocation);
            $target = $this->tokenCounter->safeBudget(
                (int) round((float) $totalBudget * $allocation->maxShare),
            );

            $cost = $this->tokenCounter->countRows($rows);
            if ($cost <= $this->tokenCounter->safeBudget(
                (int) round((float) $totalBudget * $allocation->defaultShare),
            )) {
                // Already under default-share budget — keep verbatim.
                $compressedPayloads[$sliceName] = $rows;
                $perSliceConsumed[$sliceName] = $cost;
                continue;
            }

            $shrunk = array_values($compressor->compress($rows, $target, $this->tokenCounter));
            $shrunkCost = $this->tokenCounter->countRows($shrunk);
            $compressedPayloads[$sliceName] = $shrunk;
            $perSliceConsumed[$sliceName] = $shrunkCost;
            if ($shrunkCost < $cost) {
                $compressedSlices[] = $sliceName;
            }
        }

        // Step 4: check Critical-tier exhaustion.
        $criticalConsumed = 0;
        foreach ($perSliceConsumed as $sliceName => $cost) {
            if ($allocations[$sliceName]->tier === SliceTier::Critical) {
                $criticalConsumed += $cost;
            }
        }
        if ($criticalConsumed > $totalBudget) {
            $this->logger->warning('ClinicalCoPilot: token budget exhausted by Critical slices', [
                'total_budget' => $totalBudget,
                'critical_consumed' => $criticalConsumed,
                'heuristic_version' => TokenCounter::VERSION,
            ]);
            throw new BudgetExhaustedException($totalBudget, $criticalConsumed);
        }

        // Step 5: total consumption — if over budget, drop Normal then High slices.
        $consumed = array_sum($perSliceConsumed);
        $droppedSlices = [];
        $overflow = false;
        if ($consumed > $totalBudget) {
            foreach ([SliceTier::Normal, SliceTier::High] as $tier) {
                foreach ($this->slicesInTier($allocations, $tier) as $sliceName) {
                    if ($consumed <= $totalBudget) {
                        break 2;
                    }
                    if (($perSliceConsumed[$sliceName] ?? 0) === 0) {
                        continue;
                    }
                    $consumed -= $perSliceConsumed[$sliceName];
                    $perSliceConsumed[$sliceName] = 0;
                    $compressedPayloads[$sliceName] = [];
                    $droppedSlices[] = $sliceName;
                    $overflow = true;
                }
            }
        }

        $report = new BudgetReport(
            totalBudget: $totalBudget,
            consumed: $consumed,
            perSliceConsumed: $perSliceConsumed,
            compressedSlices: $compressedSlices,
            droppedSlices: $droppedSlices,
            overflow: $overflow,
            heuristicVersion: TokenCounter::VERSION,
        );

        $rebuilt = $this->rebuildBundle($bundle, $compressedPayloads);

        return new BudgetedEvidenceBundle($rebuilt, $report);
    }

    /**
     * Resolves the allocation for a slice name, falling back to a synthetic
     * Normal/1% entry when the slice is unknown. Logs a warning on first
     * encounter so a future slice addition is not silently absorbed.
     */
    private function resolveAllocation(string $sliceName, int $totalBudget): SliceAllocation
    {
        $known = SliceRegistry::find($sliceName);
        if ($known !== null) {
            return $known;
        }
        $this->logger->warning('ClinicalCoPilot: token budget unknown slice', [
            'slice_name' => $sliceName,
            'total_budget' => $totalBudget,
            'heuristic_version' => TokenCounter::VERSION,
        ]);
        return new SliceAllocation(
            sliceName: $sliceName,
            tier: SliceTier::Normal,
            defaultShare: self::UNKNOWN_SLICE_SHARE,
            maxShare: self::UNKNOWN_SLICE_SHARE,
            compressorClass: NullCompressor::class,
        );
    }

    /**
     * @param array<string, SliceAllocation> $allocations
     * @return list<string>
     */
    private function slicesInTier(array $allocations, SliceTier $tier): array
    {
        $names = [];
        foreach ($allocations as $sliceName => $allocation) {
            if ($allocation->tier === $tier) {
                $names[] = $sliceName;
            }
        }
        return $names;
    }

    private function compressorFor(SliceAllocation $allocation): SliceCompressor
    {
        $fqn = $allocation->compressorClass;
        if (!isset($this->compressorCache[$fqn])) {
            $this->compressorCache[$fqn] = new $fqn();
        }
        return $this->compressorCache[$fqn];
    }

    /**
     * Extracts the bundle slices as a uniform `<string, list<row>>` map.
     * Vitals (a single record on EvidenceBundle today) is wrapped to a
     * 1-element list so every compressor sees the same row-list shape.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function extractSlicePayloads(EvidenceBundle $bundle): array
    {
        return [
            'medications'    => $bundle->medications,
            'allergies'      => $bundle->allergies,
            'encounters'     => $bundle->encounters,
            'notes'          => $bundle->notes,
            'problems'       => $bundle->problems,
            'vitals'         => $bundle->vitals === null ? [] : [$bundle->vitals],
            'reminders'      => $bundle->reminders,
            'labs'           => $bundle->labs,
            'immunizations'  => $bundle->immunizations,
            'family_history' => $bundle->familyHistory,
            'social_history' => $bundle->socialHistory === null ? [] : [$bundle->socialHistory],
            'procedures'     => $bundle->procedures,
        ];
    }

    /**
     * Constructs a new EvidenceBundle from compressed slice payloads. The
     * runtime shapes are preserved end-to-end (compressors are forbidden
     * from substring-truncating; they only reorder/drop rows, keeping each
     * row's array-shape intact). PHPStan can't see this invariant through
     * the SliceCompressor interface boundary, so we suppress its array-shape
     * narrowing here.
     *
     * @param array<string, list<array<string, mixed>>> $payloads
     */
    private function rebuildBundle(EvidenceBundle $original, array $payloads): EvidenceBundle
    {
        $vitalsList = $payloads['vitals'] ?? [];
        $vitals = $vitalsList === [] ? null : $vitalsList[0];

        $socialList = $payloads['social_history'] ?? [];
        $social = $socialList === [] ? null : $socialList[0];

        // PHPStan cannot connect the SliceCompressor interface boundary
        // back to EvidenceBundle's per-slice array shapes. The runtime
        // shapes are preserved (compressors only reorder/drop rows; they
        // never mutate row contents). Each named arg is suppressed below.
        return new EvidenceBundle(
            pid: $original->pid,
            medications: $payloads['medications'] ?? [], // @phpstan-ignore argument.type
            allergies: $payloads['allergies'] ?? [], // @phpstan-ignore argument.type
            encounters: $payloads['encounters'] ?? [], // @phpstan-ignore argument.type
            notes: $payloads['notes'] ?? [], // @phpstan-ignore argument.type
            problems: $payloads['problems'] ?? [], // @phpstan-ignore argument.type
            vitals: $vitals, // @phpstan-ignore argument.type
            reminders: $payloads['reminders'] ?? [], // @phpstan-ignore argument.type
            labs: $payloads['labs'] ?? [], // @phpstan-ignore argument.type
            assembledAt: $original->assembledAt,
            immunizations: $payloads['immunizations'] ?? [], // @phpstan-ignore argument.type
            familyHistory: $payloads['family_history'] ?? [], // @phpstan-ignore argument.type
            socialHistory: $social, // @phpstan-ignore argument.type
            procedures: $payloads['procedures'] ?? [], // @phpstan-ignore argument.type
        );
    }
}
