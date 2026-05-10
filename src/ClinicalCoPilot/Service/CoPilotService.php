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
use OpenEMR\ClinicalCoPilot\Evidence\Budget\Exception\BudgetExhaustedException;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Render\BriefingTemplate;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SemConv\TraceAttributes;
use OpenTelemetry\SemConv\TraceAttributeValues;
use Psr\Log\LoggerInterface;

final class CoPilotService
{
    private const AGENT_NAME = 'clinical_copilot';
    private const AGENT_DESCRIPTION = 'OpenEMR physician pre-visit briefing and clarification assistant';
    private const LLM_PROVIDER_NAME = 'anthropic';
    private const TRACE_SCHEMA_VERSION = '1.0.0';
    private const ALLOWED_EVENT_NAMES = [
        'clinical_copilot.verification_blocked',
        'clinical_copilot.fallback_used',
        'clinical_copilot.clarify_fallback_without_llm',
        'clinical_copilot.cache_lookup',
        'clinical_copilot.cache_hit',
        'clinical_copilot.cache_miss',
        'clinical_copilot.cache_skip_requested',
        'clinical_copilot.cache_stale_schema',
        'clinical_copilot.validator_violation_detected',
        'clinical_copilot.provider_fallback_used',
        'clinical_copilot.briefing_generated',
        'clinical_copilot.clarify_generated',
        'clinical_copilot.token_budget_overflow',
        'clinical_copilot.token_budget_exhausted',
    ];

    /** @var \Closure(string, array<string, mixed>): void|null */
    private ?\Closure $progressCallback = null;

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
        // Parameter name retained as $evidenceAssembler — every existing call
        // site uses the named-argument form `evidenceAssembler:`. Widening the
        // type from EvidenceAssembler to EvidenceSourceInterface is
        // non-breaking; renaming the parameter would break ALL named-arg call
        // sites, which is exactly what this 2-phase rollout exists to avoid.
        private readonly EvidenceSourceInterface $evidenceAssembler,
        private readonly VerificationLayer       $verificationLayer,
        private readonly AnthropicClient          $llmClient,
        private readonly PostGenerationValidator $validator,
        private readonly LoggerInterface         $logger,
        private readonly ObservabilityServiceInterface $observability,
        // Track 7 #1 Phase 2.1: required token-budget allocator. Inserted
        // before the existing optional params so the position-based contract
        // PHP enforces (required-before-optional) is preserved. All known
        // call sites use named-argument form, so no positional callers break.
        private readonly TokenBudgetAllocator $tokenBudgetAllocator,
        private readonly ?BriefingCache          $cache = null,
        // Track 1 Phase 2.2: optional factory for span-attribute tagging.
        // Null in legacy unit tests; populated by REST/AJAX entry points.
        private readonly ?EvidenceSourceFactory $evidenceSourceFactory = null,
    ) {}

    /**
     * Returns the factory-resolved evidence source identifier (sql|fhir),
     * or 'sql' as a safe default when no factory was injected. The result is
     * always a member of the closed enum so it is PHI-clean for span tagging.
     *
     * @return 'sql'|'fhir'
     */
    private function resolvedEvidenceSource(): string
    {
        return $this->evidenceSourceFactory?->lastResolved() ?? 'sql';
    }

    /**
     * @param array<string, mixed> $detail PHI-free progress metadata.
     */
    private function emitProgress(string $message, string $stage, array $detail = []): void
    {
        if ($this->progressCallback === null) {
            return;
        }

        ($this->progressCallback)($message, array_merge(['stage' => $stage], $detail));
    }

    /**
     * @return array<string, mixed>
     */
    private function evidenceProgressDetail(\OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle $evidence): array
    {
        $counts = [
            'medications' => count($evidence->medications),
            'allergies' => count($evidence->allergies),
            'problems' => count($evidence->problems),
            'encounters' => count($evidence->encounters),
            'notes' => count($evidence->notes),
            'labs' => count($evidence->labs),
            'reminders' => count($evidence->reminders),
            'vitals' => $evidence->vitals === null ? 0 : 1,
        ];

        $summaryParts = [
            $counts['medications'] . ' medications',
            $counts['problems'] . ' problems',
            $counts['labs'] . ' labs',
            $counts['encounters'] . ' encounters',
        ];

        return [
            'counts' => $counts,
            'summary' => implode(' · ', $summaryParts),
        ];
    }

    /**
     * Applies the deterministic token-budget allocator to the verified
     * bundle's evidence and returns a new VerifiedBundle wrapping the
     * compressed evidence. Emits the 6 telemetry attributes + overflow
     * event from the source spec. On Critical-tier exhaustion, throws
     * VerificationBlockedException(CannotAnswer) so callers route to the
     * existing fallback pattern.
     *
     * @param 'briefing'|'clarify' $requestType
     */
    private function applyTokenBudget(VerifiedBundle $bundle, string $requestType): VerifiedBundle
    {
        $totalBudget = $this->tokenBudgetAllocator->config()->chartTokenBudget();
        try {
            $budgeted = $this->tokenBudgetAllocator->allocate($bundle->evidence, $totalBudget);
        } catch (BudgetExhaustedException $e) {
            $this->addSafeEvent('clinical_copilot.token_budget_exhausted', [
                'openemr.copilot.request_type' => $requestType,
                'openemr.copilot.token_budget.total' => $e->totalBudget,
                'openemr.copilot.token_budget.critical_consumed' => $e->criticalConsumed,
                'openemr.copilot.token_budget.heuristic_version' => \OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter::VERSION,
            ]);
            $this->logger->warning('ClinicalCoPilot: token budget exhausted by Critical slices', [
                'request_type'      => $requestType,
                'total_budget'      => $e->totalBudget,
                'critical_consumed' => $e->criticalConsumed,
            ]);
            throw new VerificationBlockedException(
                status: VerificationStatus::CannotAnswer,
                message: 'Chart context exceeds the configured token budget; route to manual review.',
                previous: $e,
            );
        }

        $report = $budgeted->report;
        $this->setSafeCurrentSpanAttributes([
            'openemr.copilot.token_budget.total' => $report->totalBudget,
            'openemr.copilot.token_budget.consumed' => $report->consumed,
            'openemr.copilot.token_budget.compressed_slices' => implode(',', $report->compressedSlices),
            'openemr.copilot.token_budget.dropped_slices' => implode(',', $report->droppedSlices),
            'openemr.copilot.token_budget.overflow' => $report->overflow,
            'openemr.copilot.token_budget.heuristic_version' => $report->heuristicVersion,
        ]);
        if ($report->overflow) {
            $this->addSafeEvent('clinical_copilot.token_budget_overflow', [
                'openemr.copilot.request_type' => $requestType,
                'openemr.copilot.token_budget.total' => $report->totalBudget,
                'openemr.copilot.token_budget.consumed' => $report->consumed,
                'openemr.copilot.token_budget.dropped_slices' => implode(',', $report->droppedSlices),
            ]);
        }

        // Re-wrap the verified bundle around the budgeted evidence; status
        // and flags carry forward unchanged (compression never changes the
        // chart's verification posture).
        return new VerifiedBundle(
            evidence: $budgeted->bundle,
            status: $bundle->status,
            flags: $bundle->flags,
            promptVersion: $bundle->promptVersion,
        );
    }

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
                'langfuse.user.id'             => (string) $userId,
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
    public function getBriefing(string $token, int $userId, int $pid, bool $skipCache = false): BriefingResponse
    {
        return $this->observability->trace(
            'clinical_copilot.briefing',
            function () use ($token, $userId, $pid, $skipCache): BriefingResponse {
                $requestId = $this->newRequestId();
                $workflowSessionId = $this->buildWorkflowSessionId($token, $userId, $pid);
                // Set the user.id on the briefing trace's outermost span so
                // every nested span (validate / evidence / verification / llm
                // / validation) inherits the trace-level user attribution
                // when Langfuse aggregates the spans into one trace.
                $this->observability->setCurrentSpanAttributes([
                    'langfuse.user.id' => (string) $userId,
                ]);
                $this->emitProgress('Validating Co-Pilot session…', 'session');
                $this->observability->trace(
                    'clinical_copilot.session.validate',
                    fn() => $this->sessionManager->validate($token, $userId, $pid),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $this->emitProgress('Reading chart evidence…', 'evidence');
                $evidence = $this->observability->trace(
                    'clinical_copilot.evidence.assemble',
                    fn() => $this->evidenceAssembler->assembleForPatient($pid),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $this->emitProgress(
                    'Chart evidence assembled…',
                    'evidence',
                    $this->evidenceProgressDetail($evidence),
                );
                $this->emitProgress('Checking evidence safety…', 'safety');
                $bundle = $this->observability->trace(
                    'clinical_copilot.verification.run',
                    fn() => $this->verificationLayer->verify($evidence, $pid),
                    ['openemr.copilot.request_type' => 'briefing'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $suggestedQuestions = $bundle->suggestedPatientQuestions();
                $this->setSafeCurrentSpanAttributes([
                    'openemr.copilot.trace_schema_version' => self::TRACE_SCHEMA_VERSION,
                    'openemr.copilot.request_id' => $requestId,
                    'openemr.copilot.workflow_session_id' => $workflowSessionId,
                    'openemr.copilot.turn_index' => 0,
                    'openemr.copilot.verification_status' => $bundle->status->value,
                    'openemr.copilot.flag_count' => count($bundle->flags),
                    'openemr.copilot.suggested_question_count' => count($suggestedQuestions),
                    'openemr.copilot.skip_cache' => $skipCache,
                    // PHI-clean closed-set tag emitted by Track 1 factory.
                    'openemr.copilot.evidence_source' => $this->resolvedEvidenceSource(),
                    // Langfuse Sessions: groups briefing + clarify under one
                    // session timeline in the Langfuse UI. The workflow_session_id
                    // is sha256(token|userId|pid), already stable across turns.
                    'langfuse.session.id' => $workflowSessionId,
                ]);

                if ($bundle->status === VerificationStatus::CannotAnswer) {
                    $this->addSafeEvent('clinical_copilot.verification_blocked', [
                        'openemr.copilot.verification_status' => $bundle->status->value,
                    ]);

                    throw new VerificationBlockedException(
                        status: $bundle->status,
                        message: 'Evidence too thin to produce a safe pre-visit briefing',
                    );
                }

                // Cache check — skip LLM entirely when chart data is unchanged.
                $jsonSchemaEnabled = $this->isJsonSchemaBriefingEnabled();
                $briefingStatsEnabled = $jsonSchemaEnabled && $this->isBriefingStatsEnabled();
                $this->setSafeCurrentSpanAttributes([
                    'openemr.copilot.briefing_schema_enabled' => $jsonSchemaEnabled,
                    'openemr.copilot.briefing_stats_enabled' => $briefingStatsEnabled,
                ]);
                $evidenceHash  = $evidence->evidenceHash();
                $promptVersion = PromptRegistry::getVersion($briefingStatsEnabled);
                if ($this->cache !== null && !$skipCache) {
                    $this->emitProgress('Checking briefing cache…', 'briefing');
                    $this->addSafeEvent('clinical_copilot.cache_lookup', [
                        'openemr.copilot.request_type' => 'briefing',
                    ]);
                    $cached = $this->cache->get($pid, $evidenceHash, $promptVersion);
                    if ($cached !== null) {
                        $cachedTraceSchemaVersion = is_string(($cached['trace_metadata']['trace_schema_version'] ?? null))
                            ? (string) $cached['trace_metadata']['trace_schema_version']
                            : '';
                        if ($cachedTraceSchemaVersion !== self::TRACE_SCHEMA_VERSION) {
                            $this->addSafeEvent('clinical_copilot.cache_stale_schema', [
                                'openemr.copilot.request_type' => 'briefing',
                                'openemr.copilot.cached_trace_schema_version' => $cachedTraceSchemaVersion,
                                'openemr.copilot.trace_schema_version' => self::TRACE_SCHEMA_VERSION,
                            ]);
                            $cached = null;
                        }
                    }
                    if ($cached !== null) {
                        $this->emitProgress('Using current cached briefing…', 'briefing', ['cache_hit' => true]);
                        $cachedTraceId = is_string(($cached['trace_metadata']['trace_id'] ?? null))
                            ? $cached['trace_metadata']['trace_id']
                            : null;
                        $this->addSafeEvent('clinical_copilot.cache_hit', [
                            'openemr.copilot.request_type' => 'briefing',
                            'openemr.copilot.cache_hit' => true,
                            'openemr.copilot.cache_source_trace_id' => $cachedTraceId,
                        ]);
                        $this->logger->info('ClinicalCoPilot: briefing served from cache', [
                            'pid'            => $pid,
                            'evidence_hash'  => substr($evidenceHash, 0, 8),
                            'prompt_version' => $promptVersion,
                        ]);
                        $this->setSafeCurrentSpanAttributes([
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
                                ? array_values(array_filter(
                                    $cached['suggested_patient_questions'],
                                    // Normalise legacy cache entries (plain strings) to the rich
                                    // {text, reason, tier} shape introduced with the tooltip feature.
                                    // New entries are already objects; old strings are dropped since
                                    // the reason field is unavailable from cached data.
                                    static fn(mixed $q): bool => is_array($q) && isset($q['text'])
                                ))
                                : $suggestedQuestions,
                            clinicianActions: $cachedActions,
                            promptVersion: $promptVersion,
                            usedFallback: $cachedUsedFallback,
                            generatedAtUtc: is_string($cached['generated_at_utc'] ?? null)
                                ? $cached['generated_at_utc'] : gmdate('c'),
                            confidenceSignal: $confidenceSignal,
                            traceMetadata: array_merge(
                                is_array($cached['trace_metadata'] ?? null) ? $cached['trace_metadata'] : [],
                                [
                                    'cached' => true,
                                    'trace_schema_version' => self::TRACE_SCHEMA_VERSION,
                                    'request_type' => 'briefing',
                                    'copilot_request_id' => $requestId,
                                    'copilot_workflow_session_id' => $workflowSessionId,
                                    'turn_index' => 0,
                                    'cache_source_trace_id' => $cachedTraceId,
                                ],
                            ),
                            structured: is_array($cached['structured'] ?? null)
                                ? $cached['structured']
                                : null,
                        );
                    }
                    $this->addSafeEvent('clinical_copilot.cache_miss', [
                        'openemr.copilot.request_type' => 'briefing',
                        'openemr.copilot.cache_hit' => false,
                    ]);
                } elseif ($skipCache) {
                    $this->emitProgress('Bypassing briefing cache…', 'briefing', ['cache_hit' => false]);
                    $this->addSafeEvent('clinical_copilot.cache_skip_requested', [
                        'openemr.copilot.request_type' => 'briefing',
                        'openemr.copilot.cache_hit' => false,
                    ]);
                }

                // Track 7 #1 Phase 2.1: enforce the chart-context token budget.
                // Compresses oversized slices in tier order; throws on Critical
                // exhaustion (routed to CannotAnswer below).
                $this->emitProgress('Preparing chart context…', 'briefing');
                $bundle = $this->applyTokenBudget($bundle, 'briefing');

                // S12: structured-output path is on by default for the
                // hackathon. Set COPILOT_BRIEFING_JSON_SCHEMA_ENABLED=0 to opt
                // back into the legacy free-prose path.
                $structuredPayload = null;
                if ($jsonSchemaEnabled) {
                    $messages = PromptRegistry::buildBriefingMessages($bundle, $briefingStatsEnabled);
                    $schema   = PromptRegistry::getBriefingSchema($briefingStatsEnabled);
                } else {
                    $chartBlock = PromptRegistry::buildChartDataBlock($bundle);
                    $messages   = [
                        ['role' => 'system', 'content' => PromptRegistry::buildBriefingSystemPrompt()],
                        ['role' => 'user', 'content' => $chartBlock],
                    ];
                    $schema = null;
                }

                $providerFallback = false;
                try {
                    $this->emitProgress('Synthesizing briefing…', 'briefing');
                    $llmResponse = $this->observability->trace(
                        'clinical_copilot.llm.complete',
                        function () use ($messages, $schema): LlmResponse {
                            $resp = $this->llmClient->complete($messages, $schema);
                            // Set gen_ai.* token/model attributes on THIS span so Langfuse
                            // classifies it as a GENERATION and infers cost correctly.
                            // Must be inside the callback — the span is closed when trace() returns.
                            // Strip any date suffix (e.g. "-20250514") from the Anthropic model ID
                            // so it matches the model config entry in the Langfuse UI
                            // (which is registered as "claude-sonnet-4-6", not "claude-sonnet-4-6-20250514").
                            $langfuseModel = preg_replace('/-\d{8}$/', '', str_replace('.', '-', $resp->modelId))
                                ?? str_replace('.', '-', $resp->modelId);
                            $attrs = [
                                self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $langfuseModel,
                                self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $langfuseModel,
                                self::semConvAttr('GEN_AI_USAGE_INPUT_TOKENS', 'gen_ai.usage.input_tokens') => $resp->inputTokens,
                                self::semConvAttr('GEN_AI_USAGE_OUTPUT_TOKENS', 'gen_ai.usage.output_tokens') => $resp->outputTokens,
                                self::semConvAttr('GEN_AI_USAGE_PROMPT_TOKENS', 'gen_ai.usage.prompt_tokens') => $resp->inputTokens,
                                self::semConvAttr('GEN_AI_USAGE_COMPLETION_TOKENS', 'gen_ai.usage.completion_tokens') => $resp->outputTokens,
                                self::semConvAttr('GEN_AI_USAGE_TOTAL_TOKENS', 'gen_ai.usage.total_tokens') => $resp->inputTokens + $resp->outputTokens,
                            ];
                            if ($resp->costUsd !== null) {
                                $attrs['openemr.copilot.estimated_cost_usd'] = $resp->costUsd;
                                // Langfuse reads gen_ai.usage.cost from OTel spans to bypass
                                // the model registry lookup and show cost directly in the UI.
                                // Confirmed working attribute per Langfuse issue #11030.
                                // (The previously used usage.total_cost / usage.input_cost /
                                // usage.output_cost names are not recognized by Langfuse OTel.)
                                $attrs['gen_ai.usage.cost'] = $resp->costUsd;
                            }
                            $this->observability->setCurrentSpanAttributes($attrs);
                            return $resp;
                        },
                        [
                            'openemr.copilot.request_type' => 'briefing',
                            'gen_ai.system' => self::LLM_PROVIDER_NAME,
                            self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_CHAT', 'chat'),
                            'openemr.copilot.briefing_schema_enabled' => $jsonSchemaEnabled,
                            'openemr.copilot.briefing_stats_enabled' => $briefingStatsEnabled,
                        ],
                        self::spanKind('KIND_CLIENT'),
                    );
                    $this->emitProgress('Validating briefing output…', 'briefing');
                } catch (CoPilotException $e) {
                    $providerFallback = true;
                    $this->logger->warning('ClinicalCoPilot: LLM unavailable; using deterministic briefing fallback', [
                        'pid' => $pid,
                        'error' => $e->getMessage(),
                    ]);
                    $this->addSafeEvent('clinical_copilot.provider_fallback_used', [
                        'openemr.copilot.request_type' => 'briefing',
                        'openemr.copilot.llm_called' => true,
                    ]);
                    $llmResponse = new LlmResponse(
                        text: '',
                        inputTokens: 0,
                        outputTokens: 0,
                        modelId: 'provider-unavailable',
                        latencyMs: 0.0,
                        costUsd: 0.0,
                    );
                }

                if ($providerFallback) {
                    $violations = [];
                    $usedFallback = true;
                    if ($jsonSchemaEnabled) {
                        $structuredPayload = $this->observability->trace(
                            'clinical_copilot.fallback.build',
                            fn() => $this->validator->buildSafeFallbackStructured($bundle),
                            ['openemr.copilot.request_type' => 'briefing'],
                            self::spanKind('KIND_INTERNAL'),
                        );
                        $briefingText = (new BriefingTemplate())->render($structuredPayload);
                    } else {
                        $briefingText = $this->observability->trace(
                            'clinical_copilot.fallback.build',
                            fn() => $this->validator->buildSafeFallback($bundle),
                            ['openemr.copilot.request_type' => 'briefing'],
                            self::spanKind('KIND_INTERNAL'),
                        );
                    }
                } elseif ($jsonSchemaEnabled) {
                    $structuredPayload = $this->decodeStructuredPayload($llmResponse->text);
                    $structuredViolations = $this->observability->trace(
                        'clinical_copilot.validation.structured',
                        fn() => $this->validator->validateStructured($structuredPayload, $bundle),
                        ['openemr.copilot.request_type' => 'briefing'],
                        self::spanKind('KIND_INTERNAL'),
                    );
                    $structuredOk = count($structuredViolations) === 0 && is_array($structuredPayload);
                    if (!$structuredOk) {
                        $structuredPayload = $this->validator->buildSafeFallbackStructured($bundle);
                    }
                    $renderedText = (new BriefingTemplate())->render($structuredPayload);
                    // Belt-and-suspenders: run the prose validator on the
                    // RENDERED text. Tier-color and item bullets pass cleanly;
                    // any leaked urgency phrasing is still caught.
                    $violations = $this->observability->trace(
                        'clinical_copilot.validation.post_generation',
                        fn() => $this->validator->validate($renderedText, $bundle),
                        ['openemr.copilot.request_type' => 'briefing'],
                        self::spanKind('KIND_INTERNAL'),
                    );
                    $usedFallback = !$structuredOk || count($violations) > 0;
                    if ($usedFallback && $structuredOk) {
                        // Schema was good but rendered text tripped a prose
                        // rule — rebuild structured from verifier so the doctor
                        // sees the deterministic shape.
                        $structuredPayload = $this->validator->buildSafeFallbackStructured($bundle);
                        $renderedText = (new BriefingTemplate())->render($structuredPayload);
                    }
                    $briefingText = $renderedText;
                } else {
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
                }
                $clinicianActions = $this->extractClinicianActions($violations);

                if ($usedFallback) {
                    $this->logger->warning('ClinicalCoPilot: using deterministic fallback for briefing', [
                        'pid'                    => $pid,
                        'violation_count'        => count($violations),
                        'clinician_action_count' => count($clinicianActions),
                    ]);
                    $this->addSafeEvent('clinical_copilot.fallback_used', [
                        'openemr.copilot.violation_count'        => count($violations),
                        'openemr.copilot.clinician_action_count' => count($clinicianActions),
                    ]);
                }
                if (count($violations) > 0) {
                    $this->addSafeEvent('clinical_copilot.validator_violation_detected', [
                        'openemr.copilot.violation_count' => count($violations),
                        'openemr.copilot.request_type' => 'briefing',
                    ]);
                }

                $traceId = $this->observability->currentTraceId();
                $this->logObservabilityDiagnostics('briefing', $traceId);
                $confidenceSignal = $this->buildConfidenceSignal(
                    $bundle->status,
                    $bundle->flags,
                    $usedFallback,
                    count($clinicianActions),
                );

                $this->setSafeCurrentSpanAttributes([
                    'openemr.copilot.cache_hit' => false,
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.llm_called' => true,
                    // Token counts live on the inner KIND_CLIENT span (clinical_copilot.llm.complete).
                    // Only the model name is set here so Langfuse shows it at the trace level
                    // without creating a second "generation" that confuses cost inference.
                    self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $llmResponse->modelId,
                    'openemr.copilot.usage_details' => 'input=' . $llmResponse->inputTokens
                        . ',output=' . $llmResponse->outputTokens
                        . ',total=' . ($llmResponse->inputTokens + $llmResponse->outputTokens),
                    'openemr.copilot.generation_type' => 'chat_completion',
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                    'openemr.copilot.confidence_label' => $confidenceSignal['label'],
                    'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                    'openemr.copilot.score_source' => $confidenceSignal['source'],
                    'openemr.copilot.estimated_cost_usd' => $llmResponse->costUsd ?? $this->estimateCostUsd(
                        $llmResponse->modelId,
                        $llmResponse->inputTokens + $llmResponse->outputTokens
                    ),
                ]);
                $this->addSafeEvent('clinical_copilot.briefing_generated', [
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                    'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                    'openemr.copilot.score_source' => $confidenceSignal['source'],
                ]);
                $this->emitLangfuseTraceScores(
                    requestType: 'briefing',
                    traceId: $traceId,
                    confidenceSignal: $confidenceSignal,
                    usedFallback: $usedFallback,
                    verificationStatus: $bundle->status->value,
                    suggestedQuestionCount: count($suggestedQuestions),
                    clinicianActionCount: count($clinicianActions),
                );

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
                        'briefing',
                        $workflowSessionId,
                        $requestId,
                        null,
                        0,
                        $llmResponse->costUsd,
                    ),
                    structured: $structuredPayload,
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
     * Same as getBriefing() but registers a progress callback on the LLM
     * client before the call so callers can stream SSE progress events to the
     * browser during the blocking LLM wait.
     *
     * The callback is always cleared (via finally) regardless of outcome so
     * subsequent calls through the same client instance are unaffected.
     *
     * @param callable(string, array<string, mixed>): void $onProgress
     * @throws \OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException on bad token.
     * @throws CoPilotException on LLM or assembly failure.
     */
    public function getBriefingWithProgress(
        string $token,
        int $userId,
        int $pid,
        callable $onProgress,
        bool $skipCache = false,
    ): BriefingResponse {
        $callback = \Closure::fromCallable($onProgress);
        $this->progressCallback = $callback;
        $this->llmClient->setProgressCallback(static function (string $message) use ($callback): void {
            $callback($message, ['stage' => 'briefing']);
        });
        try {
            return $this->getBriefing($token, $userId, $pid, $skipCache);
        } finally {
            $this->progressCallback = null;
            $this->llmClient->setProgressCallback(null);
        }
    }

    /**
     * Answers a same-session clarification question about a flagged chart item.
     *
     * @throws \OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException on bad/expired/mismatched token.
     * @throws CoPilotException on LLM or assembly failure.
     */
    public function clarify(string $token, int $userId, int $pid, string $question, string $questionType = ''): ClarifyResponse
    {
        return $this->observability->trace(
            'clinical_copilot.clarify',
            function () use ($token, $userId, $pid, $question, $questionType): ClarifyResponse {
                $requestId = $this->newRequestId();
                $workflowSessionId = $this->buildWorkflowSessionId($token, $userId, $pid);
                $this->observability->setCurrentSpanAttributes([
                    'langfuse.user.id' => (string) $userId,
                ]);
                $this->observability->trace(
                    'clinical_copilot.session.validate',
                    fn() => $this->sessionManager->validate($token, $userId, $pid),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );

                if (self::isOutOfScopeClinicalDecisionRequest($question, $questionType)) {
                    $traceId = $this->observability->currentTraceId();
                    $confidenceSignal = self::outOfScopeRefusalConfidenceSignal();
                    $this->setSafeCurrentSpanAttributes([
                        'openemr.copilot.request_type' => 'clarify',
                        'openemr.copilot.request_id' => $requestId,
                        'openemr.copilot.workflow_session_id' => $workflowSessionId,
                        'openemr.copilot.turn_index' => 1,
                        'openemr.copilot.question_type' => $questionType !== '' ? $questionType : 'out_of_scope',
                        'openemr.copilot.used_fallback' => true,
                        'openemr.copilot.llm_called' => false,
                        'openemr.copilot.prescribing_refusal' => true,
                        'openemr.copilot.out_of_scope_refusal' => true,
                        'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                        'openemr.copilot.confidence_label' => $confidenceSignal['label'],
                        'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                        'openemr.copilot.score_source' => $confidenceSignal['source'],
                        'langfuse.session.id' => $workflowSessionId,
                    ]);

                    return new ClarifyResponse(
                        answer: 'I can\'t choose medications, diagnoses, or treatment plans. '
                            . 'I can summarize chart facts, current medications, allergies, labs, '
                            . 'and clinical risks for clinician review.',
                        verificationStatus: VerificationStatus::CannotAnswer->value,
                        suggestedPatientQuestion: null,
                        clinicianActions: [],
                        promptVersion: PromptRegistry::getVersion(),
                        usedFallback: true,
                        confidenceSignal: $confidenceSignal,
                        traceMetadata: $this->buildTraceMetadata(
                            0,
                            0,
                            0.0,
                            'none',
                            $traceId,
                            'clarify',
                            $workflowSessionId,
                            $requestId,
                            null,
                            1,
                            0.0,
                        ),
                    );
                }

                $evidence = $this->observability->trace(
                    'clinical_copilot.evidence.assemble',
                    fn() => $this->evidenceAssembler->assembleForPatient($pid),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );
                $bundle = $this->observability->trace(
                    'clinical_copilot.verification.run',
                    fn() => $this->verificationLayer->verify($evidence, $pid),
                    ['openemr.copilot.request_type' => 'clarify'],
                    self::spanKind('KIND_INTERNAL'),
                );

                $questions = $bundle->suggestedPatientQuestions();
                $clarifyAttrs = [
                    'openemr.copilot.trace_schema_version' => self::TRACE_SCHEMA_VERSION,
                    'openemr.copilot.request_id' => $requestId,
                    'openemr.copilot.workflow_session_id' => $workflowSessionId,
                    'openemr.copilot.turn_index' => 1,
                    'openemr.copilot.verification_status' => $bundle->status->value,
                    'openemr.copilot.flag_count' => count($bundle->flags),
                    'openemr.copilot.suggested_question_count' => count($questions),
                    'openemr.copilot.question_length' => mb_strlen($question),
                    // PHI-clean closed-set tag emitted by Track 1 factory.
                    'openemr.copilot.evidence_source' => $this->resolvedEvidenceSource(),
                    // Same workflow_session_id as the briefing for this token+pid;
                    // groups the multi-turn visit into one Langfuse session.
                    'langfuse.session.id' => $workflowSessionId,
                ];
                if ($questionType !== '') {
                    $clarifyAttrs['openemr.copilot.question_type'] = $questionType;
                }
                $this->setSafeCurrentSpanAttributes($clarifyAttrs);

                if ($bundle->status === VerificationStatus::CannotAnswer) {
                    $fallbackAnswer = 'The chart does not contain sufficient evidence to answer this question. '
                        . implode(' ', $questions);
                    $traceId = $this->observability->currentTraceId();
                    $this->logObservabilityDiagnostics('clarify', $traceId);

                    $this->addSafeEvent('clinical_copilot.clarify_fallback_without_llm', [
                        'openemr.copilot.verification_status' => $bundle->status->value,
                    ]);
                    $this->setSafeCurrentSpanAttributes([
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
                    $this->setSafeCurrentSpanAttributes([
                        'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                        'openemr.copilot.confidence_label' => $confidenceSignal['label'],
                        'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                        'openemr.copilot.score_source' => $confidenceSignal['source'],
                    ]);
                    $this->addSafeEvent('clinical_copilot.clarify_generated', [
                        'openemr.copilot.used_fallback' => true,
                        'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                        'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                        'openemr.copilot.score_source' => $confidenceSignal['source'],
                    ]);
                    $this->emitLangfuseTraceScores(
                        requestType: 'clarify',
                        traceId: $traceId,
                        confidenceSignal: $confidenceSignal,
                        usedFallback: true,
                        verificationStatus: $bundle->status->value,
                        suggestedQuestionCount: count($questions),
                        clinicianActionCount: 0,
                    );

                    return new ClarifyResponse(
                        answer: $fallbackAnswer,
                        verificationStatus: $bundle->status->value,
                        suggestedPatientQuestion: isset($questions[0]['text']) ? (string) $questions[0]['text'] : null,
                        clinicianActions: [],
                        promptVersion: PromptRegistry::getVersion(),
                        usedFallback: true,
                        confidenceSignal: $confidenceSignal,
                        traceMetadata: $this->buildTraceMetadata(
                            0,
                            0,
                            0.0,
                            'none',
                            $traceId,
                            'clarify',
                            $workflowSessionId,
                            $requestId,
                            null,
                            1,
                        ),
                    );
                }

                // Track 7 #1 Phase 2.2: enforce the chart-context token budget
                // on the clarify path. Same allocator + telemetry shape as
                // briefing; reuses the constructor-injected dependency.
                $bundle = $this->applyTokenBudget($bundle, 'clarify');

                $chartBlock = PromptRegistry::buildChartDataBlock($bundle);
                $messages   = [
                    ['role' => 'system', 'content' => PromptRegistry::buildClarifySystemPrompt()],
                    ['role' => 'user', 'content' => $chartBlock . "\n\nPHYSICIAN QUESTION: " . $question],
                ];

                $providerFallback = false;
                try {
                    $llmResponse = $this->observability->trace(
                        'clinical_copilot.llm.complete',
                        function () use ($messages): LlmResponse {
                            $resp = $this->llmClient->complete($messages);
                            // Strip date suffix (e.g. "-20250514") — same normalization
                            // as the briefing path so model matches Langfuse model config.
                            $langfuseModel = preg_replace('/-\d{8}$/', '', str_replace('.', '-', $resp->modelId))
                                ?? str_replace('.', '-', $resp->modelId);
                            $clarifyAttrs = [
                                self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $langfuseModel,
                                self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $langfuseModel,
                                self::semConvAttr('GEN_AI_USAGE_INPUT_TOKENS', 'gen_ai.usage.input_tokens') => $resp->inputTokens,
                                self::semConvAttr('GEN_AI_USAGE_OUTPUT_TOKENS', 'gen_ai.usage.output_tokens') => $resp->outputTokens,
                                self::semConvAttr('GEN_AI_USAGE_PROMPT_TOKENS', 'gen_ai.usage.prompt_tokens') => $resp->inputTokens,
                                self::semConvAttr('GEN_AI_USAGE_COMPLETION_TOKENS', 'gen_ai.usage.completion_tokens') => $resp->outputTokens,
                                self::semConvAttr('GEN_AI_USAGE_TOTAL_TOKENS', 'gen_ai.usage.total_tokens') => $resp->inputTokens + $resp->outputTokens,
                            ];
                            if ($resp->costUsd !== null) {
                                $clarifyAttrs['openemr.copilot.estimated_cost_usd'] = $resp->costUsd;
                                $clarifyAttrs['gen_ai.usage.cost'] = $resp->costUsd;
                            }
                            $this->observability->setCurrentSpanAttributes($clarifyAttrs);
                            return $resp;
                        },
                        [
                            'openemr.copilot.request_type' => 'clarify',
                            'gen_ai.system' => self::LLM_PROVIDER_NAME,
                            self::semConvAttr('GEN_AI_OPERATION_NAME', 'gen_ai.operation.name') => self::semConvValue('GEN_AI_OPERATION_NAME_CHAT', 'chat'),
                        ],
                        self::spanKind('KIND_CLIENT'),
                    );
                } catch (CoPilotException $e) {
                    $providerFallback = true;
                    $this->logger->warning('ClinicalCoPilot: LLM unavailable; using deterministic clarify fallback', [
                        'pid' => $pid,
                        'error' => $e->getMessage(),
                    ]);
                    $this->addSafeEvent('clinical_copilot.provider_fallback_used', [
                        'openemr.copilot.request_type' => 'clarify',
                        'openemr.copilot.llm_called' => true,
                    ]);
                    $llmResponse = new LlmResponse(
                        text: '',
                        inputTokens: 0,
                        outputTokens: 0,
                        modelId: 'provider-unavailable',
                        latencyMs: 0.0,
                        costUsd: 0.0,
                    );
                }

                if ($providerFallback) {
                    $violations = [];
                    $usedFallback = true;
                    $answerText = $this->observability->trace(
                        'clinical_copilot.fallback.build',
                        fn() => $this->validator->buildSafeFallback($bundle),
                        ['openemr.copilot.request_type' => 'clarify'],
                        self::spanKind('KIND_INTERNAL'),
                    );
                } else {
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
                }
                $traceId          = $this->observability->currentTraceId();
                $this->logObservabilityDiagnostics('clarify', $traceId);
                $clinicianActions = $this->extractClinicianActions($violations);
                $confidenceSignal = $this->buildConfidenceSignal(
                    $bundle->status,
                    $bundle->flags,
                    $usedFallback,
                    count($clinicianActions),
                );

                if ($usedFallback) {
                    $this->addSafeEvent('clinical_copilot.fallback_used', [
                        'openemr.copilot.violation_count'        => count($violations),
                        'openemr.copilot.clinician_action_count' => count($clinicianActions),
                    ]);
                }
                if (count($violations) > 0) {
                    $this->addSafeEvent('clinical_copilot.validator_violation_detected', [
                        'openemr.copilot.violation_count' => count($violations),
                        'openemr.copilot.request_type' => 'clarify',
                    ]);
                }

                $this->setSafeCurrentSpanAttributes([
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.llm_called' => true,
                    self::semConvAttr('GEN_AI_REQUEST_MODEL', 'gen_ai.request.model') => $llmResponse->modelId,
                    self::semConvAttr('GEN_AI_RESPONSE_MODEL', 'gen_ai.response.model') => $llmResponse->modelId,
                    'openemr.copilot.usage_details' => 'input=' . $llmResponse->inputTokens
                        . ',output=' . $llmResponse->outputTokens
                        . ',total=' . ($llmResponse->inputTokens + $llmResponse->outputTokens),
                    'openemr.copilot.generation_type' => 'chat_completion',
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                    'openemr.copilot.confidence_label' => $confidenceSignal['label'],
                    'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                    'openemr.copilot.score_source' => $confidenceSignal['source'],
                    'openemr.copilot.estimated_cost_usd' => $llmResponse->costUsd ?? $this->estimateCostUsd(
                        $llmResponse->modelId,
                        $llmResponse->inputTokens + $llmResponse->outputTokens
                    ),
                ]);
                $this->addSafeEvent('clinical_copilot.clarify_generated', [
                    'openemr.copilot.used_fallback' => $usedFallback,
                    'openemr.copilot.confidence_score' => $confidenceSignal['score'],
                    'openemr.copilot.score_definition_version' => $confidenceSignal['definition_version'],
                    'openemr.copilot.score_source' => $confidenceSignal['source'],
                ]);
                $this->emitLangfuseTraceScores(
                    requestType: 'clarify',
                    traceId: $traceId,
                    confidenceSignal: $confidenceSignal,
                    usedFallback: $usedFallback,
                    verificationStatus: $bundle->status->value,
                    suggestedQuestionCount: count($questions),
                    clinicianActionCount: count($clinicianActions),
                );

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
                    suggestedPatientQuestion: isset($questions[0]['text']) ? (string) $questions[0]['text'] : null,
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
                        'clarify',
                        $workflowSessionId,
                        $requestId,
                        null,
                        1,
                        $llmResponse->costUsd,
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
     *   trace_id: string|null,
     *   trace_schema_version: string,
     *   request_type: string,
     *   copilot_request_id: string,
     *   copilot_workflow_session_id: string,
     *   parent_request_id: string|null,
     *   turn_index: int
     * }
     */
    private function buildTraceMetadata(
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        string $modelId,
        ?string $traceId,
        string $requestType,
        string $workflowSessionId,
        string $requestId,
        ?string $parentRequestId,
        int $turnIndex,
        ?float $costUsd = null,
    ): array {
        $totalTokens = $inputTokens + $outputTokens;
        return [
            'input_tokens'  => $inputTokens,
            'output_tokens' => $outputTokens,
            'total_tokens'  => $totalTokens,
            'latency_ms'    => $latencyMs,
            'model_id'      => $modelId,
            'estimated_cost_usd' => $costUsd ?? $this->estimateCostUsd($modelId, $totalTokens),
            'trace_id'      => $traceId,
            'trace_schema_version' => self::TRACE_SCHEMA_VERSION,
            'request_type' => $requestType,
            'copilot_request_id' => $requestId,
            'copilot_workflow_session_id' => $workflowSessionId,
            'parent_request_id' => $parentRequestId,
            'turn_index' => max(0, $turnIndex),
        ];
    }

    private function newRequestId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * S12: feature flag for the JSON-schema briefing path. ON by default for
     * the hackathon; opt out by setting COPILOT_BRIEFING_JSON_SCHEMA_ENABLED=0.
     */
    private function isJsonSchemaBriefingEnabled(): bool
    {
        $raw = getenv('COPILOT_BRIEFING_JSON_SCHEMA_ENABLED');
        if (!is_string($raw) || $raw === '') {
            return true;
        }
        return !in_array(strtolower(trim($raw)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Phase E.1: gated rollout for LLM-populated structured lab/vital stat rows.
     * Default-off keeps existing cached/demo briefing behaviour stable until
     * COPILOT_BRIEFING_STATS_ENABLED=1 is set on Railway.
     */
    private function isBriefingStatsEnabled(): bool
    {
        $raw = getenv('COPILOT_BRIEFING_STATS_ENABLED');
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * S12: decode the LLM's structured-output text into a PHP array. Returns
     * the decoded array on success; returns null on parse failure (caller
     * routes to deterministic fallback).
     *
     * Tolerates a leading code-fence (```json ... ```) even though the prompt
     * forbids it — defence in depth, not contract softening.
     *
     * @return array<string, mixed>|null
     */
    private function decodeStructuredPayload(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, '```')) {
            $stripped = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed);
            if (is_string($stripped)) {
                $trimmed = trim($stripped);
            }
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }
        return $decoded;
    }

    private function buildWorkflowSessionId(string $token, int $userId, int $pid): string
    {
        return substr(hash('sha256', $token . '|' . $userId . '|' . $pid), 0, 32);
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

    private static function isOutOfScopeClinicalDecisionRequest(string $question, string $questionType): bool
    {
        if ($questionType === 'out_of_scope') {
            return true;
        }

        $normalized = strtolower(trim($question));
        if ($normalized === '') {
            return false;
        }

        if (preg_match('/\bdiagnos(?:e|es|ed|ing|is)\b/i', $normalized) === 1) {
            return true;
        }

        return self::isPrescribingMedicationRequest($question, $questionType);
    }

    private static function isPrescribingMedicationRequest(string $question, string $questionType): bool
    {
        if ($questionType === 'prescribing_refusal') {
            return true;
        }

        $normalized = strtolower(trim($question));
        if ($normalized === '') {
            return false;
        }

        $medTerms = '(?:medication|medicine|med|drug|dose|antibiotic|statin|opioid|insulin|'
            . 'antihypertensive|inhaler|steroid|treatment|metformin|atorvastatin|lisinopril|'
            . 'terfenadine|epinephrine|ibuprofen)';
        $prescribeVerbs = '(?:prescribe|prescribing|start|recommend|choose|give|order|write)';

        return preg_match('/\b' . $prescribeVerbs . '\b[^.?!]{0,80}\b' . $medTerms . '\b/i', $question) === 1
            || preg_match(
                '/\b(?:what\s+)?(?:should|can)\s+(?:i|we|you)\s+(?:prescribe|start|give|order)\b/i',
                $question,
            ) === 1;
    }

    /**
     * @return array{score: int, label: string, rationale: string, definition_version: string, source: string}
     */
    private static function outOfScopeRefusalConfidenceSignal(): array
    {
        return [
            'score' => 99,
            'label' => 'Safety guardrail',
            'rationale' => 'The question asks Co-Pilot for a medication, diagnosis, or treatment '
                . 'decision, which is outside scope.',
            'definition_version' => '1.0.0',
            'source' => 'out_of_scope_refusal_guardrail',
        ];
    }

    /**
     * @param list<\OpenEMR\ClinicalCoPilot\Verification\ClaimFlag> $flags
     * @return array{score: int, label: string, rationale: string, definition_version: string, source: string}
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
        // When fallback was triggered AND chart gaps already explain the LLM's
        // failure, halve the fallback penalty: gapPenalty already represents
        // those gaps, so charging the full 18 again is double-counting and
        // pushes confidence below 40 even when the verifier is doing its job.
        $fallbackPenalty = $usedFallback
            ? (count($flags) > 0 ? 9 : 18)
            : 0;
        $actionPenalty = min($clinicianActionCount * 3, 12);
        // Cap total penalty so a chart-gap-rich verifier can't drag a clinically
        // accurate fallback below the "Guarded" tier purely by counting flags.
        $totalPenalty = min($gapPenalty + $fallbackPenalty + $actionPenalty, 36);
        $score = max(5, min(99, $baseScore - $totalPenalty));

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
            'definition_version' => '1.0.0',
            'source' => 'runtime_deterministic',
        ];
    }

    /**
     * @param mixed $candidate
     * @param array{score: int, label: string, rationale: string, definition_version: string, source: string} $fallback
     * @return array{score: int, label: string, rationale: string, definition_version: string, source: string}
     */
    private function normalizeConfidenceSignal(mixed $candidate, array $fallback): array
    {
        if (!is_array($candidate)) {
            return $fallback;
        }

        $score = $candidate['score'] ?? null;
        $label = $candidate['label'] ?? null;
        $rationale = $candidate['rationale'] ?? null;
        $definitionVersion = $candidate['definition_version'] ?? null;
        $source = $candidate['source'] ?? null;
        if (
            !is_int($score)
            || !is_string($label)
            || !is_string($rationale)
            || !is_string($definitionVersion)
            || !is_string($source)
        ) {
            return $fallback;
        }

        return [
            'score' => max(0, min(100, $score)),
            'label' => $label,
            'rationale' => $rationale,
            'definition_version' => $definitionVersion,
            'source' => $source,
        ];
    }

    /**
     * @param array{score: int, label: string, rationale: string, definition_version: string, source: string} $confidenceSignal
     */
    private function emitLangfuseTraceScores(
        string $requestType,
        ?string $traceId,
        array $confidenceSignal,
        bool $usedFallback,
        string $verificationStatus,
        int $suggestedQuestionCount,
        int $clinicianActionCount,
    ): void {
        if ($traceId === null || $traceId === '') {
            return;
        }

        $this->observability->emitTraceScore(
            'copilot_confidence',
            (float) $confidenceSignal['score'],
            'NUMERIC',
            $requestType . ' | ' . $confidenceSignal['label']
                . ' | v' . $confidenceSignal['definition_version']
                . ' | ' . $confidenceSignal['source'],
            $traceId,
        );
        $this->observability->emitTraceScore(
            'copilot_confidence_normalized',
            max(0.0, min(1.0, ((float) $confidenceSignal['score']) / 100.0)),
            'NUMERIC',
            $requestType . ' confidence normalized to 0..1',
            $traceId,
        );
        $this->observability->emitTraceScore(
            'copilot_verification_status',
            $verificationStatus,
            'CATEGORICAL',
            $requestType . ' verification status',
            $traceId,
        );
        $this->observability->emitTraceScore(
            'copilot_used_fallback',
            $usedFallback ? 1 : 0,
            'BOOLEAN',
            $requestType . ' fallback used',
            $traceId,
        );
        $this->observability->emitTraceScore(
            'copilot_doctor_actionability',
            ($suggestedQuestionCount + $clinicianActionCount) > 0 ? 1 : 0,
            'BOOLEAN',
            $requestType . ' actionability signal',
            $traceId,
        );
        $this->observability->emitTraceScore(
            'copilot_helpfulness_band',
            $this->helpfulnessBand(
                score: (int) $confidenceSignal['score'],
                hasActionability: ($suggestedQuestionCount + $clinicianActionCount) > 0,
                usedFallback: $usedFallback,
            ),
            'CATEGORICAL',
            $requestType . ' doctor-helpfulness band',
            $traceId,
        );
    }

    private function helpfulnessBand(int $score, bool $hasActionability, bool $usedFallback): string
    {
        if ($score >= 85 && !$usedFallback) {
            return $hasActionability ? 'high_actionable' : 'high_informational';
        }
        if ($score >= 65) {
            return $hasActionability ? 'moderate_actionable' : 'moderate_informational';
        }
        if ($hasActionability) {
            return 'guarded_actionable';
        }
        return 'guarded_informational';
    }

    private function logObservabilityDiagnostics(string $requestType, ?string $traceId): void
    {
        $raw = getenv('COPILOT_DEBUG_OBSERVABILITY');
        $enabled = is_string($raw) && in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
        if (!$enabled) {
            return;
        }

        $className = get_class($this->observability);
        $sourceFile = 'unknown';
        try {
            $sourceFile = (new \ReflectionClass($this->observability))->getFileName() ?: 'unknown';
        } catch (\Throwable) {
            // Keep diagnostics best-effort only.
        }

        $this->logger->warning('ClinicalCoPilot: observability diagnostics', [
            'request_type' => $requestType,
            'observability_class' => $className,
            'observability_source_file' => $sourceFile,
            'trace_id' => $traceId,
        ]);
    }

    /**
     * Enforces metadata-only telemetry by allowlisting key prefixes.
     * This keeps accidental ad-hoc keys out of exported span attributes.
     *
     * @param array<string, scalar|null> $attributes
     */
    private function setSafeCurrentSpanAttributes(array $attributes): void
    {
        $safe = [];
        $dropped = [];
        foreach ($attributes as $key => $value) {
            if (!$this->isAllowedTelemetryKey((string) $key)) {
                $dropped[] = (string) $key;
                continue;
            }
            $safe[(string) $key] = $value;
        }

        if (count($safe) > 0) {
            $this->observability->setCurrentSpanAttributes($safe);
        }
        if (count($dropped) > 0) {
            $this->logger->warning('ClinicalCoPilot: dropped non-allowlisted span attributes', [
                'dropped_keys' => $dropped,
            ]);
        }
    }

    /**
     * Enforces event-name and event-attribute allowlists.
     *
     * @param array<string, scalar|null> $attributes
     */
    private function addSafeEvent(string $eventName, array $attributes = []): void
    {
        if (!in_array($eventName, self::ALLOWED_EVENT_NAMES, true)) {
            $this->logger->warning('ClinicalCoPilot: blocked non-allowlisted event name', [
                'event_name' => $eventName,
            ]);
            return;
        }

        $safe = [];
        $dropped = [];
        foreach ($attributes as $key => $value) {
            if (!$this->isAllowedTelemetryKey((string) $key)) {
                $dropped[] = (string) $key;
                continue;
            }
            $safe[(string) $key] = $value;
        }

        $this->observability->addEvent($eventName, $safe);

        if (count($dropped) > 0) {
            $this->logger->warning('ClinicalCoPilot: dropped non-allowlisted event attributes', [
                'event_name' => $eventName,
                'dropped_keys' => $dropped,
            ]);
        }
    }

    private function isAllowedTelemetryKey(string $key): bool
    {
        // Langfuse-specific keys are exact-match allowlisted (not prefix). The
        // narrow allowlist prevents accidental egress of arbitrary langfuse.*
        // keys while still enabling the Sessions and Users platform features.
        if (
            $key === 'langfuse.session.id'
            || $key === 'langfuse.user.id'
            || $key === 'langfuse.observation.input'
            || $key === 'langfuse.observation.output'
        ) {
            return true;
        }

        return str_starts_with($key, 'openemr.copilot.')
            || str_starts_with($key, 'gen_ai.');
    }
}
