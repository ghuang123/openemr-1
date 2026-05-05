<?php

/**
 * RerankerLlmClient — narrow LLM seam used by HaikuReranker.
 *
 * The production `OpenEMR\ClinicalCoPilot\Llm\AnthropicClient::complete()`
 * method already matches this signature; injecting an `AnthropicClient`
 * configured with `model='claude-haiku-4-5'` satisfies the contract for
 * production code.
 *
 * The interface exists so isolated tests can swap in a fake client without
 * pulling AnthropicClient's cURL machinery into the test process.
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
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;

interface RerankerLlmClient
{
    /**
     * @param list<array{role: string, content: string}>                              $messages
     * @param array{name: string, strict: bool, schema: array<string, mixed>}|null    $responseSchema
     * @throws CoPilotException
     */
    public function complete(array $messages, ?array $responseSchema = null): LlmResponse;
}
