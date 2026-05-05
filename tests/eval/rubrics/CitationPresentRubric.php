<?php

/**
 * CitationPresentRubric — verifies every claim carries a complete 5-field
 * citation (source_type, source_id, page_or_section, field_or_chunk_id,
 * quote_or_value). All five must be non-empty strings.
 *
 * Pass threshold: 95% (per W2_ARCHITECTURE.md §8). Walks the payload and
 * collects every object with a "citation" key, plus any top-level
 * "citations" arrays in the actual_result. Any missing or blank field
 * fails the case.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

final class CitationPresentRubric implements RubricInterface
{
    private const REQUIRED_FIELDS = [
        'source_type',
        'source_id',
        'page_or_section',
        'field_or_chunk_id',
        'quote_or_value',
    ];

    private ?string $lastFailure = null;

    public function name(): string
    {
        return 'citation_present';
    }

    public function passThreshold(): float
    {
        return 0.95;
    }

    public function evaluate(array $case, array $actualResult): bool
    {
        $this->lastFailure = null;

        $payload = $actualResult['payload'] ?? null;
        if (!is_array($payload)) {
            $this->lastFailure = 'actual_result missing "payload"';
            return false;
        }

        /** @var list<array<string, mixed>> $citations */
        $citations = [];
        $this->collectCitations($payload, $citations);

        // Top-level citations array (e.g., from final-answer responses) also counts.
        if (isset($actualResult['citations']) && is_array($actualResult['citations'])) {
            foreach ($actualResult['citations'] as $cite) {
                if (is_array($cite)) {
                    $citations[] = $cite;
                }
            }
        }

        if ($citations === []) {
            // No citations at all: fail unless the case explicitly opts out
            // (e.g., refusals do not need citations).
            $expected = $case['expected'] ?? null;
            if (is_array($expected) && ($expected['allow_no_citations'] ?? false) === true) {
                return true;
            }
            $this->lastFailure = 'no citations found in payload';
            return false;
        }

        foreach ($citations as $i => $cite) {
            foreach (self::REQUIRED_FIELDS as $field) {
                if (!isset($cite[$field]) || !is_string($cite[$field]) || trim($cite[$field]) === '') {
                    $this->lastFailure = sprintf(
                        'citation #%d missing or empty field "%s"',
                        $i,
                        $field,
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
     * Recursively walks an associative payload and collects every value
     * found under a "citation" key, plus any "citations"-keyed lists.
     *
     * @param array<int|string, mixed>      $node
     * @param list<array<string, mixed>>    $out
     */
    private function collectCitations(array $node, array &$out): void
    {
        foreach ($node as $key => $value) {
            if ($key === 'citation' && is_array($value)) {
                /** @var array<string, mixed> $value */
                $out[] = $value;
                continue;
            }
            if ($key === 'citations' && is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        /** @var array<string, mixed> $item */
                        $out[] = $item;
                    }
                }
                continue;
            }
            if (is_array($value)) {
                $this->collectCitations($value, $out);
            }
        }
    }
}
