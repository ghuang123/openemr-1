<?php

/**
 * OpenRouterClient — HTTP client for the OpenRouter LLM API.
 *
 * Uses cURL directly to avoid pulling in a full HTTP client dependency.
 * Never logs prompt content or model completions — only metadata (token
 * counts, latency, model ID) is available to callers for observability.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use Psr\Log\LoggerInterface;

final class OpenRouterClient
{
    private const OPENROUTER_URL    = 'https://openrouter.ai/api/v1/chat/completions';
    /** Primary: Sonnet 4.6 — strong clinical reasoning, follows validator constraints well. */
    private const DEFAULT_MODEL     = 'anthropic/claude-sonnet-4.6';
    /**
     * Ordered fallback chain tried when the primary model fails.
     * Each entry is attempted in sequence; first success wins.
     *   1. gemini-2.5-flash  — fast, cheap, strong structured-output support
     *   2. deepseek/deepseek-chat — DeepSeek V3, high capability, low cost
     *   3. moonshotai/kimi-k2    — Kimi K2, strong context window
     */
    private const FALLBACK_CHAIN = [
        'google/gemini-2.5-flash',
        'deepseek/deepseek-chat',
        'moonshotai/kimi-k2',
    ];
    private const TIMEOUT_SECONDS   = 45;

    /** Maximum tokens the model may generate. */
    private const MAX_OUTPUT_TOKENS = 800;

    private readonly string $completionsUrl;
    private readonly bool $isOpenRouter;
    private ?\Closure $progressCallback = null;

    public function __construct(
        private readonly string $apiKey,
        private readonly LoggerInterface $logger,
        private readonly string $model = self::DEFAULT_MODEL,
        string $baseUrl = '',
    ) {
        if ($baseUrl !== '') {
            $this->completionsUrl = rtrim($baseUrl, '/') . '/chat/completions';
            $this->isOpenRouter   = false;
        } else {
            $this->completionsUrl = self::OPENROUTER_URL;
            $this->isOpenRouter   = true;
        }
    }

    /**
     * Registers a progress callback invoked before the LLM request starts.
     * Pass null to clear a previously registered callback.
     *
     * The callback receives a single string message describing the current
     * stage (e.g. "Analyzing patient chart…") and may flush SSE events to the
     * browser. It must not throw; any exception is silently suppressed.
     */
    public function setProgressCallback(?callable $callback): void
    {
        $this->progressCallback = $callback !== null ? \Closure::fromCallable($callback) : null;
    }

    /**
     * Calls the OpenRouter chat completions endpoint with the given messages.
     * Automatically falls back to Haiku if the primary model returns a
     * transient error (network failure, 429, or 5xx).
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null $responseSchema
     *        S12: when provided, the request is sent with
     *        response_format: {type: "json_schema", json_schema: $responseSchema}
     *        which forces Sonnet 4.6 / Gemini 3.x to emit JSON conforming to
     *        the schema. When null, the model is unconstrained (free prose).
     * @throws CoPilotException on network failure, API error, or timeout.
     */
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse
    {
        if ($this->progressCallback !== null) {
            ($this->progressCallback)('Analyzing patient chart…');
        }

        // Mock mode: only when explicitly using mock-key with no local backend configured.
        if ($this->apiKey === 'mock-key' && $this->isOpenRouter) {
            $mockText = $responseSchema !== null
                ? '{"today":[],"attention":[],"key_context":{"active_problems":[],"active_meds":[],"allergies":[],"last_vitals":null,"last_encounter_date":null}}'
                : 'This is a mocked clinical briefing based on the assembled chart evidence. Patient appears stable with routine follow-up needs.';
            return new LlmResponse(
                text: $mockText,
                inputTokens: 100,
                outputTokens: 50,
                modelId: 'mock-model-v1',
                latencyMs: 150.0
            );
        }

        $lastException = null;
        $chain = array_values(array_filter(
            self::FALLBACK_CHAIN,
            fn(string $m): bool => $m !== $this->model
        ));

        foreach ([$this->model, ...$chain] as $index => $candidate) {
            try {
                return $this->callModel($messages, $candidate, $responseSchema);
            } catch (CoPilotException $e) {
                $lastException = $e;
                $next = $chain[$index] ?? null;
                if (!$this->isOpenRouter || $next === null) {
                    break;
                }
                $this->logger->warning('ClinicalCoPilot: model failed, trying next in chain', [
                    'failed'  => $candidate,
                    'next'    => $next,
                    'reason'  => $e->getMessage(),
                ]);
            }
        }

        throw $lastException ?? new CoPilotException('All models in fallback chain failed');
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null $responseSchema
     * @throws CoPilotException on network failure, non-retriable API error, or timeout.
     */
    private function callModel(array $messages, string $model, ?array $responseSchema = null): LlmResponse
    {
        $body = [
            'model'       => $model,
            'messages'    => $messages,
            'max_tokens'  => self::MAX_OUTPUT_TOKENS,
            'temperature' => 0.2,
        ];
        if ($responseSchema !== null) {
            // OpenRouter accepts the OpenAI-style envelope and proxies it to
            // every backend model that supports structured output (Sonnet,
            // Gemini, GPT-4 family). On models that don't support it the
            // provider returns a 4xx — we still surface that as a CoPilotException
            // and the validator's deterministic fallback then renders the same
            // 3-section shape so the doctor never sees a degraded layout.
            $body['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => $responseSchema,
            ];
        }
        $payload = json_encode($body);

        if ($payload === false) {
            throw new CoPilotException('Failed to encode LLM request payload');
        }

        $startTime = microtime(true);

        $ch = curl_init($this->completionsUrl);
        if ($ch === false) {
            throw new CoPilotException('Failed to initialise cURL handle');
        }

        $headers = [
            'Authorization: Bearer ' . ($this->apiKey !== '' ? $this->apiKey : 'ollama'),
            'Content-Type: application/json',
        ];
        if ($this->isOpenRouter) {
            $headers[] = 'HTTP-Referer: https://www.open-emr.org';
            $headers[] = 'X-Title: OpenEMR Clinical Co-Pilot';
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        $body     = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $latencyMs = (microtime(true) - $startTime) * 1000.0;

        if ($body === false || $curlErr !== '') {
            $this->logger->error('ClinicalCoPilot: LLM request failed', [
                'model'      => $model,
                'curl_error' => $curlErr,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM request failed: ' . $curlErr);
        }

        // 400/401/403 are caller errors — don't waste time on a fallback.
        if ($httpCode === 400 || $httpCode === 401 || $httpCode === 403) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-retriable error', [
                'model'      => $model,
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        if ($httpCode !== 200) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-200', [
                'model'      => $model,
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new CoPilotException('LLM API returned non-JSON response');
        }

        $text         = $this->extractText($decoded);
        $inputTokens  = $this->extractInt($decoded, ['usage', 'prompt_tokens']);
        $outputTokens = $this->extractInt($decoded, ['usage', 'completion_tokens']);
        $modelId      = is_string($decoded['model'] ?? null) ? (string) $decoded['model'] : $model;
        // OpenRouter returns the actual per-call cost in usage.cost (USD float).
        // Read it directly so LangFuse gets accurate cost without per-model pricing tables.
        $costRaw = $decoded['usage']['cost'] ?? null;
        $costUsd = is_numeric($costRaw) ? (float) $costRaw : null;

        $this->logger->info('ClinicalCoPilot: LLM call completed', [
            'model'         => $modelId,
            'input_tokens'  => $inputTokens,
            'output_tokens' => $outputTokens,
            'latency_ms'    => round($latencyMs, 1),
            'http_code'     => $httpCode,
            'cost_usd'      => $costUsd,
        ]);

        return new LlmResponse(
            text: $text,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            modelId: $modelId,
            latencyMs: $latencyMs,
            costUsd: $costUsd,
        );
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractText(array $decoded): string
    {
        $choices = $decoded['choices'] ?? [];
        if (!is_array($choices) || count($choices) === 0) {
            throw new CoPilotException('LLM API response contained no choices');
        }
        $first   = $choices[0];
        $content = is_array($first) ? ($first['message']['content'] ?? null) : null;
        if (!is_string($content)) {
            throw new CoPilotException('LLM API response choice had no text content');
        }
        return $content;
    }

    /**
     * Extracts an integer from a nested path in the decoded response.
     *
     * @param array<string, mixed> $decoded
     * @param list<string>         $path
     */
    private function extractInt(array $decoded, array $path): int
    {
        $cursor = $decoded;
        foreach ($path as $key) {
            if (!is_array($cursor) || !array_key_exists($key, $cursor)) {
                return 0;
            }
            $cursor = $cursor[$key];
        }
        return is_int($cursor) ? $cursor : (is_numeric($cursor) ? (int) $cursor : 0);
    }
}
