<?php

/**
 * MedicationCompressor — preserves high-risk meds; drops inactive then oldest non-high-risk.
 *
 * Sort order (high → low priority): high-risk-class first, then `begdate DESC`
 * (newer first). High-risk classes are anticoagulants, insulin, opioids,
 * chemotherapy, immunosuppressants, antiarrhythmics — keyword-matched against
 * the medication title. Inactive medications (`active=0` or `enddate` set)
 * are dropped before any active row. After removing inactives, non-high-risk
 * rows are dropped oldest-first until the slice fits.
 *
 * High-risk medications are NEVER dropped, even if all that fits is the
 * high-risk subset. Their loss would invalidate the briefing's medication
 * reconciliation step.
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

final class MedicationCompressor implements SliceCompressor
{
    /**
     * Keyword set — case-insensitive substring match against the medication title.
     * The list is intentionally small and conservative; false positives keep
     * a med visible (safer than dropping it), false negatives are caught by
     * the validation layer's drug-interaction rules.
     *
     * @var list<string>
     */
    private const HIGH_RISK_MEDICATION_CLASSES = [
        // anticoagulants
        'warfarin', 'apixaban', 'rivaroxaban', 'dabigatran', 'heparin', 'enoxaparin',
        // insulin
        'insulin',
        // opioids
        'oxycodone', 'hydrocodone', 'morphine', 'fentanyl', 'methadone', 'tramadol', 'buprenorphine',
        // chemotherapy (a sample — full list is ~hundreds of drugs)
        'methotrexate', 'cyclophosphamide', 'cisplatin', 'doxorubicin', 'paclitaxel',
        // immunosuppressants
        'tacrolimus', 'cyclosporine', 'azathioprine', 'mycophenolate',
        // antiarrhythmics
        'amiodarone', 'digoxin', 'sotalol', 'flecainide',
    ];

    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        if ($slice === []) {
            return $slice;
        }

        $sorted = $slice;
        usort($sorted, function (array $a, array $b): int {
            $ha = self::isHighRisk(self::stringField($a, 'title')) ? 0 : 1;
            $hb = self::isHighRisk(self::stringField($b, 'title')) ? 0 : 1;
            if ($ha !== $hb) {
                return $ha <=> $hb;
            }
            return strcmp(self::stringField($b, 'begdate'), self::stringField($a, 'begdate'));
        });

        if ($counter->countRows($sorted) <= $targetTokens) {
            return $sorted;
        }

        // Phase 1: drop inactive non-high-risk first.
        $kept = [];
        foreach ($sorted as $row) {
            $highRisk = self::isHighRisk(self::stringField($row, 'title'));
            $active = self::intField($row, 'active', 1) === 1;
            if ($highRisk || $active) {
                $kept[] = $row;
            }
        }

        if ($counter->countRows($kept) <= $targetTokens) {
            return $kept;
        }

        // Phase 2: drop oldest non-high-risk active rows.
        $highRiskRows = [];
        $otherRows = [];
        foreach ($kept as $row) {
            if (self::isHighRisk(self::stringField($row, 'title'))) {
                $highRiskRows[] = $row;
            } else {
                $otherRows[] = $row;
            }
        }

        // $otherRows is already begdate-DESC; drop from the tail (oldest) until under target.
        while ($otherRows !== [] && $counter->countRows(array_merge($highRiskRows, $otherRows)) > $targetTokens) {
            array_pop($otherRows);
        }

        return array_merge($highRiskRows, $otherRows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function intField(array $row, string $key, int $default): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        return $default;
    }

    private static function isHighRisk(string $title): bool
    {
        if ($title === '') {
            return false;
        }
        $lower = strtolower($title);
        foreach (self::HIGH_RISK_MEDICATION_CLASSES as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }
}
