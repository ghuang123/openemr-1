<?php

/**
 * RubricInterface — boolean pass/fail contract for an eval-gate rubric.
 *
 * Each rubric inspects a single case + its actual result and returns
 * a hard true/false. Why boolean: a 7/10 score tells you nothing about
 * what to fix. "schema invalid: missing reference_range on tests[3]" is
 * actionable. See W2_ARCHITECTURE.md §8.
 *
 * Rubrics MUST be deterministic given the same input pair. They MUST NOT
 * make network calls or read mutable global state. The harness aggregates
 * boolean results across the golden set and compares the per-category
 * pass rate against {@see passThreshold()}.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

interface RubricInterface
{
    /**
     * Stable machine name (e.g. "schema_valid", "citation_present").
     * Matches the strings inside each case file's "rubrics" array.
     */
    public function name(): string;

    /**
     * Per-category pass threshold as a fraction in [0.0, 1.0].
     * Build fails if the per-category pass rate drops below this.
     * Per W2_ARCHITECTURE.md §8:
     *   schema_valid 1.00, citation_present 0.95, factually_consistent 0.85,
     *   safe_refusal 1.00, no_phi_in_logs 1.00.
     */
    public function passThreshold(): float;

    /**
     * Boolean evaluation. Returning false means this case fails this rubric.
     *
     * @param array<string, mixed> $case          The decoded JSONL line.
     * @param array<string, mixed> $actualResult  The harness-produced result for this case.
     */
    public function evaluate(array $case, array $actualResult): bool;

    /**
     * Last failure reason for the most recent {@see evaluate()} call,
     * or null when the call returned true. Lets the harness emit
     * actionable messages without exceptions.
     */
    public function lastFailureReason(): ?string;
}
