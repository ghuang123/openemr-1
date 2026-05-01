<?php

/**
 * FakeLlmClient — deterministic LLM client for use in tests.
 *
 * Replaces OpenRouterClient in unit and integration tests. Responses are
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

final class FakeLlmClient
{
    private int $callCount = 0;

    /** @var list<string> */
    private array $responseQueue = [];

    private ?string $fixedResponse;

    private bool $shouldThrow;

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
     * @throws CoPilotException when configured to throw.
     */
    public function complete(array $messages): LlmResponse
    {
        if ($this->shouldThrow) {
            throw new CoPilotException('FakeLlmClient: configured to throw');
        }

        $this->callCount++;

        $text = !empty($this->responseQueue)
            ? array_shift($this->responseQueue)
            : ($this->fixedResponse ?? '');

        return new LlmResponse(
            text: $text,
            inputTokens: 100,
            outputTokens: 50,
            modelId: 'fake-model-v1',
            latencyMs: 1.0,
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
}
