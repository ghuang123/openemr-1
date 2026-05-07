<?php

/**
 * FakeRerankerLlmClient — deterministic stand-in for AnthropicClient.
 *
 * Used by HaikuRerankerTest and EvidenceRetrieverWorkerTest to avoid
 * pulling cURL into the isolated test process.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RerankerLlmClient;

final class FakeRerankerLlmClient implements RerankerLlmClient
{
    private int $callCount = 0;

    /** @var list<array{role: string, content: string}> */
    private array $lastMessages = [];

    /**
     * @param array<string, mixed>|null $structuredPayload Provide either this OR $rawText.
     * @param string|null               $rawText          Raw text to pretend the model emitted.
     */
    public function __construct(
        private ?array $structuredPayload = null,
        private ?string $rawText = null,
        private bool $shouldThrow = false,
    ) {
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    public function getLastMessages(): array
    {
        return $this->lastMessages;
    }

    /**
     * @param list<array{role: string, content: string}>                            $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null  $responseSchema
     */
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse
    {
        if ($this->shouldThrow) {
            throw new CoPilotException('FakeRerankerLlmClient: configured to throw');
        }
        $this->callCount++;
        $this->lastMessages = $messages;

        if ($this->rawText !== null) {
            $text = $this->rawText;
        } else {
            $payload = $this->structuredPayload ?? ['scores' => []];
            $encoded = json_encode($payload);
            if ($encoded === false) {
                throw new CoPilotException('FakeRerankerLlmClient: failed to encode payload');
            }
            $text = $encoded;
        }

        return new LlmResponse(
            text:         $text,
            inputTokens:  120,
            outputTokens: 60,
            modelId:      'fake-haiku-4-5',
            latencyMs:    250.0,
            costUsd:      0.0011,
        );
    }
}
