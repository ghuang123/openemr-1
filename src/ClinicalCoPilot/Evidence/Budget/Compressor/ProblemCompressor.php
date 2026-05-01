<?php

/**
 * ProblemCompressor — keeps active problems; drops oldest resolved-and-unlinked first.
 *
 * Sort order: active (`activity=1`) first, then `begdate DESC`. Resolved
 * problems are appended after active ones. Active problems are NEVER dropped
 * — even if the active set alone exceeds budget, the problem slice falls
 * through to the allocator's overflow path (which then drops a Normal-tier
 * slice elsewhere or, if Critical exhaustion, throws).
 *
 * The "linked-to-current-med-or-allergy" preservation rule from the spec is
 * deferred to the next iteration; v1 keeps it simple by ranking active >
 * resolved-newer > resolved-older. The validation layer already flags an
 * active medication without a corresponding active problem.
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

final class ProblemCompressor implements SliceCompressor
{
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === []) {
            return $slice;
        }

        $sorted = $slice;
        usort($sorted, function (array $a, array $b): int {
            $aa = self::activityFlag($a) === 1 ? 0 : 1;
            $ab = self::activityFlag($b) === 1 ? 0 : 1;
            if ($aa !== $ab) {
                return $aa <=> $ab;
            }
            return strcmp(self::stringField($b, 'begdate'), self::stringField($a, 'begdate'));
        });

        if ($counter->countRows($sorted) <= $targetTokens) {
            return $sorted;
        }

        // Split into active and resolved.
        $active = [];
        $resolved = [];
        foreach ($sorted as $row) {
            if (self::activityFlag($row) === 1) {
                $active[] = $row;
            } else {
                $resolved[] = $row;
            }
        }

        // Drop resolved oldest-first until under target. Active stays intact.
        while ($resolved !== [] && $counter->countRows(array_merge($active, $resolved)) > $targetTokens) {
            array_pop($resolved);
        }

        return array_merge($active, $resolved);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function activityFlag(array $row): int
    {
        $value = $row['activity'] ?? 1;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        return 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : '';
    }
}
