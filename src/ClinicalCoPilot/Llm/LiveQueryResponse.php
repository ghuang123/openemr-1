<?php

/**
 * LiveQueryResponse — immutable result of a LiveVisitQuery tool-calling session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

final readonly class LiveQueryResponse
{
    /**
     * @param string        $answer                   Free-text answer to the physician question.
     * @param list<string>  $sourceDomains            Chart domains actually retrieved (e.g. ["get_medications", "get_allergies"]).
     * @param float         $confidence               0..1 confidence assigned by the service heuristic.
     * @param string|null   $suggestedPatientQuestion Optional follow-up question to ask the patient.
     * @param bool          $usedFallback             True when the LLM hit the iteration cap without a text answer.
     * @param string        $promptVersion            Prompt version string from PromptRegistry::getVersion().
     * @param int           $inputTokens              Accumulated input tokens across all tool-calling turns.
     * @param int           $outputTokens             Accumulated output tokens across all tool-calling turns.
     * @param string        $modelId                  Resolved model identifier.
     * @param float         $latencyMs                Total end-to-end latency in milliseconds.
     * @param float|null    $costUsd                  Estimated cost in USD; null if unknown.
     * @param string|null   $traceId                  Observability trace id, if available.
     */
    public function __construct(
        public string $answer,
        public array $sourceDomains,
        public float $confidence,
        public ?string $suggestedPatientQuestion,
        public bool $usedFallback,
        public string $promptVersion,
        public int $inputTokens,
        public int $outputTokens,
        public string $modelId,
        public float $latencyMs,
        public ?float $costUsd = null,
        public ?string $traceId = null,
    ) {}
}
