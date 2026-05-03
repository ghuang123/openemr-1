<?php

/**
 * FakeSttService — deterministic STT used by tests and the CLI eval
 * harness. Returns a queued or fixed transcript regardless of audio
 * content. Audio bytes are NOT inspected and NOT retained.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

final class FakeSttService implements SttServiceInterface
{
    /** @var list<string> */
    private array $responseQueue = [];

    private bool $shouldThrow = false;

    private int $callCount = 0;

    public function __construct(
        private readonly string $fixedResponse = 'Hello doctor, I have been having chest pain since yesterday.',
    ) {}

    /**
     * @param list<string> $responses
     */
    public function queueResponses(array $responses): void
    {
        $this->responseQueue = $responses;
    }

    public function setShouldThrow(bool $shouldThrow): void
    {
        $this->shouldThrow = $shouldThrow;
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    public function transcribe(string $audioBytes, string $mimeType, string $language = 'en', string $vocabPrompt = ''): SttResult
    {
        if ($this->shouldThrow) {
            throw new SttException('FakeSttService: configured to throw');
        }

        $this->callCount++;

        $text = $this->responseQueue !== []
            ? array_shift($this->responseQueue)
            : $this->fixedResponse;

        return new SttResult(
            text: $text,
            modelId: 'fake-whisper-v1',
            latencyMs: 1.0,
            audioBytesIn: strlen($audioBytes),
        );
    }
}
