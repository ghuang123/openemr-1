<?php

/**
 * AllergyCompressor — keeps every severe/moderate allergy verbatim, summarizes mild.
 *
 * Severity ordering (high → low): severe, moderate, mild, unknown. Within each
 * tier rows are sorted by `begdate DESC` (newer first) for stable output. If
 * the slice still exceeds budget after retaining all severe + moderate +
 * top-N mild rows, the remaining mild rows collapse into a single summary row:
 *
 *   {summary: "N additional mild allergies", count: N, agents: [..up to 5..]}
 *
 * The summary row preserves the agent list (deduplicated, capped at 5) so the
 * physician still sees what was hidden. Severe and moderate rows are NEVER
 * collapsed — losing them would be a clinical-safety regression.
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

final class AllergyCompressor implements SliceCompressor
{
    private const SEVERITY_RANK = [
        'severe' => 0,
        'moderate' => 1,
        'mild' => 2,
        'unknown' => 3,
    ];

    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === []) {
            return $slice;
        }

        $sorted = $slice;
        usort($sorted, function (array $a, array $b): int {
            $ra = self::SEVERITY_RANK[self::stringField($a, 'severity', 'unknown')] ?? 3;
            $rb = self::SEVERITY_RANK[self::stringField($b, 'severity', 'unknown')] ?? 3;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return strcmp(self::stringField($b, 'begdate'), self::stringField($a, 'begdate'));
        });

        if ($counter->countRows($sorted) <= $targetTokens) {
            return $sorted;
        }

        // Always keep severe + moderate verbatim. Drop mild (and unknown) into a summary row.
        $kept = [];
        $mild = [];
        foreach ($sorted as $row) {
            $sev = self::stringField($row, 'severity', 'unknown');
            if ($sev === 'severe' || $sev === 'moderate') {
                $kept[] = $row;
            } else {
                $mild[] = $row;
            }
        }

        if ($mild === []) {
            return $kept;
        }

        $agents = [];
        foreach ($mild as $row) {
            $title = trim(self::stringField($row, 'title'));
            if ($title !== '' && !in_array($title, $agents, true)) {
                $agents[] = $title;
                if (count($agents) >= 5) {
                    break;
                }
            }
        }

        $kept[] = [
            'summary' => count($mild) . ' additional mild allergies',
            'count' => count($mild),
            'agents' => $agents,
        ];

        return $kept;
    }

    /**
     * Reads a string field from a heterogeneous row, returning $default when
     * the value is missing or non-string. Lower-cased to keep severity match
     * case-insensitive without ad-hoc strtolower at call sites.
     *
     * @param array<string, mixed> $row
     */
    private static function stringField(array $row, string $key, string $default = ''): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            return $key === 'severity' ? strtolower($default) : $default;
        }
        return $key === 'severity' ? strtolower($value) : $value;
    }
}
