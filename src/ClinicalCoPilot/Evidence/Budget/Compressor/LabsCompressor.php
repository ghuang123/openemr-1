<?php

/**
 * LabsCompressor — keeps every abnormal result; thins normals oldest-first.
 *
 * Sort order: abnormal (`abnormal != ''`) first, then `date DESC`. All
 * abnormals are retained verbatim; under-budget runs preserve up to 3
 * normals per panel (`name` is the panel key for v1 — a future assembler
 * may add an explicit panel column). Excess normals are dropped oldest-first
 * within each panel. Abnormals are NEVER dropped; they're the primary signal
 * the briefing surfaces to the physician.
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

final class LabsCompressor implements SliceCompressor
{
    private const NORMALS_PER_PANEL = 3;

    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === []) {
            return $slice;
        }

        $sorted = $slice;
        usort($sorted, static function (array $a, array $b): int {
            $aa = self::isAbnormal($a) ? 0 : 1;
            $ab = self::isAbnormal($b) ? 0 : 1;
            if ($aa !== $ab) {
                return $aa <=> $ab;
            }
            $da = $a['date'] ?? null;
            $db = $b['date'] ?? null;
            return strcmp(is_string($db) ? $db : '', is_string($da) ? $da : '');
        });

        if ($counter->countRows($sorted) <= $targetTokens) {
            return $sorted;
        }

        // Keep all abnormals; cap normals at NORMALS_PER_PANEL per panel.
        $kept = [];
        $normalsPerPanel = [];
        foreach ($sorted as $row) {
            if (self::isAbnormal($row)) {
                $kept[] = $row;
                continue;
            }
            $name = $row['name'] ?? '';
            $panel = is_string($name) ? $name : '';
            $normalsPerPanel[$panel] = ($normalsPerPanel[$panel] ?? 0) + 1;
            if ($normalsPerPanel[$panel] <= self::NORMALS_PER_PANEL) {
                $kept[] = $row;
            }
        }

        if ($counter->countRows($kept) <= $targetTokens) {
            return $kept;
        }

        // Still over — drop oldest normals one at a time.
        $abnormals = array_values(array_filter($kept, static fn (array $r): bool => self::isAbnormal($r)));
        $normals = array_values(array_filter($kept, static fn (array $r): bool => !self::isAbnormal($r)));
        // $normals is already date-DESC; drop from the tail (oldest).
        while ($normals !== [] && $counter->countRows(array_merge($abnormals, $normals)) > $targetTokens) {
            array_pop($normals);
        }

        return array_merge($abnormals, $normals);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function isAbnormal(array $row): bool
    {
        $abn = $row['abnormal'] ?? null;
        return is_string($abn) && $abn !== '';
    }
}
