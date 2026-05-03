<?php

/**
 * PostVisitSummaryPrompt — builds strict ProposalSet JSON prompts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\PostVisit\PromptTemplates;

final class PostVisitSummaryPrompt
{
    /**
     * @param array{
     *   chart_context?: string,
     *   briefing_suggested_questions?: list<string>,
     *   visit_transcript?: string,
     *   date_today?: string,
     *   accepted_insights?: list<array{kind: string, text: string, quote: string, review_status: string, edited_text: ?string}>,
     * } $context
     * @return list<array{role: string, content: string}>
     */
    public static function build(array $context): array
    {
        $today = is_string($context['date_today'] ?? null) && $context['date_today'] !== ''
            ? $context['date_today']
            : gmdate('Y-m-d');
        $chartContext = (string) ($context['chart_context'] ?? '');
        $transcript = (string) ($context['visit_transcript'] ?? '');
        $questions = $context['briefing_suggested_questions'] ?? [];
        $questionLines = [];
        if (is_array($questions)) {
            foreach ($questions as $question) {
                if (is_string($question) && trim($question) !== '') {
                    $questionLines[] = '- ' . trim($question);
                }
            }
        }
        if ($questionLines === []) {
            $questionLines[] = '- None available.';
        }

        $acceptedInsights = is_array($context['accepted_insights'] ?? null) ? $context['accepted_insights'] : [];
        $insightLines = [];
        foreach ($acceptedInsights as $ins) {
            $kind  = is_string($ins['kind'] ?? null) ? $ins['kind'] : '';
            $text  = is_string($ins['text'] ?? null) ? trim($ins['text']) : '';
            $quote = is_string($ins['quote'] ?? null) ? trim($ins['quote']) : '';
            $status = is_string($ins['review_status'] ?? null) ? $ins['review_status'] : 'accepted';
            $edited = is_string($ins['edited_text'] ?? null) && $ins['edited_text'] !== '' ? trim($ins['edited_text']) : null;
            if ($text === '') {
                continue;
            }
            $display = $edited !== null ? $edited : $text;
            $line = "- [{$kind}] {$display}";
            if ($quote !== '') {
                $line .= "\n  Evidence: \"{$quote}\"";
            }
            if ($status === 'edited') {
                $line .= " (doctor-edited)";
            }
            $insightLines[] = $line;
        }
        $insightSection = $insightLines !== [] ? implode("\n", $insightLines) : '- None.';

        $system = <<<'PROMPT'
You are the OpenEMR post-visit proposal generator.

Return a ProposalSet JSON object that strictly follows schema_version "1.0.0".

Allowed proposal categories: medication, problem, allergy, vital.
Allowed proposal operations: add, modify, discontinue.

Rules you MUST follow:
1. Return only valid JSON for ProposalSet. No prose.
2. Every proposal must include a non-empty evidence_quote copied from the visit transcript.
3. rationale must be <= 200 characters.
4. evidence_quote must be <= 300 characters.
5. summary_text must be <= 400 characters.
6. For medication/problem/allergy date fields, if unknown default begdate to today's date.
7. For vital proposals, fields may include only: bps, bpd, weight, temperature, pulse, measurement_at_utc.
8. ALWAYS extract proposals for any medication name, allergy, problem, or vital mentioned — even if the transcript is short or contains speech-to-text artifacts. Short clinical transcripts routinely contain the most important data. Only return proposals: [] when the transcript contains zero medical content (e.g., pure small talk, silence, or a test phrase with no clinical information).
9. Do not invent facts. Use only chart context and transcript evidence.
10. Insights in [DOCTOR-ACCEPTED IN-VISIT INSIGHTS] were validated by the doctor during the visit — treat them as high-confidence evidence when generating proposals.
11. review_status must be "pending"; doctor_edited_fields, doctor_review_at_utc, chart_write_status, chart_write_external_id, chart_write_error must be null.
12. STT transcripts contain errors (e.g., "terafine" = terbinafine, "be Venom" = bee venom). Interpret drug names and clinical terms charitably — use the most plausible medical interpretation and note the correction in rationale.

Output must be strict JSON only with no markdown, no code fences, and no extra text.
PROMPT;

        $user = "[CHART CONTEXT]\n"
            . $chartContext
            . "\n\n[BRIEFING SUGGESTED QUESTIONS]\n"
            . implode("\n", $questionLines)
            . "\n\n[DOCTOR-ACCEPTED IN-VISIT INSIGHTS]\n"
            . "The doctor confirmed these during the visit. Convert actionable ones into chart proposals.\n"
            . $insightSection
            . "\n\n[VISIT TRANSCRIPT]\n"
            . $transcript
            . "\n\n[TODAY DATE]\n"
            . $today
            . "\n\nReturn strict JSON only.";

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }
}
