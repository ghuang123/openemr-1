<?php

/**
 * InsightGenerator — turns transcript-so-far + chart context into a small
 * set of in-visit insight cards. Each card is persisted as a
 * `copilot_transcript_event` row with `event_type='insight_generated'`,
 * with a paired `copilot_insight_review` row in 'pending' status.
 *
 * The LLM prompt is intentionally narrow: 3-5 cards max, each <=200 chars,
 * each tagged with a `kind` from a closed set, and grounded in either a
 * transcript line or chart fact. The validator in this class drops any
 * card that fails the schema — it never blocks the recording loop.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Log\LoggerInterface;

final class InsightGenerator
{
    /** Closed-set classification used by the prompt — insights are chart triggers only. */
    public const ALLOWED_KINDS = [
        'chart_update',  // a fact worth recording in the chart (only supported kind)
    ];

    /** Valid chart_target categories. */
    public const ALLOWED_CHART_TARGET_CATEGORIES = [
        'problem',
        'medication',
        'allergy',
        'note',
    ];

    private const MAX_TEXT_CHARS    = 200;
    private const MAX_QUOTE_CHARS   = 280;
    private const MAX_INSIGHTS      = 5;

    public function __construct(
        private readonly AnthropicClient|FakeLlmClient $llmClient,
        private readonly LoggerInterface $logger,
        private readonly ObservabilityServiceInterface $observability = new NullObservabilityService(),
    ) {
    }

    /**
     * @param string $transcriptSoFar  concatenated final transcript chunks
     * @param string $chartContextJson  pre-rendered chart-context JSON blob
     *                                  (already token-budgeted upstream)
     * @return list<array{kind: string, text: string, quote: string, confidence: float, chart_target: array<string, mixed>}>
     */
    public function generate(
        string $transcriptSoFar,
        string $chartContextJson,
        string $sessionId = '',
        string $workflowSessionId = '',
        int $userId = 0,
    ): array {
        $transcriptSoFar = trim($transcriptSoFar);
        if ($transcriptSoFar === '') {
            return [];
        }

        $messages = [
            [
                'role'    => 'system',
                'content' => $this->systemPrompt(),
            ],
            [
                'role'    => 'user',
                'content' => $this->buildUserPrompt($transcriptSoFar, $chartContextJson),
            ],
        ];

        $spanInit = [
            'openemr.copilot.request_type' => 'insight_generation',
            'gen_ai.system'                => 'anthropic',
            'gen_ai.operation.name'        => 'chat',
        ];
        if ($sessionId !== '') {
            $spanInit['openemr.copilot.session_id'] = $sessionId;
        }
        if ($workflowSessionId !== '') {
            $spanInit['openemr.copilot.workflow_session_id'] = $workflowSessionId;
            $spanInit['langfuse.session.id'] = $workflowSessionId;
        } elseif ($sessionId !== '') {
            $spanInit['langfuse.session.id'] = $sessionId;
        }
        if ($userId > 0) {
            $spanInit['langfuse.user.id'] = (string) $userId;
        }

        $insights = [];
        try {
            /** @var list<array{kind: string, text: string, quote: string, confidence: float, chart_target: array<string, mixed>}> $tracedInsights */
            $tracedInsights = $this->observability->trace(
                'clinical_copilot.voice_scribe.insight',
                function () use ($messages): array {
                    $resp = $this->llmClient->complete($messages, $this->responseSchema());
                    // Set gen_ai.* token/model attributes on THIS span so Langfuse
                    // classifies it as a GENERATION and infers cost correctly.
                    // Must be inside the callback — the span is closed when trace() returns.
                    $costUsd = $resp->costUsd ?? 0.0;
                    $langfuseModel = preg_replace('/-\d{8}$/', '', str_replace('.', '-', $resp->modelId))
                        ?? str_replace('.', '-', $resp->modelId);
                    $parsed = $this->parseAndValidate($resp);
                    // insight_count is set here (inside the trace) so the span is still
                    // open. Setting it after trace() returns would silently no-op because
                    // Span::getCurrent() would point at the outer/invalid span.
                    $attrs = [
                        'gen_ai.request.model'           => $langfuseModel,
                        'gen_ai.response.model'          => $langfuseModel,
                        'gen_ai.usage.input_tokens'      => $resp->inputTokens,
                        'gen_ai.usage.output_tokens'     => $resp->outputTokens,
                        'gen_ai.usage.prompt_tokens'     => $resp->inputTokens,
                        'gen_ai.usage.completion_tokens' => $resp->outputTokens,
                        'gen_ai.usage.total_tokens'      => $resp->inputTokens + $resp->outputTokens,
                        'openemr.copilot.estimated_cost_usd' => $costUsd,
                        'openemr.copilot.input_tokens'   => $resp->inputTokens,
                        'openemr.copilot.output_tokens'  => $resp->outputTokens,
                        // gen_ai.usage.cost is the confirmed Langfuse OTel attribute for
                        // direct cost injection (issue #11030). Bypasses model registry.
                        'gen_ai.usage.cost'                      => $costUsd,
                        'openemr.copilot.insight.generated_count' => count($parsed),
                    ];
                    if ((string) getenv('COPILOT_LANGFUSE_LOG_PROMPTS') === '1') {
                        // Transcript window is the user message; chart context is included there too.
                        $attrs['langfuse.observation.input']  = $messages[1]['content'];
                        $attrs['langfuse.observation.output'] = $resp->text;
                    }
                    $this->observability->setCurrentSpanAttributes($attrs);
                    $this->observability->emitGeneration(
                        'clinical_copilot.voice_scribe.insight.llm',
                        $langfuseModel,
                        $resp->inputTokens,
                        $resp->outputTokens,
                        $resp->latencyMs,
                        $costUsd,
                    );
                    return $parsed;
                },
                $spanInit,
                0,
            );
            $insights = $tracedInsights;
        } catch (\Throwable $e) {
            $this->logger->warning('InsightGenerator: LLM call failed', ['exception' => $e]);
        }
        return $insights;
    }

    private function systemPrompt(): string
    {
        return <<<PROMPT
You are a real-time clinical scribe assistant supporting a doctor during
an active patient visit. Read the transcript-so-far and the patient's
chart context, then surface up to {$this->maxInsightsLabel()} chart entries that should be
created based on what was discussed RIGHT NOW.

Only surface insights that have a direct chart entry to create.
Each insight MUST include a chart_target with a category and fields.title.

Output requirements (strict — non-conforming output will be discarded):

- Return ONLY a JSON object: {"insights": [...]}.
- Each insight is an object with keys:
    "kind"         (string, must be: "chart_update")
    "text"         (string, <= 200 chars, the actionable insight for the doctor)
    "quote"        (string, <= 280 chars, a SHORT verbatim quote from the transcript that grounds the insight)
    "confidence"   (number between 0 and 1)
    "chart_target" (object with "category", "operation", and "fields"):
        For problem:    {"category": "problem",    "operation": "add", "fields": {"title": "<problem name>",  "begdate": "<YYYY-MM-DD>"}}
        For medication: {"category": "medication", "operation": "add", "fields": {"title": "<drug name>",     "begdate": "<YYYY-MM-DD>"}}
        For allergy:    {"category": "allergy",    "operation": "add", "fields": {"title": "<allergen>",      "reaction": "<reaction if mentioned>"}}
        For note:       {"category": "note",       "operation": "add", "fields": {"title": "Visit Note",      "body": "<the clinical observation>"}}
- No markdown, no prose, no commentary outside the JSON object.
- If nothing chartable was discussed, return {"insights": []}.

Hard rules:
- NEVER invent symptoms, medications, or chart facts.
- NEVER recommend a specific drug, dose, or imaging order — defer to the doctor.
- NEVER recommend imaging.
- Every insight must have a chart_target with a valid category (problem, medication, allergy, or note).
- The transcript may contain speech-to-text errors (e.g., "terafine" = terbinafine, "be Venom" = bee venom). Interpret drug names and clinical terms charitably — use the most plausible medical interpretation. Even short or garbled transcripts should produce insights when clinical content is present.
PROMPT;
    }

    /**
     * @return array{name: string, strict: bool, schema: array<string, mixed>}
     */
    private function responseSchema(): array
    {
        return [
            'name'   => 'record_in_visit_insights',
            'strict' => true,
            'schema' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['insights'],
                'properties'           => [
                    'insights' => [
                        'type'     => 'array',
                        'maxItems' => self::MAX_INSIGHTS,
                        'items'    => [
                            'type'                 => 'object',
                            'additionalProperties' => false,
                            'required'             => ['kind', 'text', 'quote', 'confidence', 'chart_target'],
                            'properties'           => [
                                'kind' => [
                                    'type' => 'string',
                                    'enum' => self::ALLOWED_KINDS,
                                ],
                                'text' => [
                                    'type'      => 'string',
                                    'maxLength' => self::MAX_TEXT_CHARS,
                                ],
                                'quote' => [
                                    'type'      => 'string',
                                    'maxLength' => self::MAX_QUOTE_CHARS,
                                ],
                                'confidence' => [
                                    'type'    => 'number',
                                    'minimum' => 0,
                                    'maximum' => 1,
                                ],
                                'chart_target' => [
                                    'type'                 => 'object',
                                    'additionalProperties' => false,
                                    'required'             => ['category', 'operation', 'fields'],
                                    'properties'           => [
                                        'category' => [
                                            'type' => 'string',
                                            'enum' => self::ALLOWED_CHART_TARGET_CATEGORIES,
                                        ],
                                        'operation' => [
                                            'type' => 'string',
                                            'enum' => ['add'],
                                        ],
                                        'fields' => [
                                            'type'                 => 'object',
                                            'additionalProperties' => true,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function buildUserPrompt(string $transcript, string $chartContextJson): string
    {
        $transcript = mb_substr($transcript, max(0, mb_strlen($transcript) - 4000));
        // Keep the chart context lean — InsightGenerator is called on a tight
        // loop, so we only include the first ~6KB of the pre-rendered chart
        // JSON. The full chart goes through the briefing/clarify path.
        $chart = mb_substr($chartContextJson, 0, 6000);

        return "TRANSCRIPT_SO_FAR:\n" . $transcript . "\n\nCHART_CONTEXT_JSON:\n" . $chart;
    }

    /**
     * @return list<array{kind: string, text: string, quote: string, confidence: float, chart_target: array<string, mixed>}>
     */
    private function parseAndValidate(LlmResponse $response): array
    {
        $raw = trim($response->text);
        // Strip a leading ```json fence and trailing ``` if the model added one.
        if (str_starts_with($raw, '```')) {
            $raw = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $raw) ?? $raw;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_array($decoded['insights'] ?? null)) {
            $this->logger->info('InsightGenerator: LLM output not parseable as insight set');
            return [];
        }

        $out = [];
        foreach ($decoded['insights'] as $entry) {
            $normalized = $this->normalizeOne($entry);
            if ($normalized !== null) {
                $out[] = $normalized;
                if (count($out) >= self::MAX_INSIGHTS) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param mixed $entry
     * @return array{kind: string, text: string, quote: string, confidence: float, chart_target: array<string, mixed>}|null
     */
    private function normalizeOne(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        $kind = is_string($entry['kind'] ?? null) ? $entry['kind'] : null;
        if ($kind === null || !in_array($kind, self::ALLOWED_KINDS, true)) {
            return null;
        }

        $text = is_string($entry['text'] ?? null) ? trim($entry['text']) : '';
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT_CHARS) {
            return null;
        }

        $quote = is_string($entry['quote'] ?? null) ? trim($entry['quote']) : '';
        if ($quote === '' || mb_strlen($quote) > self::MAX_QUOTE_CHARS) {
            return null;
        }

        $confidence = match (true) {
            is_int($entry['confidence'] ?? null), is_float($entry['confidence'] ?? null)
                => (float) $entry['confidence'],
            default => 0.5,
        };
        $confidence = max(0.0, min(1.0, $confidence));

        // chart_target is required: must be an array with a valid category string.
        $chartTarget = $entry['chart_target'] ?? null;
        if (!is_array($chartTarget)) {
            return null;
        }
        $category = is_string($chartTarget['category'] ?? null) ? $chartTarget['category'] : null;
        if ($category === null || !in_array($category, self::ALLOWED_CHART_TARGET_CATEGORIES, true)) {
            return null;
        }

        // Normalise chart_target fields to a clean array.
        /** @var array<string, mixed> $fields */
        $fields = is_array($chartTarget['fields'] ?? null) ? $chartTarget['fields'] : [];
        $normalizedTarget = [
            'category'  => $category,
            'operation' => is_string($chartTarget['operation'] ?? null) ? $chartTarget['operation'] : 'add',
            'fields'    => $fields,
        ];

        return [
            'kind'         => $kind,
            'text'         => $text,
            'quote'        => $quote,
            'confidence'   => $confidence,
            'chart_target' => $normalizedTarget,
        ];
    }

    private function maxInsightsLabel(): string
    {
        return (string) self::MAX_INSIGHTS;
    }
}
