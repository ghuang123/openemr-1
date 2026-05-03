<?php

/**
 * ClarifyResponse — response DTO for a same-session clarification answer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Dto;

final readonly class ClarifyResponse
{
    /**
     * @param string        $answer                   Chart-grounded answer to the physician's question.
     * @param string        $verificationStatus       VerificationStatus::value string.
     * @param string|null   $suggestedPatientQuestion Suggested patient verification question, or null.
     * @param list<string>  $clinicianActions         Post-LLM clinician-facing chart-update prompts
     *                                                 sourced from validator violations on
     *                                                 clinical-knowledge-gap rules. Empty when the
     *                                                 LLM output passed all validator rules.
     * @param string        $promptVersion            Prompt registry version.
     * @param bool          $usedFallback             True when deterministic fallback was used.
     * @param array{score: int, label: string, rationale: string, definition_version: string, source: string} $confidenceSignal
     *        Deterministic confidence signal derived from verifier status, chart gaps,
     *        and fallback usage.
     * @param array{
     *   input_tokens: int,
     *   output_tokens: int,
     *   total_tokens: int,
     *   latency_ms: float,
     *   model_id: string,
     *   estimated_cost_usd: float|null,
     *   trace_id: string|null,
     *   trace_schema_version?: string,
     *   request_type?: string,
     *   copilot_request_id?: string,
     *   copilot_workflow_session_id?: string,
     *   parent_request_id?: string|null,
     *   turn_index?: int
     * } $traceMetadata
     */
    public function __construct(
        public string $answer,
        public string $verificationStatus,
        public ?string $suggestedPatientQuestion,
        public array $clinicianActions,
        public string $promptVersion,
        public bool $usedFallback,
        public array $confidenceSignal,
        public array $traceMetadata,
    ) {}

    /**
     * @return array{
     *     answer: string,
     *     verification_status: string,
     *     suggested_patient_question: string|null,
     *     clinician_actions: list<string>,
     *     prompt_version: string,
     *     used_fallback: bool,
     *     confidence_signal: array{score: int, label: string, rationale: string, definition_version: string, source: string},
     *     trace_metadata: array{
     *       input_tokens: int,
     *       output_tokens: int,
     *       total_tokens: int,
     *       latency_ms: float,
     *       model_id: string,
     *       estimated_cost_usd: float|null,
     *       trace_id: string|null,
     *       trace_schema_version?: string,
     *       request_type?: string,
     *       copilot_request_id?: string,
     *       copilot_workflow_session_id?: string,
     *       parent_request_id?: string|null,
     *       turn_index?: int
     *     }
     * }
     */
    public function toArray(): array
    {
        return [
            'answer'                    => $this->answer,
            'verification_status'       => $this->verificationStatus,
            'suggested_patient_question' => $this->suggestedPatientQuestion,
            'clinician_actions'         => $this->clinicianActions,
            'prompt_version'            => $this->promptVersion,
            'used_fallback'             => $this->usedFallback,
            'confidence_signal'         => $this->confidenceSignal,
            'trace_metadata'            => $this->traceMetadata,
        ];
    }
}
