<?php

/**
 * FakeDocumentExtractorClient — deterministic stand-in for AnthropicClient
 * in W2 isolated tests. Matches the production interface contract.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\DocumentExtractorClient;
use OpenEMR\ClinicalCoPilot\Llm\ExtractFromDocumentResult;

final class FakeDocumentExtractorClient implements DocumentExtractorClient
{
    private int $callCount = 0;
    private ?string $lastFilePath = null;
    private ?string $lastDocumentBytes = null;

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $citations
     */
    public function __construct(
        private array $payload,
        private array $citations = [],
        private string $modelId = 'fake-sonnet-4-6',
        private bool $shouldThrow = false,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }

    public function setShouldThrow(bool $shouldThrow): void
    {
        $this->shouldThrow = $shouldThrow;
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    public function getLastFilePath(): ?string
    {
        return $this->lastFilePath;
    }

    public function getLastDocumentBytes(): ?string
    {
        return $this->lastDocumentBytes;
    }

    /**
     * @param array{name: string, strict: bool, schema: array<string, mixed>} $responseSchema
     */
    public function extractFromDocument(
        string $filePath,
        array $responseSchema,
        string $extractionPrompt,
        int $maxOutputTokens = 4096,
    ): ExtractFromDocumentResult {
        if ($this->shouldThrow) {
            throw new CoPilotException('FakeDocumentExtractorClient: configured to throw');
        }
        $this->callCount++;
        $this->lastFilePath = $filePath;
        $bytes = file_get_contents($filePath);
        $this->lastDocumentBytes = is_string($bytes) ? $bytes : null;

        return new ExtractFromDocumentResult(
            payload:      $this->payload,
            citations:    $this->citations,
            inputTokens:  500,
            outputTokens: 300,
            modelId:      $this->modelId,
            latencyMs:    42.0,
            costUsd:      0.0015,
        );
    }
}
