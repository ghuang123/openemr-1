<?php

/**
 * BudgetReport — telemetry-source DTO emitted by every TokenBudgetAllocator run.
 *
 * Every field is metadata-only and PHI-clean: slice names are closed-set
 * labels, counts are integers, no raw chart content escapes. This is what
 * `CoPilotService` mirrors into the `openemr.copilot.token_budget.*` span
 * attributes.
 *
 * `overflow=true` means even after applying every available compressor the
 * allocator had to drop one or more slices (always Normal-tier first, then
 * High; never Critical — Critical exhaustion throws instead).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final readonly class BudgetReport
{
    /**
     * @param int                  $totalBudget       Total token budget for this run.
     * @param int                  $consumed          Tokens consumed by the budgeted bundle.
     * @param array<string, int>   $perSliceConsumed  Tokens consumed per slice key.
     * @param list<string>         $compressedSlices  Slice keys whose compressor was invoked.
     * @param list<string>         $droppedSlices     Slice keys dropped entirely.
     * @param bool                 $overflow          True if any slice was dropped.
     * @param string               $heuristicVersion  Token-counter version (for parity audits).
     */
    public function __construct(
        public int $totalBudget,
        public int $consumed,
        public array $perSliceConsumed,
        public array $compressedSlices,
        public array $droppedSlices,
        public bool $overflow,
        public string $heuristicVersion,
    ) {}
}
