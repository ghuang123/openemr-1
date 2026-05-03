<?php

/**
 * FamilyHistoryCompressor — drops second-degree relatives first.
 *
 * EvidenceBundle does not yet expose a family-history slice (Phase 1
 * evidence types add it). This compressor ships now so the registry has a
 * complete shape; today the slice is always empty so this code is a no-op
 * at runtime. Tests cover the algorithm against synthetic input.
 *
 * Strategy: keep first-degree relatives (parent, sibling, child) verbatim;
 * drop second-degree relatives (grandparent, aunt/uncle, niece/nephew,
 * grandchild) until the slice fits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\SliceCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;

final class FamilyHistoryCompressor implements SliceCompressor
{
    private const FIRST_DEGREE = ['parent', 'mother', 'father', 'sibling', 'brother', 'sister', 'child', 'son', 'daughter'];

    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === [] || $counter->countRows(array_values($slice)) <= $targetTokens) {
            return $slice;
        }

        $first = [];
        $second = [];
        foreach ($slice as $row) {
            $relationship = $row['relationship'] ?? null;
            if (self::isFirstDegree(is_string($relationship) ? $relationship : '')) {
                $first[] = $row;
            } else {
                $second[] = $row;
            }
        }

        // Drop second-degree relatives oldest-input-first until under target.
        while ($second !== [] && $counter->countRows(array_merge($first, $second)) > $targetTokens) {
            array_pop($second);
        }

        return array_merge($first, $second);
    }

    private static function isFirstDegree(string $relationship): bool
    {
        if ($relationship === '') {
            return false;
        }
        $lower = strtolower(trim($relationship));
        return in_array($lower, self::FIRST_DEGREE, true);
    }
}
