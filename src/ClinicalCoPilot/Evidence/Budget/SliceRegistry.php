<?php

/**
 * SliceRegistry — single source of truth for budget shares + per-slice compressors.
 *
 * The default shares sum to 1.0 (asserted by `SliceRegistryTest`). The 12-slice
 * shape covers the EvidenceBundle as it exists in Track 7 #1 (8 original slices)
 * plus the four Phase 1 evidence types (immunizations, family_history,
 * social_history, procedures). Slices not present on the bundle at runtime
 * simply contribute zero consumption.
 *
 * Shares are assigned by clinical signal density:
 *  - Critical (allergies, medications, problems): never dropped, max share 1.5x default.
 *  - High (vitals, labs, reminders, social_history): may compress, retained
 *    until budget pressure forces drop. social_history is High because
 *    tobacco/alcohol/exercise are direct drivers of preventive-care decisions.
 *  - Normal (encounters, notes, immunizations, family_history, procedures):
 *    first to drop.
 *
 * Phase 1 rebalance (2026-05-02): added social_history (0.04) and procedures
 * (0.04) at +0.08 total. Reclaimed by trimming notes (0.10→0.07), encounters
 * (0.08→0.06), labs (0.14→0.12), problems (0.18→0.17). All max-shares ≤
 * 1.5×default-share per spec.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\AllergyCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\FamilyHistoryCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\ImmunizationCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\LabsCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\MedicationCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\NotesCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\NullCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\ProblemCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\VitalsCompressor;

final class SliceRegistry
{
    /** @var list<SliceAllocation>|null */
    private static ?array $slices = null;

    /**
     * @return list<SliceAllocation>
     */
    public static function slices(): array
    {
        return self::$slices ??= [
            new SliceAllocation('allergies',      SliceTier::Critical, 0.12, 0.18, AllergyCompressor::class),
            new SliceAllocation('medications',    SliceTier::Critical, 0.18, 0.27, MedicationCompressor::class),
            new SliceAllocation('problems',       SliceTier::Critical, 0.17, 0.25, ProblemCompressor::class),
            new SliceAllocation('vitals',         SliceTier::High,     0.08, 0.12, VitalsCompressor::class),
            new SliceAllocation('labs',           SliceTier::High,     0.12, 0.18, LabsCompressor::class),
            new SliceAllocation('reminders',      SliceTier::High,     0.06, 0.06, NullCompressor::class),
            new SliceAllocation('social_history', SliceTier::High,     0.04, 0.06, NullCompressor::class),
            new SliceAllocation('encounters',     SliceTier::Normal,   0.06, 0.08, NullCompressor::class),
            new SliceAllocation('notes',          SliceTier::Normal,   0.07, 0.10, NotesCompressor::class),
            new SliceAllocation('immunizations',  SliceTier::Normal,   0.04, 0.06, ImmunizationCompressor::class),
            new SliceAllocation('family_history', SliceTier::Normal,   0.02, 0.03, FamilyHistoryCompressor::class),
            new SliceAllocation('procedures',     SliceTier::Normal,   0.04, 0.06, NullCompressor::class),
        ];
    }

    /**
     * Returns an allocation by slice name, or null when the slice is unknown.
     * The allocator falls back to a synthetic Normal/1% entry on null.
     */
    public static function find(string $sliceName): ?SliceAllocation
    {
        foreach (self::slices() as $allocation) {
            if ($allocation->sliceName === $sliceName) {
                return $allocation;
            }
        }
        return null;
    }
}
