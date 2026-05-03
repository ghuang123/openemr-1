<?php

/**
 * SliceCompressor — strategy interface for shrinking one chart slice to fit a token budget.
 *
 * Each implementation is a stateless pure function over its input. Compressors
 * never mutate the provided array. They reorder, drop, or replace rows with
 * structured summary rows ("N additional mild allergies"), but they never
 * substr() a serialized slice body — that would corrupt clinical content
 * mid-token.
 *
 * Compressors are constructed once and reused; they are safe to share.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

interface SliceCompressor
{
    /**
     * Returns a new slice array whose serialized form fits within `targetTokens`.
     *
     * If the input is already under budget the implementation MUST return it
     * unchanged. If the slice cannot be compressed below `targetTokens` the
     * implementation returns the smallest representation it can produce; the
     * caller (the allocator) then decides whether to drop the slice.
     *
     * @param array<int, array<string, mixed>> $slice
     * @return array<int, array<string, mixed>>
     */
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array;
}
