<?php

/**
 * AnthropicClient — HTTP client for the Anthropic Messages API.
 *
 * Uses cURL directly to avoid pulling in a full HTTP client dependency.
 * Never logs prompt content or model completions — only metadata (token
 * counts, latency, model ID) is available to callers for observability.
 *
 * Cost is calculated deterministically from token counts × published pricing
 * rather than relying on the upstream provider to return it.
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
use OpenEMR\ClinicalCoPilot\Llm\LiveQueryResponse;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use Psr\Log\LoggerInterface;

final class AnthropicClient
{
    private const ANTHROPIC_URL     = 'https://api.anthropic.com/v1/messages';
    private const ANTHROPIC_VERSION = '2023-06-01';

    /** Primary model — Anthropic native ID format. */
    private const DEFAULT_MODEL     = 'claude-sonnet-4-6';
    private const TIMEOUT_SECONDS   = 45;
    private const MAX_OUTPUT_TOKENS = 800;

    /** Pricing for claude-sonnet-4-6 (USD per 1M tokens, as of 2026-05). */
    private const INPUT_COST_PER_MTOK  = 3.0;
    private const OUTPUT_COST_PER_MTOK = 15.0;

    private readonly string $resolvedUrl;
    private readonly string $resolvedModel;
    private ?\Closure $progressCallback = null;

    public function __construct(
        private readonly string $apiKey,
        private readonly LoggerInterface $logger,
        string $model = '',
        string $baseUrl = '',
    ) {
        $this->resolvedUrl   = $baseUrl !== ''
            ? rtrim($baseUrl, '/') . '/messages'
            : self::ANTHROPIC_URL;

        // Normalize env-var model IDs that still carry a provider-routed
        // "anthropic/" prefix (e.g. "anthropic/claude-sonnet-4.6" →
        // "claude-sonnet-4-6") so legacy Railway variables keep working.
        $raw = $model !== '' ? $model : self::DEFAULT_MODEL;
        $raw = preg_replace('#^anthropic/#', '', $raw) ?? $raw;
        $raw = str_replace('.', '-', $raw);
        $this->resolvedModel = $raw;

        // Opus is cost-prohibitive — silently rewrite to Sonnet so a bad env var
        // never takes down the service.
        if (stripos($this->resolvedModel, 'opus') !== false) {
            $this->resolvedModel = self::DEFAULT_MODEL;
        }
    }

    /**
     * Registers a progress callback invoked before the LLM request starts.
     */
    public function setProgressCallback(?callable $callback): void
    {
        $this->progressCallback = $callback !== null ? \Closure::fromCallable($callback) : null;
    }

    /**
     * Calls the Anthropic Messages endpoint with the given messages.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null $responseSchema
     *        When provided, the request uses tool-forcing to obtain a JSON
     *        response conforming to the schema. The returned LlmResponse::$text
     *        is the JSON-encoded tool input (identical surface to the
     *        the prior json_schema mode).
     * @throws CoPilotException on network failure, API error, or timeout.
     */
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse
    {
        if ($this->progressCallback !== null) {
            ($this->progressCallback)('Analyzing patient chart…');
        }

        if ($this->apiKey === 'mock-key') {
            $mockText = $responseSchema !== null
                ? '{"today":[],"attention":[],"key_context":{"active_problems":[],"active_meds":[],"allergies":[],"last_vitals":null,"last_encounter_date":null}}'
                : 'This is a mocked clinical briefing based on the assembled chart evidence. Patient appears stable with routine follow-up needs.';
            return new LlmResponse(
                text: $mockText,
                inputTokens: 100,
                outputTokens: 50,
                modelId: 'mock-model-v1',
                latencyMs: 150.0,
                costUsd: 0.0,
            );
        }

        return $this->callModel($messages, $responseSchema);
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null $responseSchema
     * @throws CoPilotException
     */
    private function callModel(array $messages, ?array $responseSchema = null): LlmResponse
    {
        // Anthropic separates system instructions from the conversation
        // messages. Extract the first system-role entry (if any).
        $system          = '';
        $filteredMessages = [];
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system = $msg['content'];
            } else {
                $filteredMessages[] = $msg;
            }
        }

        $body = [
            'model'       => $this->resolvedModel,
            'max_tokens'  => self::MAX_OUTPUT_TOKENS,
            'temperature' => 0.2,
            'messages'    => $filteredMessages,
        ];
        if ($system !== '') {
            $body['system'] = $system;
        }

        if ($responseSchema !== null) {
            // Anthropic structured output: tool-forcing with the caller's
            // JSON Schema as the tool's input_schema. The model is required
            // to call the named tool, so its output is a tool_use block
            // whose "input" field is the structured response object.
            $toolName = $responseSchema['name'];
            $body['tools'] = [[
                'name'         => $toolName,
                'description'  => 'Return the structured briefing output.',
                'input_schema' => $responseSchema['schema'],
            ]];
            $body['tool_choice'] = ['type' => 'tool', 'name' => $toolName];
        }

        $payload = json_encode($body);
        if ($payload === false) {
            throw new CoPilotException('Failed to encode LLM request payload');
        }

        $startTime = microtime(true);

        $ch = curl_init($this->resolvedUrl);
        if ($ch === false) {
            throw new CoPilotException('Failed to initialise cURL handle');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => [
                'x-api-key: ' . $this->apiKey,
                'anthropic-version: ' . self::ANTHROPIC_VERSION,
                'Content-Type: application/json',
            ],
        ]);

        $rawBody  = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $latencyMs = (microtime(true) - $startTime) * 1000.0;

        if ($rawBody === false || $curlErr !== '') {
            $this->logger->error('ClinicalCoPilot: LLM request failed', [
                'model'      => $this->resolvedModel,
                'curl_error' => $curlErr,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM request failed: ' . $curlErr);
        }

        if ($httpCode === 400 || $httpCode === 401 || $httpCode === 403) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-retriable error', [
                'model'      => $this->resolvedModel,
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        if ($httpCode !== 200) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-200', [
                'model'      => $this->resolvedModel,
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string) $rawBody, true);
        if (!is_array($decoded)) {
            throw new CoPilotException('LLM API returned non-JSON response');
        }

        $text         = $this->extractText($decoded, $responseSchema !== null);
        $inputTokens  = $this->extractInt($decoded, ['usage', 'input_tokens']);
        $outputTokens = $this->extractInt($decoded, ['usage', 'output_tokens']);
        // Normalize the model ID returned by the API: strip provider prefix and
        // replace dots with dashes so the value matches what we sent in the
        // request (resolvedModel) and what Langfuse expects for cost inference.
        $rawModelId = is_string($decoded['model'] ?? null) ? (string) $decoded['model'] : $this->resolvedModel;
        $modelId    = str_replace('.', '-', preg_replace('#^anthropic/#', '', $rawModelId) ?? $rawModelId);

        // Deterministic cost from published token pricing — no provider round-trip needed.
        $costUsd = ($inputTokens * self::INPUT_COST_PER_MTOK + $outputTokens * self::OUTPUT_COST_PER_MTOK)
            / 1_000_000.0;

        $this->logger->info('ClinicalCoPilot: LLM call completed', [
            'model'         => $modelId,
            'input_tokens'  => $inputTokens,
            'output_tokens' => $outputTokens,
            'latency_ms'    => round($latencyMs, 1),
            'http_code'     => $httpCode,
            'cost_usd'      => round($costUsd, 6),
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
     * Multi-turn tool-calling loop for live chart queries.
     *
     * @param list<array{role: string, content: string|list<mixed>}> $messages
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>}> $tools
     * @param callable(string, array<string, mixed>): string $toolExecutor
     * @throws CoPilotException on network failure or API error.
     */
    public function completeMultiTurn(
        array $messages,
        array $tools,
        callable $toolExecutor,
        int $maxIterations = 6,
    ): LiveQueryResponse {
        if ($this->apiKey === 'mock-key') {
            return new LiveQueryResponse(
                answer: 'No matching information found in the chart (mock).',
                sourceDomains: [],
                confidence: 0.5,
                suggestedPatientQuestion: null,
                usedFallback: false,
                promptVersion: PromptRegistry::getVersion(),
                inputTokens: 100,
                outputTokens: 50,
                modelId: 'mock-model-v1',
                latencyMs: 1.0,
                costUsd: 0.0,
            );
        }

        $system       = '';
        $conversation = [];
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system = (string) $msg['content'];
            } else {
                $conversation[] = $msg;
            }
        }

        $totalInputTokens  = 0;
        $totalOutputTokens = 0;
        $modelId           = $this->resolvedModel;
        $sourceDomains     = [];
        $answer            = '';
        $usedFallback      = false;
        $iterationsUsed    = 0;
        $startTime         = microtime(true);

        for ($i = 0; $i < $maxIterations; $i++) {
            $iterationsUsed++;
            $body = [
                'model'      => $this->resolvedModel,
                'max_tokens' => self::MAX_OUTPUT_TOKENS,
                'temperature'=> 0.2,
                'messages'   => $conversation,
                'tools'      => $tools,
            ];
            if ($system !== '') {
                $body['system'] = $system;
            }

            $decoded = $this->rawHttpPost($body);

            $totalInputTokens  += $this->extractInt($decoded, ['usage', 'input_tokens']);
            $totalOutputTokens += $this->extractInt($decoded, ['usage', 'output_tokens']);

            $rawModelId = is_string($decoded['model'] ?? null) ? (string) $decoded['model'] : $this->resolvedModel;
            $modelId    = str_replace('.', '-', preg_replace('#^anthropic/#', '', $rawModelId) ?? $rawModelId);

            $stopReason = is_string($decoded['stop_reason'] ?? null) ? $decoded['stop_reason'] : '';
            $content    = is_array($decoded['content'] ?? null) ? $decoded['content'] : [];

            // Append the assistant turn to conversation before processing.
            $conversation[] = ['role' => 'assistant', 'content' => $content];

            if ($stopReason === 'end_turn' || $stopReason === 'stop_sequence') {
                foreach ($content as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'text') {
                        $answer = is_string($block['text'] ?? null) ? (string) $block['text'] : '';
                        break;
                    }
                }
                break;
            }

            if ($stopReason === 'tool_use') {
                $toolResultBlocks = [];
                foreach ($content as $block) {
                    if (!is_array($block) || ($block['type'] ?? '') !== 'tool_use') {
                        continue;
                    }
                    $toolName  = is_string($block['name'] ?? null) ? (string) $block['name'] : '';
                    $toolId    = is_string($block['id'] ?? null) ? (string) $block['id'] : '';
                    $toolInput = is_array($block['input'] ?? null) ? $block['input'] : [];

                    if ($toolName !== '' && !in_array($toolName, $sourceDomains, true)) {
                        $sourceDomains[] = $toolName;
                    }

                    try {
                        $result = ($toolExecutor)($toolName, $toolInput);
                    } catch (\Throwable $e) {
                        $result = json_encode(['error' => $e->getMessage()]) ?: '{"error":"unknown"}';
                    }

                    $toolResultBlocks[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $toolId,
                        'content'     => $result,
                    ];
                }
                $conversation[] = ['role' => 'user', 'content' => $toolResultBlocks];
                continue;
            }

            // Unexpected stop_reason — bail.
            break;
        }

        if ($answer === '') {
            $usedFallback = true;
            $answer = 'Unable to answer from the available chart data.';
        }

        $latencyMs = (microtime(true) - $startTime) * 1000.0;
        $costUsd   = ($totalInputTokens * self::INPUT_COST_PER_MTOK + $totalOutputTokens * self::OUTPUT_COST_PER_MTOK)
            / 1_000_000.0;

        $this->logger->info('ClinicalCoPilot: multi-turn LLM call completed', [
            'model'          => $modelId,
            'iterations'     => $iterationsUsed,
            'source_domains' => $sourceDomains,
            'input_tokens'   => $totalInputTokens,
            'output_tokens'  => $totalOutputTokens,
            'latency_ms'     => round($latencyMs, 1),
            'used_fallback'  => $usedFallback,
            'cost_usd'       => round($costUsd, 6),
        ]);

        return new LiveQueryResponse(
            answer: $answer,
            sourceDomains: $sourceDomains,
            confidence: $usedFallback ? 0.0 : (count($sourceDomains) > 0 ? 0.85 : 0.5),
            suggestedPatientQuestion: null,
            usedFallback: $usedFallback,
            promptVersion: PromptRegistry::getVersion(),
            inputTokens: $totalInputTokens,
            outputTokens: $totalOutputTokens,
            modelId: $modelId,
            latencyMs: $latencyMs,
            costUsd: $costUsd,
        );
    }

    /**
     * Executes a single HTTP POST to the Anthropic Messages endpoint.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws CoPilotException
     */
    private function rawHttpPost(array $body): array
    {
        $payload = json_encode($body);
        if ($payload === false) {
            throw new CoPilotException('Failed to encode LLM request payload');
        }

        $ch = curl_init($this->resolvedUrl);
        if ($ch === false) {
            throw new CoPilotException('Failed to initialise cURL handle');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => [
                'x-api-key: ' . $this->apiKey,
                'anthropic-version: ' . self::ANTHROPIC_VERSION,
                'Content-Type: application/json',
            ],
        ]);

        $rawBody  = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawBody === false || $curlErr !== '') {
            $this->logger->error('ClinicalCoPilot: LLM request failed', [
                'model'      => $this->resolvedModel,
                'curl_error' => $curlErr,
            ]);
            throw new CoPilotException('LLM request failed: ' . $curlErr);
        }

        if ($httpCode === 400 || $httpCode === 401 || $httpCode === 403) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-retriable error', [
                'model'     => $this->resolvedModel,
                'http_code' => $httpCode,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        if ($httpCode !== 200) {
            $this->logger->error('ClinicalCoPilot: LLM API returned non-200', [
                'model'     => $this->resolvedModel,
                'http_code' => $httpCode,
            ]);
            throw new CoPilotException('LLM API returned HTTP ' . $httpCode);
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string) $rawBody, true);
        if (!is_array($decoded)) {
            throw new CoPilotException('LLM API returned non-JSON response');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractText(array $decoded, bool $toolMode): string
    {
        $content = $decoded['content'] ?? [];
        if (!is_array($content) || count($content) === 0) {
            throw new CoPilotException('LLM API response contained no content blocks');
        }

        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            if ($toolMode && ($block['type'] ?? '') === 'tool_use') {
                $input = $block['input'] ?? null;
                if (!is_array($input)) {
                    throw new CoPilotException('Tool-use block had no input field');
                }
                $json = json_encode($input);
                if ($json === false) {
                    throw new CoPilotException('Failed to re-encode tool input as JSON');
                }
                return $json;
            }
            if (!$toolMode && ($block['type'] ?? '') === 'text') {
                $text = $block['text'] ?? null;
                if (!is_string($text)) {
                    throw new CoPilotException('Text block had no text field');
                }
                return $text;
            }
        }

        throw new CoPilotException('LLM API response had no matching content block (toolMode=' . ($toolMode ? 'true' : 'false') . ')');
    }

    /**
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
