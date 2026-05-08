<?php

/**
 * CapturingSynthesizerLlmClient - deterministic fake for synthesis prompt tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesizerLlmClient;

final class CapturingSynthesizerLlmClient implements SynthesizerLlmClient
{
    /** @var list<array{role: string, content: string}> */
    private array $lastMessages = [];

    public function __construct(
        private readonly string $responseText,
    ) {
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     */
    #[\Override]
    public function complete(array $messages): LlmResponse
    {
        $this->lastMessages = $messages;

        return new LlmResponse(
            text: $this->responseText,
            inputTokens: 100,
            outputTokens: 50,
            modelId: 'fake-sonnet',
            latencyMs: 1.0,
            costUsd: 0.001,
        );
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    public function lastMessages(): array
    {
        return $this->lastMessages;
    }
}
