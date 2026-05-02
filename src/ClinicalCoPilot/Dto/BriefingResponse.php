<?php

/**
 * BriefingResponse — response DTO for a pre-visit briefing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Dto;

final readonly class BriefingResponse
{
    /**
     * @param string        $briefing                 The verified briefing text shown to the physician.
     * @param string        $verificationStatus       VerificationStatus::value string.
     * @param list<string>  $suggestedPatientQuestions Pre-LLM patient-facing questions sourced from
     *                                                 the verifier's claim flags.
     * @param list<string>  $clinicianActions         Post-LLM clinician-facing chart-update prompts
     *                                                 sourced from validator violations on
     *                                                 clinical-knowledge-gap rules. Empty when the
     *                                                 LLM output passed all validator rules.
     * @param string        $promptVersion            Prompt registry version for traceability.
     * @param bool          $usedFallback             True if the LLM output failed validation and
     *                                                 the deterministic fallback was used instead.
     * @param string        $generatedAtUtc           RFC3339 UTC timestamp indicating when this
     *                                                 briefing was produced (or retrieved from cache).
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
     *   turn_index?: int,
     *   cached?: bool,
     *   cache_source_trace_id?: string|null
     * } $traceMetadata
     *        Metadata-only trace (no PHI, no chart content, no prompt or completion text).
     */
    public function __construct(
        public string $briefing,
        public string $verificationStatus,
        public array $suggestedPatientQuestions,
        public array $clinicianActions,
        public string $promptVersion,
        public bool $usedFallback,
        public string $generatedAtUtc,
        public array $confidenceSignal,
        public array $traceMetadata,
    ) {}

    /**
     * @return array{
     *     briefing: string,
     *     verification_status: string,
     *     suggested_patient_questions: list<string>,
     *     clinician_actions: list<string>,
     *     prompt_version: string,
     *     used_fallback: bool,
     *     generated_at_utc: string,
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
     *       turn_index?: int,
     *       cached?: bool,
     *       cache_source_trace_id?: string|null
     *     }
     * }
     */
    public function toArray(): array
    {
        return [
            'briefing'                    => $this->briefing,
            'verification_status'         => $this->verificationStatus,
            'suggested_patient_questions' => $this->suggestedPatientQuestions,
            'clinician_actions'           => $this->clinicianActions,
            'prompt_version'              => $this->promptVersion,
            'used_fallback'               => $this->usedFallback,
            'generated_at_utc'            => $this->generatedAtUtc,
            'confidence_signal'           => $this->confidenceSignal,
            'trace_metadata'              => $this->traceMetadata,
        ];
    }
}
