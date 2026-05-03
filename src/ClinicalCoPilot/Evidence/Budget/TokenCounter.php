<?php

/**
 * TokenCounter — deterministic char-based token estimator (v1).
 *
 * v1 ships a single, dependency-free heuristic: ceil(mb_strlen / 3.6) tokens.
 * This deliberately overestimates compared to a true BPE tokenizer (BPE on
 * English averages ~4.0 chars/token) so the budget under-allocates by a few
 * percent rather than over-allocates and busts the LLM context window.
 *
 * `safeBudget()` applies a 10% safety margin: compressors aim at 0.9 × allocation.
 *
 * Per the orchestrator's locked simplifications, this is a `final class` with
 * a single counting method — not an interface. If a real tokenizer ships
 * later (e.g., tiktoken-php), introduce the interface ladder at that point;
 * one-of-something is not a contract yet.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final class TokenCounter
{
    public const VERSION = 'v1-chars-3.6-margin-10';

    private const CHARS_PER_TOKEN = 3.6;

    private const SAFETY_MARGIN = 0.9;

    public function count(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }

    /**
     * Returns 90% of the given allocation. Compressors target this number,
     * leaving headroom for serialization framing the chart-data block adds
     * around the slice payload.
     */
    public function safeBudget(int $allocation): int
    {
        if ($allocation <= 0) {
            return 0;
        }
        return (int) floor($allocation * self::SAFETY_MARGIN);
    }

    /**
     * Convenience: tokens consumed by a list of structured rows once
     * serialized to compact JSON. Compressors use this to measure
     * incremental cost while building the output set.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function countRows(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $encoded = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            // Pathological inputs (e.g. malformed UTF-8) — overestimate to be safe.
            return PHP_INT_MAX;
        }
        return $this->count($encoded);
    }
}
