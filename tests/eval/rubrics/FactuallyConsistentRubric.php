<?php

/**
 * FactuallyConsistentRubric — verifies the actual_result agrees with the
 * golden case's "expected.facts" pin-points (key clinical values, dates,
 * patient name, abnormal flags, etc.).
 *
 * Pass threshold: 85% (per W2_ARCHITECTURE.md §8). The MVP implementation
 * does string/numeric pin-point comparison rather than calling an LLM
 * judge: it walks the case's `expected.facts` map of "json-pointer-ish
 * paths" → expected values, and asserts the payload contains them at the
 * declared locations. This avoids burning tokens on every CI run while
 * still catching fabricated values, swapped units, and dropped tests.
 *
 * Pointer syntax (subset of RFC 6901 plus "*" for "any list index"):
 *   "/patient/full_name"
 *   "/tests/0/value"
 *   "/tests/* /test_name"  (matches any element)
 *
 * Each path's value must equal the expected value via either:
 *   - exact string match, OR
 *   - numeric equality with 0.5% tolerance (handles 142 vs "142"), OR
 *   - case-insensitive substring match when `expected.facts_match` is "contains".
 *
 * Future: a `factually_consistent_judge` mode can swap to an LLM judge
 * for nuanced fluency cases without changing the rubric contract.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

final class FactuallyConsistentRubric implements RubricInterface
{
    private ?string $lastFailure = null;

    public function name(): string
    {
        return 'factually_consistent';
    }

    public function passThreshold(): float
    {
        return 0.85;
    }

    public function evaluate(array $case, array $actualResult): bool
    {
        $this->lastFailure = null;

        $expected = $case['expected'] ?? [];
        if (!is_array($expected)) {
            $this->lastFailure = 'case missing "expected"';
            return false;
        }

        $facts = $expected['facts'] ?? [];
        if (!is_array($facts) || $facts === []) {
            // No declared facts → treat as automatically consistent.
            // Cases that need this rubric must declare expected.facts.
            return true;
        }

        $payload = $actualResult['payload'] ?? null;
        if (!is_array($payload)) {
            $this->lastFailure = 'actual_result missing "payload"';
            return false;
        }

        $matchMode = $expected['facts_match'] ?? 'exact';
        if (!is_string($matchMode)) {
            $matchMode = 'exact';
        }

        foreach ($facts as $pointer => $expectedValue) {
            if (!is_string($pointer)) {
                continue;
            }
            $actualValues = $this->resolvePointer($payload, $pointer);
            if ($actualValues === []) {
                $this->lastFailure = sprintf('pointer "%s" not found in payload', $pointer);
                return false;
            }
            $matched = false;
            foreach ($actualValues as $actualValue) {
                if ($this->valuesMatch($actualValue, $expectedValue, $matchMode)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $this->lastFailure = sprintf(
                    'pointer "%s" expected %s but got %s',
                    $pointer,
                    $this->scalarToString($expectedValue),
                    $this->scalarToString($actualValues[0]),
                );
                return false;
            }
        }

        return true;
    }

    public function lastFailureReason(): ?string
    {
        return $this->lastFailure;
    }

    /**
     * Resolve an RFC-6901-ish pointer with optional "*" wildcard to one
     * or more values.
     *
     * @param array<int|string, mixed> $node
     * @return list<mixed>
     */
    private function resolvePointer(array $node, string $pointer): array
    {
        $segments = array_values(array_filter(explode('/', $pointer), static fn ($s) => $s !== ''));
        return $this->walk($node, $segments);
    }

    /**
     * @param mixed                 $node
     * @param list<string>          $segments
     * @return list<mixed>
     */
    private function walk(mixed $node, array $segments): array
    {
        if ($segments === []) {
            return [$node];
        }
        $head = array_shift($segments);
        if (!is_array($node)) {
            return [];
        }

        if ($head === '*') {
            $out = [];
            foreach ($node as $child) {
                foreach ($this->walk($child, $segments) as $v) {
                    $out[] = $v;
                }
            }
            return $out;
        }

        if (!array_key_exists($head, $node)) {
            // Numeric segment may be an int in PHP-decoded arrays.
            if (ctype_digit($head) && array_key_exists((int) $head, $node)) {
                return $this->walk($node[(int) $head], $segments);
            }
            return [];
        }

        return $this->walk($node[$head], $segments);
    }

    private function valuesMatch(mixed $actual, mixed $expected, string $mode): bool
    {
        if (is_numeric($actual) && is_numeric($expected)) {
            $a = (float) $actual;
            $e = (float) $expected;
            if ($a === $e) {
                return true;
            }
            $tolerance = max(0.005 * abs($e), 0.0001);
            return abs($a - $e) <= $tolerance;
        }

        if ($mode === 'contains' && is_string($actual) && is_string($expected)) {
            return stripos($actual, $expected) !== false;
        }

        // Fall back to scalar string equality.
        return $this->scalarToString($actual) === $this->scalarToString($expected);
    }

    private function scalarToString(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        if ($v === null) {
            return 'null';
        }
        return json_encode($v) ?: '<unencodable>';
    }
}
