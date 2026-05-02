<?php

/**
 * BriefingTemplate — single source of truth for rendering a structured
 * briefing payload as the doctor-facing 3-section markdown layout.
 *
 * The structured payload is the same shape that:
 *   - the LLM produces under JSON-schema constrained generation
 *     (see {@see PromptRegistry::getBriefingSchema()})
 *   - the deterministic fallback emits when the LLM output fails
 *     post-generation validation
 *     (see {@see PostGenerationValidator::buildSafeFallbackStructured()})
 *
 * Rendering goes through this class either way, so the doctor sees the same
 * 3-section structure (TODAY / ATTENTION / KEY CONTEXT) regardless of which
 * generation path produced the data — this is the structural-determinism
 * guarantee.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Render;

final class BriefingTemplate
{
    /** Section header for same-day/critical-attention items. */
    public const TODAY_HEADER = 'TODAY';

    /** Section header for visit-day attention items that are not life-threatening. */
    public const ATTENTION_HEADER = 'ATTENTION';

    /** Section header for routine context (problems / meds / allergies / vitals). */
    public const KEY_CONTEXT_HEADER = 'KEY CONTEXT';

    /**
     * Renders the structured briefing payload as a markdown-ish 3-section text.
     * The output is consumed by the legacy section-deriver in panel.html.twig
     * for backward compatibility, AND the JSON renderer can render the same
     * payload directly into the structured 3-card UI.
     *
     * Format contract (the JS section-deriver in panel.html.twig depends on it):
     *   - section headers end with `:` so the deriver creates one card per header
     *   - bullets use the leading `- ` glyph
     *   - empty sections are still rendered (with a "None at this visit" line)
     *     so structural determinism holds even on a fully clean chart
     *
     * The parameter is typed as a loose `array<string, mixed>` because the
     * payload crosses an untrusted boundary (LLM JSON decode). Shape
     * conformance is enforced upstream by
     * {@see \OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator::validateStructured()};
     * the renderer itself is defensive about every field.
     *
     * @param array<string, mixed> $structured
     */
    public function render(array $structured): string
    {
        $lines = [];

        $lines[] = self::TODAY_HEADER . ':';
        $todayItems = isset($structured['today']) && is_array($structured['today'])
            ? $structured['today']
            : [];
        if (count($todayItems) === 0) {
            $lines[] = '- No same-day attention items flagged from chart data.';
        } else {
            foreach ($todayItems as $item) {
                $lines[] = '- ' . $this->formatItem($item);
            }
        }
        $lines[] = '';

        $lines[] = self::ATTENTION_HEADER . ':';
        $attentionItems = isset($structured['attention']) && is_array($structured['attention'])
            ? $structured['attention']
            : [];
        if (count($attentionItems) === 0) {
            $lines[] = '- No visit-day attention items flagged from chart data.';
        } else {
            foreach ($attentionItems as $item) {
                $lines[] = '- ' . $this->formatItem($item);
            }
        }
        $lines[] = '';

        $lines[] = self::KEY_CONTEXT_HEADER . ':';
        $keyContext = $structured['key_context'] ?? null;
        if (!is_array($keyContext)) {
            $lines[] = '- No additional context recorded.';
        } else {
            $contextLines = $this->renderKeyContext($keyContext);
            if (count($contextLines) === 0) {
                $lines[] = '- No additional context recorded.';
            } else {
                foreach ($contextLines as $line) {
                    $lines[] = $line;
                }
            }
        }

        return implode("\n", $lines);
    }

    private function formatItem(mixed $item): string
    {
        if (!is_array($item)) {
            return '(invalid item)';
        }
        $text = isset($item['text']) && is_string($item['text']) ? trim($item['text']) : '';
        if ($text === '') {
            return '(empty item)';
        }
        return $text;
    }

    /**
     * @param array<mixed, mixed> $keyContext
     * @return list<string>
     */
    private function renderKeyContext(array $keyContext): array
    {
        $lines = [];

        $problems = $keyContext['active_problems'] ?? null;
        if (is_array($problems) && count($problems) > 0) {
            $lines[] = '- Active problems: ' . implode('; ', array_map(
                static fn (mixed $p): string => is_string($p) ? $p : '',
                $problems,
            ));
        }

        $meds = $keyContext['active_meds'] ?? null;
        if (is_array($meds) && count($meds) > 0) {
            $lines[] = '- Active medications: ' . implode('; ', array_map(
                static fn (mixed $m): string => is_string($m) ? $m : '',
                $meds,
            ));
        }

        $allergies = $keyContext['allergies'] ?? null;
        if (is_array($allergies) && count($allergies) > 0) {
            $rendered = [];
            foreach ($allergies as $allergy) {
                if (!is_array($allergy)) {
                    continue;
                }
                $name = isset($allergy['name']) && is_string($allergy['name']) ? $allergy['name'] : '';
                if ($name === '') {
                    continue;
                }
                $severity = isset($allergy['severity']) && is_string($allergy['severity'])
                    ? $allergy['severity']
                    : 'unknown';
                $rendered[] = $name . ' (' . $severity . ')';
            }
            if (count($rendered) > 0) {
                $lines[] = '- Allergies: ' . implode('; ', $rendered);
            }
        }

        $vitals = $keyContext['last_vitals'] ?? null;
        if (is_array($vitals)) {
            $bp = isset($vitals['bp']) && is_string($vitals['bp']) ? $vitals['bp'] : null;
            $date = isset($vitals['date']) && is_string($vitals['date']) ? $vitals['date'] : null;
            $trend = isset($vitals['trend_summary']) && is_string($vitals['trend_summary'])
                ? $vitals['trend_summary'] : null;
            $parts = [];
            if ($bp !== null && $bp !== '') {
                $parts[] = 'BP ' . $bp;
            }
            if ($date !== null && $date !== '') {
                $parts[] = 'on ' . $date;
            }
            if (count($parts) > 0) {
                $line = '- Last vitals: ' . implode(' ', $parts);
                if ($trend !== null && $trend !== '') {
                    $line .= ' — ' . $trend;
                }
                $lines[] = $line;
            }
        }

        $lastEncounter = $keyContext['last_encounter_date'] ?? null;
        if (is_string($lastEncounter) && $lastEncounter !== '') {
            $lines[] = '- Last encounter: ' . $lastEncounter;
        }

        return $lines;
    }
}
