<?php

/**
 * ExtractFromDocumentResult — raw output of {@see AnthropicClient::extractFromDocument}.
 *
 * Carries the schema-shaped tool_use input plus any character-offset citation
 * spans the Citations API attached. Pure value object; no business logic.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

final readonly class ExtractFromDocumentResult
{
    /**
     * @param array<string, mixed>           $payload    Tool-input payload (already JSON-decoded).
     * @param list<array<string, mixed>>     $citations  Anthropic Citations API spans (may be empty for image-only extractions).
     * @param int                            $inputTokens
     * @param int                            $outputTokens
     * @param string                         $modelId
     * @param float                          $latencyMs
     * @param float                          $costUsd
     */
    public function __construct(
        public array $payload,
        public array $citations,
        public int $inputTokens,
        public int $outputTokens,
        public string $modelId,
        public float $latencyMs,
        public float $costUsd,
    ) {}
}
