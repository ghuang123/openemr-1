<?php

/**
 * NotesCompressor — drops oldest notes whole; never substring-truncates a note body.
 *
 * Notes are sorted newest-first by `date` and then by `id` (stable across runs).
 * If the slice exceeds budget, notes are dropped from the tail (oldest) one
 * at a time until the slice fits or zero remain. The body of any retained
 * note is left untouched — substring-truncating mid-sentence corrupts the
 * assessment-and-plan continuity the briefing depends on.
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

final class NotesCompressor implements SliceCompressor
{
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === [] || $counter->countRows(array_values($slice)) <= $targetTokens) {
            return $slice;
        }

        $sorted = $slice;
        usort($sorted, static function (array $a, array $b): int {
            $da = $a['date'] ?? null;
            $db = $b['date'] ?? null;
            $cmp = strcmp(is_string($db) ? $db : '', is_string($da) ? $da : '');
            if ($cmp !== 0) {
                return $cmp;
            }
            $ia = $a['id'] ?? null;
            $ib = $b['id'] ?? null;
            $iaInt = is_int($ia) ? $ia : (is_string($ia) && ctype_digit($ia) ? (int) $ia : 0);
            $ibInt = is_int($ib) ? $ib : (is_string($ib) && ctype_digit($ib) ? (int) $ib : 0);
            return $ibInt <=> $iaInt;
        });

        while ($sorted !== [] && $counter->countRows($sorted) > $targetTokens) {
            array_pop($sorted);
        }

        return $sorted;
    }
}
