<?php

/**
 * FakeLlmClient — deterministic LLM client for use in tests.
 *
 * Replaces AnthropicClient in unit and integration tests. Responses are
 * configured at construction time, making test assertions deterministic.
 * Supports injection of violation strings to test the post-generation validator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\LiveQueryResponse;

final class FakeLlmClient
{
    private int $callCount = 0;

    /** @var list<string> */
    private array $responseQueue = [];

    private string $fixedResponse;

    private bool $shouldThrow;

    /** @var array<string, mixed>|null */
    private ?array $lastResponseSchema = null;

    public function __construct(
        string $fixedResponse = 'Medication: Lisinopril — current status unknown based on chart alone. Allergy: Penicillin — reaction not documented.',
        bool $shouldThrow = false,
    ) {
        $this->fixedResponse = $fixedResponse;
        $this->shouldThrow   = $shouldThrow;
    }

    /**
     * Queue a sequence of responses to return in order.
     * Once the queue is exhausted, falls back to $fixedResponse.
     *
     * @param list<string> $responses
     */
    public function queueResponses(array $responses): void
    {
        $this->responseQueue = $responses;
    }

    /**
     * Replace the fixed response (useful to inject violation strings for validator tests).
     */
    public function setFixedResponse(string $response): void
    {
        $this->fixedResponse = $response;
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed>|null $responseSchema
     * @throws CoPilotException when configured to throw.
     */
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse
    {
        if ($this->shouldThrow) {
            throw new CoPilotException('FakeLlmClient: configured to throw');
        }

        $this->callCount++;
        $this->lastResponseSchema = $responseSchema;

        $text = $this->responseQueue !== []
            ? array_shift($this->responseQueue)
            : $this->fixedResponse;

        return new LlmResponse(
            text: $text,
            inputTokens: 100,
            outputTokens: 50,
            modelId: 'fake-model-v1',
            latencyMs: 1.0,
        );
    }

    /**
     * Deterministic multi-turn stub — executes all provided tools once and
     * returns $fixedResponse as the answer.
     *
     * @param list<array{role: string, content: string|list<mixed>}> $messages
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>}> $tools
     * @param callable(string, array<string, mixed>): string $toolExecutor
     * @throws CoPilotException when configured to throw.
     */
    public function completeMultiTurn(
        array $messages,
        array $tools,
        callable $toolExecutor,
        int $maxIterations = 6,
    ): LiveQueryResponse {
        if ($this->shouldThrow) {
            throw new CoPilotException('FakeLlmClient: configured to throw');
        }

        $this->callCount++;

        $sourceDomains = [];
        foreach ($tools as $tool) {
            $name = $tool['name'];
            if ($name !== '') {
                $sourceDomains[] = $name;
                try {
                    ($toolExecutor)($name, []);
                } catch (\Throwable) {
                    // best-effort in test stubs
                }
            }
        }

        $answer = $this->responseQueue !== []
            ? array_shift($this->responseQueue)
            : $this->fixedResponse;

        return new LiveQueryResponse(
            answer: $answer,
            sourceDomains: $sourceDomains,
            confidence: 0.85,
            suggestedPatientQuestion: null,
            usedFallback: false,
            promptVersion: '1.0.0-fake',
            inputTokens: 100,
            outputTokens: 50,
            modelId: 'fake-model-v1',
            latencyMs: 1.0,
            costUsd: 0.0,
        );
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    public function resetCallCount(): void
    {
        $this->callCount = 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastResponseSchema(): ?array
    {
        return $this->lastResponseSchema;
    }
}
