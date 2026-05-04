<?php

/**
 * LlmResponse — raw output returned by the LLM synthesis layer.
 *
 * This is a value object. It must pass through the PostGenerationValidator
 * before being surfaced to the UI. The controller must never bypass validation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

final readonly class LlmResponse
{
    /**
     * @param string     $text        Raw text output from the model.
     * @param int        $inputTokens Approximate input token count (for observability metadata).
     * @param int        $outputTokens Approximate output token count.
     * @param string     $modelId     Model identifier used (e.g. "claude-3-5-haiku-latest").
     * @param float      $latencyMs   End-to-end generation latency in milliseconds.
     * @param float|null $costUsd     Cost in USD computed deterministically from token counts ×
     *                                published per-model pricing (see AnthropicClient); null if unknown.
     */
    public function __construct(
        public string $text,
        public int $inputTokens,
        public int $outputTokens,
        public string $modelId,
        public float $latencyMs,
        public ?float $costUsd = null,
    ) {}
}
