<?php

/**
 * SliceAllocation — registry entry describing how one chart slice consumes the budget.
 *
 * `defaultShare` is the slice's share of the total token budget under normal
 * conditions. `maxShare` (≤ 1.5 × defaultShare per spec) caps the slice's
 * absolute consumption when the allocator redistributes leftover budget from
 * underutilized slices. `compressorClass` is the FQN of the SliceCompressor
 * implementation that knows how to shrink this slice's contents.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final readonly class SliceAllocation
{
    /**
     * @param string     $sliceName       Slice key as it appears on EvidenceBundle.
     * @param SliceTier  $tier            Priority tier; Critical is never dropped.
     * @param float      $defaultShare    Default share of total budget (0..1).
     * @param float      $maxShare        Absolute cap on share (0..1, ≥ defaultShare).
     * @param class-string<SliceCompressor> $compressorClass FQN of the compressor.
     */
    public function __construct(
        public string $sliceName,
        public SliceTier $tier,
        public float $defaultShare,
        public float $maxShare,
        public string $compressorClass,
    ) {}
}
