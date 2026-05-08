<?php

/**
 * CoPilotW2Supervisor — PHP-native supervisor for the W2 worker graph.
 *
 * Implements W2_ARCHITECTURE.md §5 with the explicit handoff structure the
 * spec requires: extraction → (conditional) retrieval → synthesis → critic.
 * Every handoff is a Langfuse child span under the parent `w2.supervisor`
 * span.
 *
 * **Worker graph (4 nodes):**
 *   1. Extractor worker  — intake-document PDF extraction (w2.extractor span)
 *   2. Retriever worker  — BM25 + Haiku-rerank evidence retrieval (w2.retriever span)
 *   3. Synthesizer       — final briefing generation (w2.synthesis span)
 *   4. Critic node       — wraps PostGenerationValidator, emits w2.critic span
 *                          (wired via {@see CriticPort}; dispatched after synthesis)
 *
 * **Iteration cap (D16) is structural, not runtime.** The supervisor has no
 * `while` loop. The route shape is fully determined by `SupervisorContext`
 * inputs and a single `if`/`match` block for the conditional retrieval.
 * The maximum number of LLM-invoking handoffs per request is therefore
 * bounded by the source code itself — extraction (≤1 per doc, but the
 * supervisor processes a bounded list passed in), retrieval (≤1), synthesis
 * (always 1). The critic node does NOT consume an LLM call (deterministic
 * rule evaluation only), so adding it does not increment the D16 cap.
 * Adding a fourth LLM-invoking step requires adding a new RoutingDecision
 * case AND a new dispatch site, which is reviewable as one structural change.
 *
 * **PHI discipline.** Span attributes carry only metadata: handoff type,
 * decision reason (closed enum), latency, document/fact counts. Doctor
 * questions are present on the supervisor's input but never traverse into
 * span attributes — only a SHA-256-truncated hash is recorded for trace
 * correlation. Extracted values, lab results, and chart fragments NEVER
 * enter span attributes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticPort;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticVerdict;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrieverPort;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\BriefingSynthesizerInterface;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class CoPilotW2Supervisor
{
    /**
     * Hard upper bound on LLM-invoking handoffs per request. Enforced
     * structurally by the run() method; this constant is asserted in the
     * isolated test suite as a documentation of the invariant.
     */
    public const MAX_LLM_CALLS_PER_REQUEST = 3;

    /**
     * The Langfuse parent span name that brackets one supervisor run.
     * Children are produced by RoutingDecision::childSpanName().
     */
    public const PARENT_SPAN_NAME = 'w2.supervisor';

    private const OUT_OF_SCOPE_REFUSAL_TEXT =
        "I'm not able to help with that request because it is outside the scope of the Clinical Co-Pilot. "
        . 'I can help summarize chart facts, surface relevant guideline passages, and show cited '
        . 'patient-history findings for you to review.';

    public function __construct(
        private readonly IntakeExtractorPort $extractor,
        private readonly EvidenceRetrieverPort $retriever,
        private readonly BriefingSynthesizerInterface $synthesizer,
        private readonly ObservabilityServiceInterface $observability,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        // Critic is last to minimise call-site churn; existing wiring that
        // passes positional args still compiles — only named-argument callers
        // need updating when the logic phase wires a real CriticAdapter.
        private readonly CriticPort $critic,
    ) {
    }

    /**
     * Executes one supervisor turn. Always wraps the run in a
     * `w2.supervisor` parent span; emits child spans for every handoff
     * (extractor, retriever, synthesis).
     *
     * @return SupervisorRunResult Outcome of the run including the rendered
     *                             briefing, the retriever output (when used),
     *                             and the ordered handoff trail used by the
     *                             eval harness and tests to assert routing.
     */
    public function run(SupervisorContext $context): SupervisorRunResult
    {
        // The parent span owns the handoff trail; nested calls under it become
        // child spans through the observability service. Returning the result
        // through the trace callback keeps the span boundary tight around
        // the actual work. The trace() return type is `mixed` (it must accept
        // any callable result); we narrow back to SupervisorRunResult with an
        // assert because the callback unconditionally returns one.
        $traced = $this->observability->trace(
            self::PARENT_SPAN_NAME,
            function () use ($context): SupervisorRunResult {
                return $this->dispatch($context);
            },
            [
                'openemr.copilot.w2.pid'                => $context->pid,
                'openemr.copilot.w2.has_question'       => $context->hasDoctorQuestion(),
                'openemr.copilot.w2.has_abnormal_labs'  => $context->hasAbnormalChartLabs,
                'openemr.copilot.w2.unextracted_count'  => count($context->unextractedDocuments),
                'openemr.copilot.w2.just_uploaded_doc'  => $context->justUploadedDocId ?? 0,
                'openemr.copilot.w2.question_type'      => $context->questionType ?? '',
                'openemr.copilot.w2.question_hash'      => $this->questionHash($context->doctorQuestion),
            ],
        );
        assert($traced instanceof SupervisorRunResult);
        return $traced;
    }

    /**
     * The structurally bounded routing core. Strictly sequential; no loops
     * other than a foreach over the caller-supplied document list (whose
     * length is itself an input bound, not an emergent runtime quantity).
     *
     * Order is fixed:
     *   1. Extraction handoff (always logged; LLM cost iff there are
     *      unextracted docs).
     *   2. Retrieval handoff (always logged; LLM cost iff
     *      requiresGuidelineRetrieval()).
     *   3. Synthesis handoff (always logged; always LLM-costed).
     *
     * @return SupervisorRunResult
     */
    private function dispatch(SupervisorContext $context): SupervisorRunResult
    {
        /** @var list<HandoffEvent> $handoffs */
        $handoffs = [];

        if ($this->determineRetrievalDecision($context) === RoutingDecision::REFUSE_OUT_OF_SCOPE) {
            return $this->dispatchOutOfScopeRefusal($context);
        }

        // ------------------------------------------------------------------
        // Step 1: extraction handoff
        // ------------------------------------------------------------------
        $extractionDecision = count($context->unextractedDocuments) > 0
            ? RoutingDecision::EXTRACTION_DOCS_PENDING
            : RoutingDecision::EXTRACTION_ALL_CACHED;

        $extractionStart = $this->nowMs();
        /** @var list<ExtractedFacts> $extractedFacts */
        $extractedFacts = [];

        if ($extractionDecision === RoutingDecision::EXTRACTION_DOCS_PENDING) {
            $tracedFacts = $this->observability->trace(
                $extractionDecision->childSpanName(),
                function () use ($context): array {
                    /** @var list<ExtractedFacts> $facts */
                    $facts = [];
                    foreach ($context->unextractedDocuments as $doc) {
                        $facts[] = $this->extractor->extract(
                            filePath: $doc->filePath,
                            docType: $doc->docType,
                            documentId: $doc->documentId,
                            pid: $context->pid,
                        );
                    }
                    // Emit one aggregated GENERATION observation per extraction
                    // span. Langfuse shows cost only for generation-type events,
                    // not span-type events. We aggregate across docs in the same
                    // span to avoid per-doc noise when a batch of docs is extracted.
                    // PHI-safe: model name + token counts + latency only (D12).
                    $aggInput    = 0;
                    $aggOutput   = 0;
                    $aggCost     = 0.0;
                    $aggLatency  = 0.0;
                    $modelId     = '';
                    $nonCacheHit = false;
                    foreach ($facts as $f) {
                        if (!$f->cacheHit) {
                            $aggInput   += $f->inputTokens;
                            $aggOutput  += $f->outputTokens;
                            $aggCost    += $f->costUsd;
                            $aggLatency += $f->latencyMs;
                            $nonCacheHit = true;
                        }
                        if ($modelId === '' && $f->modelId !== '') {
                            $modelId = $f->modelId;
                        }
                    }
                    if ($nonCacheHit && $modelId !== '') {
                        $this->observability->emitGeneration(
                            name: 'w2.extractor.llm',
                            model: $modelId,
                            inputTokens: $aggInput,
                            outputTokens: $aggOutput,
                            latencyMs: $aggLatency,
                            costUsd: $aggCost,
                        );
                    }
                    return $facts;
                },
                [
                    'openemr.copilot.w2.handoff_type'    => $extractionDecision->targetWorker(),
                    'openemr.copilot.w2.decision_reason' => $extractionDecision->value,
                    'openemr.copilot.w2.documents'       => count($context->unextractedDocuments),
                ],
            );
            assert(is_array($tracedFacts));
            /** @var list<ExtractedFacts> $tracedFacts */
            $extractedFacts = $tracedFacts;
        }

        $handoffs[] = new HandoffEvent(
            parentSpanName: self::PARENT_SPAN_NAME,
            childSpanName: $extractionDecision->childSpanName(),
            decision: $extractionDecision,
            latencyMs: $this->nowMs() - $extractionStart,
            downstreamSpanId: $this->observability->currentTraceId(),
            documentsProcessed: count($context->unextractedDocuments),
            factsProduced: $this->totalFactCount($extractedFacts),
        );

        $this->logHandoff($handoffs[count($handoffs) - 1]);

        // ------------------------------------------------------------------
        // Step 2: retrieval handoff (conditional, but always logged)
        //
        // Priority order (highest to lowest):
        //   1. RETRIEVAL_ABNORMAL_VALUES — chart contains flagged lab abnormalities.
        //   2. RETRIEVAL_DOCTOR_QUESTION — physician typed an explicit question.
        //   3. RETRIEVAL_NEW_EXTRACTION  — new facts were just extracted in this
        //      turn (factCount > 0), so we fetch guidelines to give synthesis
        //      clinical evidence context even on extraction-only flows.
        //   4. RETRIEVAL_SKIPPED         — nothing to retrieve against (no new
        //      facts, no abnormal chart labs, no doctor question).
        // ------------------------------------------------------------------
        $retrievalDecision = $this->determineRetrievalDecision($context);

        $retrievalStart = $this->nowMs();
        $retrievalResult = null;

        if ($this->shouldRunRetriever($retrievalDecision)) {
            $query = $this->buildRetrievalQuery($context, $extractedFacts);
            $tracedRetrieval = $this->observability->trace(
                $retrievalDecision->childSpanName(),
                function () use ($query, $extractedFacts, $retrievalDecision, $context): EvidenceRetrievalBatch {
                    $batch = $this->retriever->retrieve(
                        query: $query,
                        extractedFacts: $extractedFacts,
                        pid: self::patientFactPid($retrievalDecision, $context),
                    );
                    // Emit a GENERATION observation for the Haiku rerank LLM call.
                    // PHI-safe: model name + token counts + latency only (D12).
                    if ($batch->modelId !== '' && ($batch->inputTokens + $batch->outputTokens) > 0) {
                        $this->observability->emitGeneration(
                            name: 'w2.retriever.llm',
                            model: $batch->modelId,
                            inputTokens: $batch->inputTokens,
                            outputTokens: $batch->outputTokens,
                            latencyMs: $batch->latencyMs,
                            costUsd: $batch->costUsd,
                        );
                    }
                    return $batch;
                },
                [
                    'openemr.copilot.w2.handoff_type'    => $retrievalDecision->targetWorker(),
                    'openemr.copilot.w2.decision_reason' => $retrievalDecision->value,
                ],
            );
            assert($tracedRetrieval instanceof EvidenceRetrievalBatch);
            $retrievalResult = $tracedRetrieval;
        }

        $handoffs[] = new HandoffEvent(
            parentSpanName: self::PARENT_SPAN_NAME,
            childSpanName: $retrievalDecision->childSpanName(),
            decision: $retrievalDecision,
            latencyMs: $this->nowMs() - $retrievalStart,
            downstreamSpanId: $this->observability->currentTraceId(),
            documentsProcessed: 0,
            factsProduced: $retrievalResult?->chunkCount() ?? 0,
        );

        $this->logHandoff($handoffs[count($handoffs) - 1]);

        // ------------------------------------------------------------------
        // Step 3: synthesis handoff (always)
        // ------------------------------------------------------------------
        $synthesisDecision = RoutingDecision::SYNTHESIS_READY_TO_ANSWER;
        $synthesisStart = $this->nowMs();

        $tracedSynthesis = $this->observability->trace(
            $synthesisDecision->childSpanName(),
            function () use ($context, $extractedFacts, $retrievalResult): SynthesisResult {
                $result = $this->synthesizer->synthesize(
                    pid: $context->pid,
                    doctorQuestion: $context->doctorQuestion,
                    extractedFacts: $extractedFacts,
                    retrieval: $retrievalResult,
                    verifiedBundle: $context->verifiedBundle,
                );
                // Emit a GENERATION observation for the synthesis LLM call.
                // PHI-safe: model name + token counts + latency only (D12).
                if ($result->modelId !== '' && ($result->inputTokens + $result->outputTokens) > 0) {
                    $this->observability->emitGeneration(
                        name: 'w2.synthesis.llm',
                        model: $result->modelId,
                        inputTokens: $result->inputTokens,
                        outputTokens: $result->outputTokens,
                        latencyMs: $result->latencyMs,
                        costUsd: $result->costUsd,
                    );
                }
                return $result;
            },
            [
                'openemr.copilot.w2.handoff_type'    => $synthesisDecision->targetWorker(),
                'openemr.copilot.w2.decision_reason' => $synthesisDecision->value,
            ],
        );
        assert($tracedSynthesis instanceof SynthesisResult);
        $synthesis = $tracedSynthesis;

        $handoffs[] = new HandoffEvent(
            parentSpanName: self::PARENT_SPAN_NAME,
            childSpanName: $synthesisDecision->childSpanName(),
            decision: $synthesisDecision,
            latencyMs: $this->nowMs() - $synthesisStart,
            downstreamSpanId: $this->observability->currentTraceId(),
            documentsProcessed: 0,
            factsProduced: 1,
        );

        $this->logHandoff($handoffs[count($handoffs) - 1]);

        $verdict = $this->runCriticHandoff(
            synthesis: $synthesis,
            context: $context,
            handoffs: $handoffs,
            retrievedCitationIds: self::retrievedCitationIds($retrievalResult),
        );
        $synthesis = $this->applyCriticFallback($synthesis, $verdict);

        return $this->finalizeSupervisorResult($synthesis, $extractedFacts, $retrievalResult, $handoffs);
    }

    private function dispatchOutOfScopeRefusal(SupervisorContext $context): SupervisorRunResult
    {
        /** @var list<HandoffEvent> $handoffs */
        $handoffs = [];
        $decision = RoutingDecision::REFUSE_OUT_OF_SCOPE;
        $started = $this->nowMs();

        $synthesis = new SynthesisResult(
            briefingText: self::OUT_OF_SCOPE_REFUSAL_TEXT,
            modelId:      '',
            latencyMs:    0.0,
            inputTokens:  0,
            outputTokens: 0,
            costUsd:      0.0,
            usedFallback: true,
        );

        $handoffs[] = new HandoffEvent(
            parentSpanName: self::PARENT_SPAN_NAME,
            childSpanName: $decision->childSpanName(),
            decision: $decision,
            latencyMs: $this->nowMs() - $started,
            downstreamSpanId: $this->observability->currentTraceId(),
            documentsProcessed: 0,
            factsProduced: 0,
        );
        $this->logHandoff($handoffs[count($handoffs) - 1]);

        $verdict = $this->runCriticHandoff(
            synthesis: $synthesis,
            context: $context,
            handoffs: $handoffs,
            shortCircuitedRefusal: true,
        );
        $synthesis = $this->applyCriticFallback($synthesis, $verdict);

        return $this->finalizeSupervisorResult($synthesis, [], null, $handoffs);
    }

    /**
     * @param list<HandoffEvent> $handoffs
     * @param list<string>       $retrievedCitationIds
     */
    private function runCriticHandoff(
        SynthesisResult $synthesis,
        SupervisorContext $context,
        array &$handoffs,
        array $retrievedCitationIds = [],
        bool $shortCircuitedRefusal = false,
    ): CriticVerdict {
        $criticDecision = RoutingDecision::CRITIC_RAN;
        $criticStart    = $this->nowMs();

        /** @var CriticVerdict $verdict */
        $verdict = $this->observability->trace(
            $criticDecision->childSpanName(),
            function () use (
                $synthesis,
                $context,
                $retrievedCitationIds,
                $criticStart,
                $shortCircuitedRefusal,
            ): CriticVerdict {
                $v = $this->critic->inspect(
                    synthesis: $synthesis,
                    context: $context,
                    retrievedCitationIds: $retrievedCitationIds,
                );

                $criticInnerLatency = $this->nowMs() - $criticStart;
                $this->observability->setCurrentSpanAttributes([
                    'openemr.copilot.critic.passed'                    => $v->passed,
                    'openemr.copilot.critic.rules_run'                 => true,
                    'openemr.copilot.critic.short_circuited_refusal'   => $shortCircuitedRefusal,
                    'openemr.copilot.critic.violations'                => count($v->violationCodes),
                    'openemr.copilot.critic.violation_codes'           => implode(',', $v->violationCodes),
                    'openemr.copilot.critic.latency_ms'                => round($criticInnerLatency, 3),
                ]);

                return $v;
            },
            [
                'openemr.copilot.w2.handoff_type'    => $criticDecision->targetWorker(),
                'openemr.copilot.w2.decision_reason' => $criticDecision->value,
            ],
        );

        $handoffs[] = new HandoffEvent(
            parentSpanName: self::PARENT_SPAN_NAME,
            childSpanName: $criticDecision->childSpanName(),
            decision: $criticDecision,
            latencyMs: $this->nowMs() - $criticStart,
            downstreamSpanId: $this->observability->currentTraceId(),
            documentsProcessed: 0,
            factsProduced: 0,
        );

        $this->logHandoff($handoffs[count($handoffs) - 1]);

        return $verdict;
    }

    private function applyCriticFallback(SynthesisResult $synthesis, CriticVerdict $verdict): SynthesisResult
    {
        if ($verdict->passed) {
            return $synthesis;
        }

        $fallbackText = $verdict->deterministicFallbackText
            ?? 'Pre-visit briefing unavailable. Review chart data directly and document findings after the visit.';

        return new SynthesisResult(
            briefingText: $fallbackText,
            modelId:      $synthesis->modelId,
            latencyMs:    $synthesis->latencyMs,
            inputTokens:  $synthesis->inputTokens,
            outputTokens: $synthesis->outputTokens,
            costUsd:      $synthesis->costUsd,
            usedFallback: true,
        );
    }

    /**
     * @param list<ExtractedFacts> $extractedFacts
     * @param list<HandoffEvent>   $handoffs
     */
    private function finalizeSupervisorResult(
        SynthesisResult $synthesis,
        array $extractedFacts,
        ?EvidenceRetrievalBatch $retrievalResult,
        array $handoffs,
    ): SupervisorRunResult {
        $llmCalls = $this->countLlmCalls($handoffs);
        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.w2.llm_call_count' => $llmCalls,
            'openemr.copilot.w2.handoff_count'  => count($handoffs),
        ]);
        if ($llmCalls > self::MAX_LLM_CALLS_PER_REQUEST) {
            throw new \LogicException(
                'CoPilotW2Supervisor: D16 invariant violated — '
                . $llmCalls . ' LLM calls > cap of ' . self::MAX_LLM_CALLS_PER_REQUEST
            );
        }

        return new SupervisorRunResult(
            synthesis: $synthesis,
            extractedFacts: $extractedFacts,
            retrieval: $retrievalResult,
            handoffs: $handoffs,
        );
    }

    /**
     * @return list<string>
     */
    private static function retrievedCitationIds(?EvidenceRetrievalBatch $retrievalResult): array
    {
        if ($retrievalResult === null || $retrievalResult->chunkCount() === 0) {
            return [];
        }

        $citationIds = [];
        foreach ($retrievalResult->chunks as $chunk) {
            $pageOrSection = self::chunkString($chunk, 'page_or_section');
            if ($pageOrSection !== '') {
                $citationIds[] = $pageOrSection;
                continue;
            }

            $chunkId = $chunk['chunk_id'] ?? $chunk['id'] ?? null;
            if (is_scalar($chunkId) && (string) $chunkId !== '') {
                $citationIds[] = (string) $chunkId;
                $citationIds[] = 'chunk-' . (string) $chunkId;
            }
        }

        return array_values(array_unique($citationIds));
    }

    /**
     * @param array<string, mixed> $chunk
     */
    private static function chunkString(array $chunk, string $key): string
    {
        $value = $chunk[$key] ?? '';
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function determineRetrievalDecision(SupervisorContext $context): RoutingDecision
    {
        if (!$context->hasDoctorQuestion()) {
            return RoutingDecision::RETRIEVAL_NONE;
        }

        $question = (string) $context->doctorQuestion;
        $questionType = $context->questionType !== null ? trim($context->questionType) : null;
        $decision = match ($questionType) {
            'lab_trend' => preg_match('/\bis\b|\bshould\b|\bnormal\b|\bin range\b|\bconcerning\b/i', $question) === 1
                ? RoutingDecision::RETRIEVAL_GUIDELINES_ONLY
                : RoutingDecision::RETRIEVAL_NONE,
            'meds_adherence',
            'prescribing_refusal' => RoutingDecision::RETRIEVAL_GUIDELINES_ONLY,
            'top_risk' => RoutingDecision::RETRIEVAL_BOTH,
            'out_of_scope' => RoutingDecision::REFUSE_OUT_OF_SCOPE,
            'free_text',
            null => RoutingDecision::RETRIEVAL_BOTH,
            default => RoutingDecision::RETRIEVAL_BOTH,
        };

        if (
            $context->hasAbnormalChartLabs
            && $decision === RoutingDecision::RETRIEVAL_NONE
        ) {
            return RoutingDecision::RETRIEVAL_GUIDELINES_ONLY;
        }

        return $decision;
    }

    private function shouldRunRetriever(RoutingDecision $decision): bool
    {
        return match ($decision) {
            RoutingDecision::RETRIEVAL_ABNORMAL_VALUES,
            RoutingDecision::RETRIEVAL_DOCTOR_QUESTION,
            RoutingDecision::RETRIEVAL_NEW_EXTRACTION,
            RoutingDecision::RETRIEVAL_GUIDELINES_ONLY,
            RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY,
            RoutingDecision::RETRIEVAL_BOTH => true,
            RoutingDecision::EXTRACTION_DOCS_PENDING,
            RoutingDecision::EXTRACTION_ALL_CACHED,
            RoutingDecision::RETRIEVAL_SKIPPED,
            RoutingDecision::RETRIEVAL_NONE,
            RoutingDecision::REFUSE_OUT_OF_SCOPE,
            RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
            RoutingDecision::CRITIC_RAN => false,
        };
    }

    private static function patientFactPid(RoutingDecision $decision, SupervisorContext $context): ?int
    {
        return match ($decision) {
            RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY,
            RoutingDecision::RETRIEVAL_BOTH => $context->pid,
            default => null,
        };
    }

    /**
     * Builds the retrieval query string. When the doctor asked an explicit
     * question, that is the query; otherwise the query is synthesised from
     * the patient's freshly-extracted abnormal facts so the BM25 pass has
     * something tokenisable. Pure function over the inputs.
     *
     * @param list<ExtractedFacts> $extractedFacts
     */
    private function buildRetrievalQuery(
        SupervisorContext $context,
        array $extractedFacts,
    ): string {
        if ($context->hasDoctorQuestion()) {
            // Already non-null and non-empty per hasDoctorQuestion().
            return (string) $context->doctorQuestion;
        }
        // Abnormal-labs path: build a query from lab test names so BM25 can
        // pull guideline chunks for the abnormal markers without exposing
        // patient identifiers. Names only, no values.
        $names = [];
        foreach ($extractedFacts as $facts) {
            if ($facts->docType !== ExtractedFacts::DOC_TYPE_LAB_PDF) {
                continue;
            }
            foreach ($facts->labTests() as $test) {
                $name = $test['test_name'] ?? null;
                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
            }
        }
        return $names === []
            ? 'preventive care guidelines for adult patient'
            : implode(' ', array_unique($names));
    }

    /**
     * Returns the SHA-256 hex digest (truncated to 12 chars) of the doctor
     * question, or null when there is no question. Hash-only so trace
     * attributes never carry the raw question text.
     */
    private function questionHash(?string $question): ?string
    {
        if ($question === null || trim($question) === '') {
            return null;
        }
        return substr(hash('sha256', $question), 0, 12);
    }

    /**
     * Counts handoffs that consume an LLM call. Used both for span tagging
     * and the D16 defensive guard at the end of dispatch().
     *
     * @param list<HandoffEvent> $handoffs
     */
    private function countLlmCalls(array $handoffs): int
    {
        $count = 0;
        foreach ($handoffs as $h) {
            if ($h->decision->consumesLlmCall()) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param list<ExtractedFacts> $facts
     */
    private function totalFactCount(array $facts): int
    {
        $total = 0;
        foreach ($facts as $f) {
            $total += $f->factCount;
        }
        return $total;
    }

    private function logHandoff(HandoffEvent $event): void
    {
        $this->logger->info('W2: supervisor.handoff', [
            'parent_span'      => $event->parentSpanName,
            'child_span'       => $event->childSpanName,
            'decision_reason'  => $event->decision->value,
            'latency_ms'       => round($event->latencyMs, 3),
            'documents'        => $event->documentsProcessed,
            'facts'            => $event->factsProduced,
            'consumes_llm'     => $event->decision->consumesLlmCall(),
        ]);
    }

    private function nowMs(): float
    {
        return (float) $this->clock->now()->format('U.u') * 1000.0;
    }
}
