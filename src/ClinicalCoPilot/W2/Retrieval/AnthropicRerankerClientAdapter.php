<?php

/**
 * AnthropicRerankerClientAdapter — bridges AnthropicClient into the
 * RerankerLlmClient port used by HaikuReranker.
 *
 * HaikuReranker depends on the narrow RerankerLlmClient interface so isolated
 * tests can inject a fake without pulling in AnthropicClient's cURL machinery.
 * In production the AnthropicClient (Sonnet or Haiku, depending on the
 * injected model) satisfies the same contract; this adapter bridges the types
 * without modifying AnthropicClient (which is out of V8e scope).
 *
 * Configure with a Haiku model for the rerank path:
 *
 *   new AnthropicRerankerClientAdapter(
 *       new AnthropicClient($apiKey, $logger, 'claude-haiku-4-5', $baseUrl)
 *   )
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;

/**
 * Wraps AnthropicClient to satisfy RerankerLlmClient.
 *
 * Delegates every call directly; the adapter is intentionally thin — one
 * method, one delegating call — so the seam is obvious at review time.
 */
final class AnthropicRerankerClientAdapter implements RerankerLlmClient
{
    public function __construct(
        private readonly AnthropicClient $client,
    ) {}

    /**
     * @param list<array{role: string, content: string}>                           $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null $responseSchema
     * @throws CoPilotException
     */
    #[\Override]
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse
    {
        return $this->client->complete($messages, $responseSchema);
    }
}
