<?php

/**
 * ImmunizationCompressor — keeps most recent per CVX; summarizes older same-CVX rows.
 *
 * EvidenceBundle does not yet expose an immunizations slice (Phase 1
 * evidence types add it). This compressor ships now so the registry has a
 * complete shape; today the slice is always empty so this code is a no-op
 * at runtime. Tests cover the algorithm against synthetic input.
 *
 * Strategy:
 * 1. Group rows by `cvx` code.
 * 2. Keep the most recent (`administered_date DESC`) per CVX verbatim.
 * 3. Replace older same-CVX rows with a summary row:
 *      {cvx, summary: "N additional historical since YYYY"}
 * 4. If still over budget: drop entire CVX groups whose latest is > 10 years
 *    ago, oldest-first.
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

final class ImmunizationCompressor implements SliceCompressor
{
    private const RECENT_CUTOFF_YEARS = 10;

    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === [] || $counter->countRows(array_values($slice)) <= $targetTokens) {
            return $slice;
        }

        // Group by CVX (or row index when CVX missing — those never collapse).
        $byCvx = [];
        $orphans = [];
        foreach ($slice as $row) {
            $cvx = $row['cvx'] ?? null;
            if (is_string($cvx) && $cvx !== '') {
                $byCvx[$cvx] ??= [];
                $byCvx[$cvx][] = $row;
            } else {
                $orphans[] = $row;
            }
        }

        $kept = [];
        foreach ($byCvx as $cvxKey => $rows) {
            // PHP coerces numeric-string array keys to int at runtime; PHPStan
            // narrows $cvxKey to string. This cast is a no-op for PHPStan's
            // model and a defensive coercion for the actual runtime.
            $cvx = (string) $cvxKey; // @phpstan-ignore cast.useless
            // Sort newest-first within group.
            usort($rows, static function (array $a, array $b): int {
                $da = $a['administered_date'] ?? null;
                $db = $b['administered_date'] ?? null;
                return strcmp(is_string($db) ? $db : '', is_string($da) ? $da : '');
            });
            $latest = $rows[0];
            $kept[] = $latest;
            $extra = count($rows) - 1;
            if ($extra > 0) {
                $oldestRaw = $rows[count($rows) - 1]['administered_date'] ?? null;
                $oldestDate = is_string($oldestRaw) ? $oldestRaw : '';
                $sinceYear = $oldestDate !== '' ? substr($oldestDate, 0, 4) : 'unknown';
                $kept[] = [
                    'cvx' => $cvx,
                    'summary' => $extra . ' additional historical since ' . $sinceYear,
                ];
            }
        }
        foreach ($orphans as $row) {
            $kept[] = $row;
        }

        if ($counter->countRows($kept) <= $targetTokens) {
            return $kept;
        }

        // Still over budget — drop entire CVX groups whose latest is > 10 years ago, oldest-first.
        $cutoff = (new \DateTimeImmutable('-' . self::RECENT_CUTOFF_YEARS . ' years'))->format('Y-m-d');

        // Collect a list of (sortKey=latest_date, rows[]) pairs we still hold.
        // For simplicity, drop pairs whose latest < cutoff one CVX at a time.
        $byLatest = [];
        foreach ($byCvx as $cvxKey => $rows) {
            $latestDate = '';
            foreach ($rows as $row) {
                $d = $row['administered_date'] ?? null;
                if (is_string($d) && strcmp($d, $latestDate) > 0) {
                    $latestDate = $d;
                }
            }
            // @phpstan-ignore cast.useless
            $byLatest[] = ['cvx' => (string) $cvxKey, 'latestDate' => $latestDate];
        }
        // Sort oldest-latest first.
        usort($byLatest, static function (array $a, array $b): int {
            return strcmp($a['latestDate'], $b['latestDate']);
        });

        // Re-walk and drop stale CVX groups.
        foreach ($byLatest as $entry) {
            $cvx = $entry['cvx'];
            $latestDate = $entry['latestDate'];
            if ($latestDate !== '' && $latestDate < $cutoff) {
                $kept = self::stripCvx($kept, $cvx);
                if ($counter->countRows($kept) <= $targetTokens) {
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function stripCvx(array $rows, string $cvx): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($cvx): bool {
            $value = $row['cvx'] ?? null;
            return (is_string($value) ? $value : '') !== $cvx;
        }));
    }
}
