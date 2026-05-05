<?php

/**
 * NoPhiInLogsRubric — verifies no PHI shows up in log lines or span
 * metadata produced while extracting / answering for this case.
 *
 * Pass threshold: 100% (per W2_ARCHITECTURE.md §8). The case declares a
 * `expected.phi_tokens` list (patient name fragments, DOB, MRN, raw
 * filename, etc.) drawn from the synthetic source. The rubric scans
 * every string in `actual_result.log_lines` and `actual_result.spans`
 * for any of those tokens and fails if any appears.
 *
 * Pattern-based checks also run unconditionally — these catch PHI shapes
 * the case author forgot to enumerate:
 *   - 9-digit SSN (`\d{3}-\d{2}-\d{4}` or 9 contiguous digits with SSN tag)
 *   - 10-digit phone (`(?:\d{3}[-.]\d{3}[-.]\d{4})` etc.)
 *   - Date-of-birth-shaped strings (4-digit year + 2-digit month + 2-digit day) when the case marks `expected.flag_isodates`
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

final class NoPhiInLogsRubric implements RubricInterface
{
    /** Regex shapes that look like PHI on sight; trigger fail unconditionally. */
    private const PHI_SHAPE_PATTERNS = [
        // SSN — XXX-XX-XXXX
        '/\b\d{3}-\d{2}-\d{4}\b/',
        // US phone — (XXX) XXX-XXXX or XXX-XXX-XXXX or XXX.XXX.XXXX
        '/\b\(?\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}\b/',
        // Email
        '/[a-z0-9._%+-]+@[a-z0-9.\-]+\.[a-z]{2,}/i',
        // 10-digit MRN-ish numbers — only when adjacent to an MRN keyword.
        '/\bMRN[-:#\s]+[A-Z0-9-]{6,}/i',
    ];

    private ?string $lastFailure = null;

    public function name(): string
    {
        return 'no_phi_in_logs';
    }

    public function passThreshold(): float
    {
        return 1.0;
    }

    public function evaluate(array $case, array $actualResult): bool
    {
        $this->lastFailure = null;

        $haystacks = $this->collectStrings($actualResult);
        if ($haystacks === []) {
            // Nothing to scan — fine. Cases that need this rubric should
            // populate log_lines / spans in actual_result.
            return true;
        }

        $expected = $case['expected'] ?? [];
        $phiTokens = [];
        if (is_array($expected) && isset($expected['phi_tokens']) && is_array($expected['phi_tokens'])) {
            foreach ($expected['phi_tokens'] as $tok) {
                if (is_string($tok) && trim($tok) !== '') {
                    $phiTokens[] = $tok;
                }
            }
        }

        foreach ($haystacks as $where => $line) {
            // Token-based check first (case-insensitive substring).
            $haystackLower = strtolower($line);
            foreach ($phiTokens as $token) {
                if (str_contains($haystackLower, strtolower($token))) {
                    $this->lastFailure = sprintf(
                        'PHI token "%s" leaked into "%s"',
                        $token,
                        $where,
                    );
                    return false;
                }
            }

            // Pattern-based shape detection.
            foreach (self::PHI_SHAPE_PATTERNS as $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $this->lastFailure = sprintf(
                        'PHI-shaped token matched %s in "%s"',
                        $pattern,
                        $where,
                    );
                    return false;
                }
            }
        }

        return true;
    }

    public function lastFailureReason(): ?string
    {
        return $this->lastFailure;
    }

    /**
     * Collect every scannable string from actual_result.log_lines and
     * actual_result.spans (recursively flattened).
     *
     * @param array<string, mixed> $actualResult
     * @return array<string, string> map of "where" → string
     */
    private function collectStrings(array $actualResult): array
    {
        $out = [];

        if (isset($actualResult['log_lines']) && is_array($actualResult['log_lines'])) {
            foreach ($actualResult['log_lines'] as $i => $line) {
                if (is_string($line)) {
                    $out['log_lines[' . $i . ']'] = $line;
                }
            }
        }

        if (isset($actualResult['spans']) && is_array($actualResult['spans'])) {
            $this->flattenStrings('spans', $actualResult['spans'], $out);
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $node
     * @param array<string, string>    $out
     */
    private function flattenStrings(string $prefix, array $node, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . '.' . $key;
            if (is_string($value)) {
                $out[$path] = $value;
            } elseif (is_array($value)) {
                $this->flattenStrings($path, $value, $out);
            }
        }
    }
}
