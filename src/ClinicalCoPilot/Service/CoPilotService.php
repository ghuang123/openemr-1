<?php

/**
 * CoPilotService — orchestrates the full pre-visit briefing and clarification flow.
 *
 * This is the single entry point for all co-pilot backend logic. It enforces the
 * architecture-mandated sequence:
 *   session validation → evidence assembly → verification → LLM synthesis
 *   → post-generation validation → response DTO
 *
 * Every call either succeeds with a verified response or fails with an explicit
 * typed exception. There are no silent partial states.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Service;

use OpenEMR\ClinicalCoPilot\Cache\BriefingCache;
use OpenEMR\ClinicalCoPilot\Dto\BriefingResponse;
use OpenEMR\ClinicalCoPilot\Dto\ClarifyResponse;
use OpenEMR\ClinicalCoPilot\Dto\SessionResponse;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SemConv\TraceAttributes;
use OpenTelemetry\SemConv\TraceAttributeValues;
use Psr\Log\LoggerInterface;

final class CoPilotService
{
    private const AGENT_NAME = 'clinical_copilot';
    private const AGENT_DESCRIPTION = 'OpenEMR physician pre-visit briefing and clarification assistant';
    private const LLM_PROVIDER_NAME = 'openrouter';

    private static function semConvAttr(string $name, string $fallback): string
    {
        if (class_exists(TraceAttributes::class) && defined(TraceAttributes::class . '::' . $name)) {
            /** @var string $value */
            $value = constant(TraceAttributes::class . '::' . $name);
            return $value;
        }
        return $fallback;
    }

    private static function semConvValue(string $name, string $fallback): string
    {
        if (class_exists(TraceAttributeValues::class) && defined(TraceAttributeValues::class . '::' . $name)) {
            /** @var string $value */
            $value = constant(TraceAttributeValues::class . '::' . $name);
            return $value;
        }
        return $fallback;
    }

    private static function spanKind(string $name): int
    {
        if (class_exists(SpanKind::class) && defined(SpanKind::class . '::' . $name)) {
            /** @var int $value */
            $value = constant(SpanKind::class . '::' . $name);
            return $value;
        }
        return 0;
    }

    public function __construct(
        private readonly CoPilotSessionManager  $sessionManager,
        private readonly EvidenceAssembler       $evidenceAssembler,
        private readonly VerificationLayer       $verificationLayer,
        private readonly OpenRouterClient        $llmClient,
        private readonly PostGenerationValidator $validator,
        private readonly LoggerInterface         $logger,
        private readonly ObservabilityServiceInterface $observability,
        private readonly ?BriefingCache          $cache = null,
    ) {}

    /**
     * Issues a short-lived co-pilot session token bound to the given user and patient.
     * Caller must have already verified the OpenEMR user session (controller responsibility).
     */
    public function issueSession(int $userId, int $pid): SessionResponse
    {
        return $this->observability->trace(
            'clinical_copilot.session.issue',
            function () use ($userId, $pid): SessionResponse {
                $session = $this->sessionManager->issue($userId, $pid);

                return new SessionResponse(
                    token: $session->token,
                    pid: $session->pid,
                    expiresAt: $session->expiresAt->format(\DateTimeInterface::ATOM),
                );
            },
            [
                'openemr.copilot.request_type' => 'session',
                self::semConvAttr('GEN_AI_AGENT_NAME', 'gen_ai.agent.name') => self::AGENT_NAME,
                self::semConvAttr('GEN_AI_AGENT_DESCRIPTION', 'gen_ai.agent.description') => self::AGENT_DESCRIPTION,
            ],
            self::spanKind('KIND_INTERNAL'),
        );
    }

    /**
     * Generates a pre-visit briefing for the given patient.
     *
     * Flow: validate token → assemble evidence → verify → synthesise → validate output
     *
     * @throws \OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException on bad token.
     * @throws CoPilotException on LLM or assembly failure.
     */
    public function getBriefing(string $token, int $userId, int $pid): BriefingResponse
    {
        return $this->observability->trace(
            'clinical_copilot.briefing',
            function () use ($token, $userId, $pid): BriefingResponse {
                $this->observability->trace(
                    'clinical_copilot.session.validate',
                    fn() => $this->sessionManager->validate($token, $userId, $pid),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $evidence = $this->observability->trace(
                    'clinical_copilot.evidence.assemble',
                    fn() => $this->evidenceAssembler->assembleForPatient($pid),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $bundle = $this->observability->trace(
                    'clinical_copilot.verification.run',
                    fn() => $this->verificationLayer->verify($evidence),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $suggestedQuestions = $bundle->suggestedPatientQuestions();
                $this->observability->setCurrentSpanAttributes([
                    'openemr.copilot.verification_status' => $bundle->status->value,
                    'openemr.copilot.flag_count' => count($bundle->flags),
                    'openemr.copilot.suggested_question_count' => count($suggestedQuestions),
                ]);

                if ($bundle->status === VerificationStatus::CannotAnswer) {
                    $this->observability->addEvent('clinical_copilot.verification_blocked', [
                        'openemr.copilot.verification_status' => $bundle->status->value,
                    ]);

                    throw new VerificationBlockedException(
                        status: $bundle->status,
                        message: 'Evidence too thin to produce a safe pre-visit briefing',
                    );
                }

                // Cache check — skip LLM entirely when chart data is unchanged.
                $evidenceHash  = $evidence->evidenceHash();
                $promptVersion = PromptRegistry::getVersion();
                if ($this->cache !== null) {
                    $cached = $this->cache->get($pid, $evidenceHash, $promptVersion);
                    if ($cached !== null) {
                        $this->logger->info('ClinicalCoPilot: briefing served from cache', [
                            'pid'            => $pid,
                            'evidence_hash'  => substr($evidenceHash, 0, 8),
                            'prompt_version' => $promptVersion,
                        ]);
                        $this->observability->setCurrentSpanAttributes([
                            'openemr.copilot.cache_hit' => true,
                        ]);
                        $cachedUsedFallback = (bool) ($cached['used_fallback'] ?? false);
                        $cachedActions = is_array($cached['clinician_actions'] ?? null)
                            ? array_values(array_filter(
                                $cached['clinician_actions'],
                                static fn (mixed $a): bool => is_string($a) && $a !== '',
                            ))
                            : [];
                        $confidenceSignal = $this->normalizeConfidenceSignal(
                            $cached['confidence_signal'] ?? null,
                            $this->buildConfidenceSignal(
                                $bundle->status,
                                $bundle->flags,
                                $cachedUsedFallback,
                                count($cachedActions),
                            ),
                        );

                        return new BriefingResponse(
                            briefing: is_string($cached['briefing'] ?? null) ? $cached['briefing'] : '',
                            verificationStatus: is_string($cached['verification_status'] ?? null)
                                ? $cached['verification_status'] : $bundle->status->value,
                            suggestedPatientQuestions: is_array($cached['suggested_patient_questions'] ?? null)
                                ? $cached['suggested_patient_questions'] : $suggestedQuestions,
                            clinicianActions: $cachedActions,
                            promptVersion: $promptVersion,
                            usedFallback: $cachedUsedFallback,
                            generatedAtUtc: is_string($cached['generated_at_utc'] ?? null)
                                ? $cached['generated_at_utc'] : gmdate('c'),
                            confidenceSignal: $confidenceSignal,
                            traceMetadata: array_merge(
                                is_array($cached['trace_metadata'] ?? null) ? $cached['trace_metadata'] : [],
                                ['cached' => true],
                            ),
                        );
                    }
                }

                $chartBlock = PromptRegistry::buildChartDataBlock($bundle);
                $messages   = [
                    ['role' => 'system', 'content' => PromptRegistry::buildBriefingSystemPrompt()],
                    ['role' => 'user', 'content' => $chartBlock],
                ];

                $llmResponse = $this->observability->trace(
                    'clinical_copilot.llm.complete',
                    fn() => $this->llmClient->complete($messages),
                    [
                        'openemr.copilot.request_type' => 'briefing',
                        'gen_ai.system' => self::LLM_PROVIDER_NAME,
                        self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_CHAT', 'chat'),
                    ],
                    self::spanKind('KIND_CLIENT'),
                );

                $violations = $this->observability->trace(
                    'clinical_copilot.validation.post_generation',
                    fn() => $this->validator->validate($llmResponse->text, $bundle),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $usedFallback = count($violations) > 0;
                $briefingText = $usedFallback
                    ? $this->observability->trace(
                        'clinical_copilot.fallback.build',
                        fn() => $this->validator->buildSafeFallback($bundle),
                        ['openemr.copilot.request_type' => 'briefing'],
                        self::spanKind('KIND_INTERNAL'),
                    )
                    : $llmResponse->text;
                $clinicianActions = $this->extractClinicianActions($violations);

                if ($usedFallback) {
                    $this->logger->warning('ClinicalCoPilot: using deterministic fallback for briefing', [
                        'pid'                    => $pid,
                        'violation_count'        => count($violations),
                        'clinician_action_count' => count($clinicianActions),
                    ]);
                    $this->observability->addEvent('clinical_copilot.fallback_used', [
                        'openemr.copilot.violation_count'        => count($violations),
                        'openemr.copilot.clinician_action_count' => count($clinicianActions),
                    ]);
                }

                $traceId = $this->observability->currentTraceId();
                $confidenceSignal = $this->buildConfidenceSignal(
                    $bundle->status,
                    $bundle->flags,
                    $usedFallback,
                    count($clinicianActions),
                );

                $this->observability->setCurrentSpanAttributes([
                    'openemr.copilot.cache_hit' => false,
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.llm_called' => true,
                    self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_USAGE_INPUT_TOKENS', 'gen_ai.usage.input_tokens') => $llmResponse->inputTokens,
                    self::semConvAttr('GEN_AI_USAGE_OUTPUT_TOKENS', 'gen_ai.usage.output_tokens') => $llmResponse->outputTokens,
                    self::semConvAttr('GEN_AI_USAGE_PROMPT_TOKENS', 'gen_ai.usage.prompt_tokens') => $llmResponse->inputTokens,
                    self::semConvAttr('GEN_AI_USAGE_COMPLETION_TOKENS', 'gen_ai.usage.completion_tokens') => $llmResponse->outputTokens,
                    self::semConvAttr('GEN_AI_USAGE_TOTAL_TOKENS', 'gen_ai.usage.total_tokens') => $llmResponse->inputTokens + $llmResponse->outputTokens,
                    'openemr.copilot.usage_details' => 'input=' . $llmResponse->inputTokens
                        . ',output=' . $llmResponse->outputTokens
                        . ',total=' . ($llmResponse->inputTokens + $llmResponse->outputTokens),
                    'openemr.copilot.generation_type' => 'chat_completion',
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                ]);

                $this->logTrace(
                    'briefing',
                    $pid,
                    $userId,
                    $bundle->status,
                    $llmResponse->inputTokens,
                    $llmResponse->outputTokens,
                    $llmResponse->latencyMs,
                    $traceId,
                );

                $response = new BriefingResponse(
                    briefing: $briefingText,
                    verificationStatus: $bundle->status->value,
                    suggestedPatientQuestions: $suggestedQuestions,
                    clinicianActions: $clinicianActions,
                    promptVersion: $promptVersion,
                    usedFallback: $usedFallback,
                    generatedAtUtc: gmdate('c'),
                    confidenceSignal: $confidenceSignal,
                    traceMetadata: $this->buildTraceMetadata(
                        $llmResponse->inputTokens,
                        $llmResponse->outputTokens,
                        $llmResponse->latencyMs,
                        $llmResponse->modelId,
                        $traceId,
                    ),
                );

                // Store in cache for next request.
                $this->cache?->put($pid, $evidenceHash, $promptVersion, $response->toArray());

                return $response;
            },
            [
                'openemr.copilot.request_type' => 'briefing',
                self::semConvAttr('GEN_AI_AGENT_NAME', 'gen_ai.agent.name') => self::AGENT_NAME,
                self::semConvAttr('GEN_AI_AGENT_DESCRIPTION', 'gen_ai.agent.description') => self::AGENT_DESCRIPTION,
                self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_INVOKE_AGENT', 'invoke_agent'),
            ],
            self::spanKind('KIND_INTERNAL'),
        );
    }

    /**
     * Answers a same-session clarification question about a flagged chart item.
     *
     * @throws \OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException on bad/expired/mismatched token.
     * @throws CoPilotException on LLM or assembly failure.
     */
    public function clarify(string $token, int $userId, int $pid, string $question): ClarifyResponse
    {
        return $this->observability->trace(
            'clinical_copilot.clarify',
            function () use ($token, $userId, $pid, $question): ClarifyResponse {
                $this->observability->trace(
                    'clinical_copilot.session.validate',
                    fn() => $this->sessionManager->validate($token, $userId, $pid),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $evidence = $this->observability->trace(
                    'clinical_copilot.evidence.assemble',
                    fn() => $this->evidenceAssembler->assembleForPatient($pid),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $bundle = $this->observability->trace(
                    'clinical_copilot.verification.run',
                    fn() => $this->verificationLayer->verify($evidence),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $questions = $bundle->suggestedPatientQuestions();
                $this->observability->setCurrentSpanAttributes([
                    'openemr.copilot.verification_status' => $bundle->status->value,
                    'openemr.copilot.flag_count' => count($bundle->flags),
                    'openemr.copilot.suggested_question_count' => count($questions),
                    'openemr.copilot.question_length' => mb_strlen($question),
                ]);

                if ($bundle->status === VerificationStatus::CannotAnswer) {
                    $fallbackAnswer = 'The chart does not contain sufficient evidence to answer this question. '
                        . implode(' ', $questions);
                    $traceId = $this->observability->currentTraceId();

                    $this->observability->addEvent('clinical_copilot.clarify_fallback_without_llm', [
                        'openemr.copilot.verification_status' => $bundle->status->value,
                    ]);
                    $this->observability->setCurrentSpanAttributes([
                        'openemr.copilot.used_fallback' => true,
                        'openemr.copilot.llm_called' => false,
                    ]);

                    $this->logTrace(
                        'clarify',
                        $pid,
                        $userId,
                        $bundle->status,
                        0,
                        0,
                        0.0,
                        $traceId,
                    );
                    $confidenceSignal = $this->buildConfidenceSignal(
                        $bundle->status,
                        $bundle->flags,
                        true,
                        0,
                    );

                    return new ClarifyResponse(
                        answer: $fallbackAnswer,
                        verificationStatus: $bundle->status->value,
                        suggestedPatientQuestion: $questions[0] ?? null,
                        clinicianActions: [],
                        promptVersion: PromptRegistry::getVersion(),
                        usedFallback: true,
                        confidenceSignal: $confidenceSignal,
                        traceMetadata: $this->buildTraceMetadata(0, 0, 0.0, 'none', $traceId),
                    );
                }

                $chartBlock = PromptRegistry::buildChartDataBlock($bundle);
                $messages   = [
                    ['role' => 'system', 'content' => PromptRegistry::buildClarifySystemPrompt()],
                    ['role' => 'user', 'content' => $chartBlock . "\n\nPHYSICIAN QUESTION: " . $question],
                ];

                $llmResponse = $this->observability->trace(
                    'clinical_copilot.llm.complete',
                    fn() => $this->llmClient->complete($messages),
                    [
                        'openemr.copilot.request_type' => 'clarify',
                        'gen_ai.system' => self::LLM_PROVIDER_NAME,
                        self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_CHAT', 'chat'),
                    ],
                    self::spanKind('KIND_CLIENT'),
                );

                $violations = $this->observability->trace(
                    'clinical_copilot.validation.post_generation',
                    fn() => $this->validator->validate($llmResponse->text, $bundle),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $usedFallback = count($violations) > 0;
                $answerText   = $usedFallback
                    ? $this->observability->trace(
                        'clinical_copilot.fallback.build',
                        fn() => $this->validator->buildSafeFallback($bundle),
                        ['openemr.copilot.request_type' => 'clarify'],
                        self::spanKind('KIND_INTERNAL'),
                    )
                    : $llmResponse->text;
                $traceId          = $this->observability->currentTraceId();
                $clinicianActions = $this->extractClinicianActions($violations);
                $confidenceSignal = $this->buildConfidenceSignal(
                    $bundle->status,
                    $bundle->flags,
                    $usedFallback,
                    count($clinicianActions),
                );

                if ($usedFallback) {
                    $this->observability->addEvent('clinical_copilot.fallback_used', [
                        'openemr.copilot.violation_count'        => count($violations),
                        'openemr.copilot.clinician_action_count' => count($clinicianActions),
                    ]);
                }

                $this->observability->setCurrentSpanAttributes([
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.llm_called' => true,
                    self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_USAGE_INPUT_TOKENS', 'gen_ai.usage.input_tokens') => $llmResponse->inputTokens,
                    self::semConvAttr('GEN_AI_USAGE_OUTPUT_TOKENS', 'gen_ai.usage.output_tokens') => $llmResponse->outputTokens,
                    self::semConvAttr('GEN_AI_USAGE_PROMPT_TOKENS', 'gen_ai.usage.prompt_tokens') => $llmResponse->inputTokens,
                    self::semConvAttr('GEN_AI_USAGE_COMPLETION_TOKENS', 'gen_ai.usage.completion_tokens') => $llmResponse->outputTokens,
                    self::semConvAttr('GEN_AI_USAGE_TOTAL_TOKENS', 'gen_ai.usage.total_tokens') => $llmResponse->inputTokens + $llmResponse->outputTokens,
                    'openemr.copilot.usage_details' => 'input=' . $llmResponse->inputTokens
                        . ',output=' . $llmResponse->outputTokens
                        . ',total=' . ($llmResponse->inputTokens + $llmResponse->outputTokens),
                    'openemr.copilot.generation_type' => 'chat_completion',
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                ]);

                $this->logTrace(
                    'clarify',
                    $pid,
                    $userId,
                    $bundle->status,
                    $llmResponse->inputTokens,
                    $llmResponse->outputTokens,
                    $llmResponse->latencyMs,
                    $traceId,
                );

                return new ClarifyResponse(
                    answer: $answerText,
                    verificationStatus: $bundle->status->value,
                    suggestedPatientQuestion: count($questions) > 0 ? $questions[0] : null,
                    clinicianActions: $clinicianActions,
                    promptVersion: PromptRegistry::getVersion(),
                    usedFallback: $usedFallback,
                    confidenceSignal: $confidenceSignal,
                    traceMetadata: $this->buildTraceMetadata(
                        $llmResponse->inputTokens,
                        $llmResponse->outputTokens,
                        $llmResponse->latencyMs,
                        $llmResponse->modelId,
                        $traceId,
                    ),
                );
            },
            [
                'openemr.copilot.request_type' => 'clarify',
                'openemr.copilot.question_length' => mb_strlen($question),
                self::semConvAttr('GEN_AI_AGENT_NAME', 'gen_ai.agent.name') => self::AGENT_NAME,
                self::semConvAttr('GEN_AI_AGENT_DESCRIPTION', 'gen_ai.agent.description') => self::AGENT_DESCRIPTION,
                self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_INVOKE_AGENT', 'invoke_agent'),
            ],
            self::spanKind('KIND_INTERNAL'),
        );
    }

    /**
     * Extracts the deduplicated clinician-facing actions from a list of validator
     * violations. System-safety violations (PHI re-injection, prompt injection,
     * urgency, drug interaction, question count, generic out-of-scope) return
     * `chartOpportunity() === false` and are skipped here.
     *
     * The list is deduplicated but not truncated — the UI is responsible for
     * progressive disclosure if the list is long. Silently dropping items
     * would contradict the architecture's principle that uncertainty
     * always escalates to the clinician.
     *
     * @param list<\OpenEMR\ClinicalCoPilot\Validation\ValidationViolation> $violations
     * @return list<string>
     */
    private function extractClinicianActions(array $violations): array
    {
        $actions = [];
        foreach ($violations as $violation) {
            if ($violation->chartOpportunity()) {
                $actions[] = (string) $violation->suggestedClinicianAction;
            }
        }
        return array_values(array_unique($actions));
    }

    /**
     * Records metadata-only trace. Never logs chart content, prompts, or completions.
     */
    private function logTrace(
        string $requestType,
        int $pid,
        int $userId,
        VerificationStatus $verifierStatus,
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        ?string $traceId = null,
    ): void {
        $this->logger->info('ClinicalCoPilot: request trace', [
            'request_type'      => $requestType,
            'pid'               => $pid,
            'user_id'           => $userId,
            'verifier_status'   => $verifierStatus->value,
            'input_tokens'      => $inputTokens,
            'output_tokens'     => $outputTokens,
            'latency_ms'        => round($latencyMs, 1),
            'trace_id'          => $traceId,
        ]);
    }

    /**
     * @return array{
     *   input_tokens: int,
     *   output_tokens: int,
     *   total_tokens: int,
     *   latency_ms: float,
     *   model_id: string,
     *   estimated_cost_usd: float|null,
     *   trace_id: string|null
     * }
     */
    private function buildTraceMetadata(
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        string $modelId,
        ?string $traceId,
    ): array {
        $totalTokens = $inputTokens + $outputTokens;
        return [
            'input_tokens'  => $inputTokens,
            'output_tokens' => $outputTokens,
            'total_tokens'  => $totalTokens,
            'latency_ms'    => $latencyMs,
            'model_id'      => $modelId,
            'estimated_cost_usd' => $this->estimateCostUsd($modelId, $totalTokens),
            'trace_id'      => $traceId,
        ];
    }

    private function estimateCostUsd(string $modelId, int $totalTokens): ?float
    {
        if ($totalTokens <= 0) {
            return 0.0;
        }
        if (str_ends_with($modelId, ':free')) {
            return 0.0;
        }

        return null;
    }

    /**
     * @param list<\OpenEMR\ClinicalCoPilot\Verification\ClaimFlag> $flags
     * @return array{score: int, label: string, rationale: string}
     */
    private function buildConfidenceSignal(
        VerificationStatus $status,
        array $flags,
        bool $usedFallback,
        int $clinicianActionCount,
    ): array {
        $baseScore = match ($status) {
            VerificationStatus::Supported => 92,
            VerificationStatus::SupportedWithUncertainty => 76,
            VerificationStatus::Partial => 58,
            VerificationStatus::CannotAnswer => 22,
        };

        $gapPenalty = min(count($flags) * 4, 24);
        $fallbackPenalty = $usedFallback ? 18 : 0;
        $actionPenalty = min($clinicianActionCount * 3, 12);
        $score = max(5, min(99, $baseScore - $gapPenalty - $fallbackPenalty - $actionPenalty));

        $label = match (true) {
            $score >= 85 => 'High confidence',
            $score >= 65 => 'Moderate confidence',
            $score >= 40 => 'Guarded confidence',
            default => 'Low confidence',
        };

        $domains = [];
        foreach ($flags as $flag) {
            $domain = strtolower($flag->domain->name);
            if (!in_array($domain, $domains, true)) {
                $domains[] = $domain;
            }
        }

        $parts = ['Evidence status: ' . $status->value . '.'];
        if (count($flags) > 0) {
            $parts[] = 'Detected ' . count($flags) . ' chart gap(s)' .
                (count($domains) > 0 ? ' across ' . implode(', ', array_slice($domains, 0, 3)) : '') . '.';
        }
        if ($usedFallback) {
            $parts[] = 'Deterministic fallback was used after post-generation validation checks.';
        }
        if ($clinicianActionCount > 0) {
            $parts[] = 'Includes ' . $clinicianActionCount . ' follow-up action(s) to close unresolved chart gaps.';
        }

        return [
            'score' => $score,
            'label' => $label,
            'rationale' => implode(' ', $parts),
        ];
    }

    /**
     * @param mixed $candidate
     * @param array{score: int, label: string, rationale: string} $fallback
     * @return array{score: int, label: string, rationale: string}
     */
    private function normalizeConfidenceSignal(mixed $candidate, array $fallback): array
    {
        if (!is_array($candidate)) {
            return $fallback;
        }

        $score = $candidate['score'] ?? null;
        $label = $candidate['label'] ?? null;
        $rationale = $candidate['rationale'] ?? null;
        if (!is_int($score) || !is_string($label) || !is_string($rationale)) {
            return $fallback;
        }

        return [
            'score' => max(0, min(100, $score)),
            'label' => $label,
            'rationale' => $rationale,
        ];
    }
}
