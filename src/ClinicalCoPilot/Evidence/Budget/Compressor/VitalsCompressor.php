<?php

/**
 * VitalsCompressor — thins a vitals time-series down to most-recent N per measure.
 *
 * v1 of EvidenceBundle stores at most ONE vitals record (the most recent).
 * For that case the compressor is effectively pass-through: a single row
 * never exceeds even a tight budget. The compressor is implemented as
 * per-measure tail retention so it gracefully scales when the assembler
 * begins returning a vitals time-series (Phase 1 evidence types).
 *
 * Strategy: keep the most recent N per non-null measure (bps/bpd, weight,
 * BMI, pulse, temperature). N steps down 5 → 3 → 1 if budget is still tight.
 * Across-measure ordering is preserved (newest first by `date`).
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

final class VitalsCompressor implements SliceCompressor
{
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === [] || $counter->countRows(array_values($slice)) <= $targetTokens) {
            return $slice;
        }

        // Sort newest first by date.
        $sorted = $slice;
        usort($sorted, static function (array $a, array $b): int {
            $da = $a['date'] ?? null;
            $db = $b['date'] ?? null;
            return strcmp(is_string($db) ? $db : '', is_string($da) ? $da : '');
        });

        foreach ([5, 3, 1] as $perMeasure) {
            $kept = self::keepPerMeasure($sorted, $perMeasure);
            if ($counter->countRows($kept) <= $targetTokens) {
                return $kept;
            }
        }

        // Couldn't compress further; return the smallest representation produced.
        return self::keepPerMeasure($sorted, 1);
    }

    /**
     * Returns the first $n rows that contribute a non-null value for each
     * tracked measure, preserving the input order. A single row may be the
     * "newest" for multiple measures and is therefore counted once.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function keepPerMeasure(array $rows, int $n): array
    {
        $measures = ['bps', 'bpd', 'weight', 'BMI', 'pulse', 'temperature'];
        $kept = [];
        $countsPerMeasure = array_fill_keys($measures, 0);
        foreach ($rows as $row) {
            $rowContributes = false;
            foreach ($measures as $measure) {
                if (($row[$measure] ?? null) !== null && $countsPerMeasure[$measure] < $n) {
                    $countsPerMeasure[$measure]++;
                    $rowContributes = true;
                }
            }
            if ($rowContributes) {
                $kept[] = $row;
            }
            // Stop once every measure has hit the cap.
            $allCapped = true;
            foreach ($measures as $measure) {
                if ($countsPerMeasure[$measure] < $n) {
                    $allCapped = false;
                    break;
                }
            }
            if ($allCapped) {
                break;
            }
        }
        return $kept;
    }
}
