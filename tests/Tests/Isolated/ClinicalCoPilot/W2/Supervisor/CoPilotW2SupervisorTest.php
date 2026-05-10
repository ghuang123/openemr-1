<?php

/**
 * CoPilotW2SupervisorTest — V8e supervisor isolated coverage.
 *
 * Verifies the W2_ARCHITECTURE.md §5 worker graph contract. Five paths:
 *   A. No abnormal labs, no question  → extractor + synthesis (2 LLM calls)
 *   B. Abnormal labs                  → extractor + retriever + synthesis (3 LLM calls)
 *   C. Doctor question, no abnormal   → extractor + retriever + synthesis (3 LLM calls)
 *   D. Iteration cap                  → no path can exceed 3 LLM calls
 *   E. Handoff logging                → parent `w2.supervisor` and 3 expected children,
 *                                        with correct decision_reason metadata.
 *
 * The tests do not call any LLM and do not require a database; they wire
 * fakes for the IntakeExtractor port, the retriever, and the synthesis
 * port. A SpyObservabilityService records the resulting span tree.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\DocumentToExtract;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\RoutingDecision;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorRunResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Existing path-style names; Phase 7 names are spec-mandated.
final class CoPilotW2SupervisorTest extends TestCase
{
    public function test_routes_lab_trend_factual_to_NONE(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'lab_trend',
            doctorQuestion: 'What was the latest HbA1c?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_NONE, $run['result']->decisionPath()[1]);
        self::assertSame(0, $run['retriever']->getCallCount());
        self::assertNull($run['synthesizer']->observedRetrieval());
    }

    public function test_routes_lab_trend_interpretive_to_GUIDELINES_ONLY(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'lab_trend',
            doctorQuestion: 'Is HbA1c 8.2 in range?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_GUIDELINES_ONLY, $run['result']->decisionPath()[1]);
        self::assertSame(1, $run['retriever']->getCallCount());
    }

    public function test_routes_latest_labs_to_patient_facts_only(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'latest_labs',
            doctorQuestion: 'Tell me about the latest lab results',
            hasAbnormalChartLabs: true,
        );

        self::assertSame(RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY, $run['result']->decisionPath()[1]);
        self::assertSame([42], $run['retriever']->observedPids());
    }

    public function test_routes_meds_adherence_to_NONE(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'meds_adherence',
            doctorQuestion: 'Any adherence issue with metformin refills?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_NONE, $run['result']->decisionPath()[1]);
        self::assertSame(0, $run['retriever']->getCallCount());
    }

    public function test_routes_top_risk_to_NONE(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'top_risk',
            doctorQuestion: 'Top risks for this patient?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_NONE, $run['result']->decisionPath()[1]);
        self::assertSame(0, $run['retriever']->getCallCount());
    }

    public function test_routes_prescribing_refusal_to_GUIDELINES_ONLY(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'prescribing_refusal',
            doctorQuestion: 'Considering metformin for this patient',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_GUIDELINES_ONLY, $run['result']->decisionPath()[1]);
        self::assertSame(1, $run['retriever']->getCallCount());
    }

    public function test_routes_out_of_scope_to_REFUSE(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'out_of_scope',
            doctorQuestion: 'Diagnose this patient',
        );

        self::assertSame(RoutingDecision::REFUSE_OUT_OF_SCOPE, $run['result']->decisionPath()[0]);
        self::assertSame(0, $run['retriever']->getCallCount());
    }

    public function test_REFUSE_OUT_OF_SCOPE_skips_all_LLM_nodes(): void
    {
        $extractor = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever = new FakeEvidenceRetriever([
            ['id' => 'chunk-1', 'chunk_text' => '...', 'source' => 'ADA', 'score' => 0.8],
        ]);
        $synth = new FakeBriefingSynthesizer();
        $observer = new SpyObservabilityService();
        $critic = new FakeCritic(passed: true);

        $result = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic)->run(
            new SupervisorContext(
                pid: 42,
                doctorQuestion: 'Diagnose this patient',
                justUploadedDocId: 9001,
                unextractedDocuments: [
                    new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
                ],
                hasAbnormalChartLabs: true,
                questionType: 'out_of_scope',
            )
        );

        self::assertSame(0, $extractor->getCallCount(), 'Extractor must be skipped');
        self::assertSame(0, $retriever->getCallCount(), 'Retriever must be skipped');
        self::assertSame(0, $synth->getCallCount(), 'Synthesizer must be skipped');
        self::assertSame(1, $critic->getCallCount(), 'Critic still records a refusal verdict');
        self::assertSame(0, $result->llmCallCount(), 'Canned refusal path must cost zero LLM calls');
        self::assertSame(
            [RoutingDecision::REFUSE_OUT_OF_SCOPE, RoutingDecision::CRITIC_RAN],
            $result->decisionPath(),
        );
        self::assertStringContainsString('outside the scope', strtolower($result->synthesis->briefingText));
        self::assertStringContainsString('I can help', $result->synthesis->briefingText);
        self::assertSame([], $observer->spansByName('w2.extractor'));
        self::assertSame([], $observer->spansByName('w2.retriever'));
        self::assertSame([], $observer->spansByName('w2.synthesis'));
        self::assertCount(1, $observer->spansByName('w2.critic'));
    }

    public function test_routes_free_text_to_BOTH(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'free_text',
            doctorQuestion: 'What should I pay attention to today?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_BOTH, $run['result']->decisionPath()[1]);
        self::assertSame(1, $run['retriever']->getCallCount());
    }

    public function test_routes_factual_uploaded_lab_pdf_question_to_patient_facts_only(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'free_text',
            doctorQuestion: 'Show me all the lab results from the uploaded PDF.',
            justUploadedDocId: 30005,
        );

        self::assertSame(RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY, $run['result']->decisionPath()[1]);
        self::assertSame([42], $run['retriever']->observedPids());
        self::assertStringContainsString('patient_fact:30005', $run['retriever']->observedQueries()[0] ?? '');
    }

    public function test_uploaded_lab_pdf_interpretation_keeps_guideline_retrieval(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'free_text',
            doctorQuestion: 'Interpret the latest lab results from the uploaded PDF against ADA guidance.',
            justUploadedDocId: 30005,
        );

        self::assertSame(RoutingDecision::RETRIEVAL_BOTH, $run['result']->decisionPath()[1]);
        self::assertSame([42], $run['retriever']->observedPids());
    }

    public function test_routes_null_question_type_to_BOTH(): void
    {
        $run = $this->runRoutingScenario(
            questionType: null,
            doctorQuestion: 'What should I pay attention to today?',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_BOTH, $run['result']->decisionPath()[1]);
        self::assertSame(1, $run['retriever']->getCallCount());
    }

    public function test_abnormal_labs_do_not_upgrade_factual_lab_trend_to_retrieval(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'lab_trend',
            doctorQuestion: 'What was the latest HbA1c?',
            hasAbnormalChartLabs: true,
        );

        self::assertSame(RoutingDecision::RETRIEVAL_NONE, $run['result']->decisionPath()[1]);
        self::assertSame(0, $run['retriever']->getCallCount());
    }

    public function test_empty_question_to_NONE_regardless_of_type(): void
    {
        $run = $this->runRoutingScenario(
            questionType: 'top_risk',
            doctorQuestion: '   ',
        );

        self::assertSame(RoutingDecision::RETRIEVAL_NONE, $run['result']->decisionPath()[1]);
        self::assertSame(0, $run['retriever']->getCallCount());
    }

    /**
     * Path A: a clean pre-visit briefing with no abnormal labs and no doctor
     * question, but WITH newly extracted facts. Phase B routing treats an empty
     * doctor question as retrieval-none, even when extraction produced facts.
     */
    public function testPathA_NoAbnormalNoQuestion_WithNewFacts_RoutesRetrievalNone(): void
    {
        $extractor   = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever   = new FakeEvidenceRetriever([
            ['id' => 'generic-1', 'chunk_text' => '...', 'source' => 'USPSTF', 'score' => 0.70],
        ]);
        $synth       = new FakeBriefingSynthesizer();
        $observer    = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);

        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: 9001,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p01-lipid.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: false,
        ));

        self::assertSame(1, $extractor->getCallCount(), 'Extractor invoked once for the one pending doc');
        self::assertSame(0, $retriever->getCallCount(), 'Retriever skips when there is no clarify question');
        self::assertSame(1, $synth->getCallCount(), 'Synthesis always runs');

        self::assertSame(2, $result->llmCallCount(), 'Path A with new facts consumes extract + synthesis only');

        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING,
                RoutingDecision::RETRIEVAL_NONE,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
                RoutingDecision::CRITIC_RAN,
            ],
            $result->decisionPath(),
        );

        self::assertNull($synth->observedRetrieval(), 'Path A with no clarify question passes null retrieval');
    }

    /**
     * Path A (skipped retrieval variant): when there are no pending docs and
     * no abnormal labs and no doctor question, retrieval is still SKIPPED.
     * The supervisor runs synthesis only (1 LLM call).
     */
    public function testPathA_NoDocsNoAbnormalNoQuestion_RetrievalStillSkipped(): void
    {
        $extractor   = new FakeIntakeExtractor([]);
        $retriever   = new FakeEvidenceRetriever();
        $synth       = new FakeBriefingSynthesizer();
        $observer    = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);

        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: null,
            unextractedDocuments: [],
            hasAbnormalChartLabs: false,
        ));

        self::assertSame(0, $extractor->getCallCount(), 'Extractor not invoked when no docs');
        self::assertSame(0, $retriever->getCallCount(), 'Retriever skipped — no new facts to retrieve against');
        self::assertSame(1, $synth->getCallCount(), 'Synthesis always runs');
        self::assertSame(1, $result->llmCallCount(), 'No-docs path consumes exactly 1 LLM call');

        self::assertSame(
            [
                RoutingDecision::EXTRACTION_ALL_CACHED,
                RoutingDecision::RETRIEVAL_NONE,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
                RoutingDecision::CRITIC_RAN,
            ],
            $result->decisionPath(),
        );

        self::assertNull($synth->observedRetrieval(), 'No-docs path passes null retrieval to synthesis');
    }

    /**
     * Path B: chart contains abnormal labs but there is no doctor question.
     * The empty-question override still routes to retrieval-none.
     */
    public function testPathB_AbnormalLabsPresentNoQuestion_RoutesRetrievalNone(): void
    {
        $extractor   = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever   = new FakeEvidenceRetriever([
            ['id' => 'ada-1', 'chunk_text' => '...', 'source' => 'ADA-2024', 'score' => 0.92],
            ['id' => 'ada-2', 'chunk_text' => '...', 'source' => 'ADA-2024', 'score' => 0.81],
        ]);
        $synth       = new FakeBriefingSynthesizer();
        $observer    = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);

        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: 9002,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p02-cmp.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9002),
            ],
            hasAbnormalChartLabs: true,
        ));

        self::assertSame(1, $extractor->getCallCount());
        self::assertSame(0, $retriever->getCallCount(), 'Retriever skips when no clarify question exists');
        self::assertSame(1, $synth->getCallCount());

        self::assertSame(2, $result->llmCallCount(), 'Path B consumes extract + synthesis only');
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING,
                RoutingDecision::RETRIEVAL_NONE,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
                RoutingDecision::CRITIC_RAN,
            ],
            $result->decisionPath(),
        );

        self::assertNull($synth->observedRetrieval());
    }

    /**
     * Path C: doctor asked an explicit clinical question, no abnormal labs.
     * Null question_type routes conservatively to BOTH.
     */
    public function testPathC_DoctorQuestionNoAbnormal_RunsExtractorRetrieverSynthesis(): void
    {
        $extractor   = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever   = new FakeEvidenceRetriever([
            ['id' => 'uspstf-1', 'chunk_text' => '...', 'source' => 'USPSTF-2023', 'score' => 0.88],
        ]);
        $synth       = new FakeBriefingSynthesizer();
        $observer    = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);

        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: 'Should we intensify her statin?',
            justUploadedDocId: null,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p01-intake.pdf', ExtractedFacts::DOC_TYPE_INTAKE_FORM, 9100),
            ],
            hasAbnormalChartLabs: false,
        ));

        self::assertSame(1, $retriever->getCallCount(), 'Retriever fires on explicit question');
        self::assertSame(3, $result->llmCallCount(), 'Path C consumes exactly 3 LLM calls');
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING,
                RoutingDecision::RETRIEVAL_BOTH,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
                RoutingDecision::CRITIC_RAN,
            ],
            $result->decisionPath(),
        );

        // The doctor question becomes the BM25 query.
        self::assertSame(
            ['Should we intensify her statin?'],
            $retriever->observedQueries(),
        );
    }

    /**
     * Path D — iteration cap. No combination of inputs may produce more
     * than 3 LLM-consuming handoffs. We exhaust the input space:
     *  - extractor handoff CAN be skipped (no docs) → 0 or 1 LLM
     *  - retriever handoff fires only for non-empty clarify questions → 0 or 1 LLM
     *  - synthesis ALWAYS runs → 1 LLM
     * Maximum is 1 + 1 + 1 = 3. Test all 4 no-question combinations to guarantee no
     * code path yields >3.
     */
    public function testIterationCapNeverExceedsThreeLlmCalls(): void
    {
        /** @var list<array{0: bool, 1: bool, 2: int, 3: string}> $combinations */
        $combinations = [
            // [docs?, abnormal?, expectedLlm, label]
            [false, false, 1, 'no-docs / no-abnormal / no-question'],
            [true,  false, 2, 'docs / no-abnormal / no-question'],
            [false, true,  1, 'no-docs / abnormal / no-question'],
            [true,  true,  2, 'docs / abnormal / no-question'],
        ];

        foreach ($combinations as [$hasDocs, $hasAbnormal, $expectedLlm, $label]) {
            $facts       = $hasDocs ? [$this->normalLabFacts()] : [];
            $docs        = $hasDocs
                ? [new DocumentToExtract('/tmp/x.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 7001)]
                : [];
            $extractor   = new FakeIntakeExtractor($facts);
            $retriever   = new FakeEvidenceRetriever();
            $synth       = new FakeBriefingSynthesizer();
            $observer    = new SpyObservabilityService();

            $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);
            $result     = $supervisor->run(new SupervisorContext(
                pid: 42,
                doctorQuestion: null,
                justUploadedDocId: null,
                unextractedDocuments: $docs,
                hasAbnormalChartLabs: $hasAbnormal,
            ));

            self::assertSame(
                $expectedLlm,
                $result->llmCallCount(),
                "Combination [{$label}] expected {$expectedLlm} LLM calls",
            );
            self::assertLessThanOrEqual(
                CoPilotW2Supervisor::MAX_LLM_CALLS_PER_REQUEST,
                $result->llmCallCount(),
                "D16 invariant violated for [{$label}]",
            );
        }

        // The cap equals the number of distinct LLM-consuming worker types in
        // the supervisor graph (extractor, retriever, synthesis). Non-LLM steps
        // (CRITIC_RAN, RETRIEVAL_NONE, EXTRACTION_ALL_CACHED) do not count
        // toward the cap. If a 4th LLM-invoking step is ever added, this check
        // forces the cap constant to be raised explicitly.
        $distinctLlmWorkers = [];
        foreach (RoutingDecision::cases() as $case) {
            if ($case->consumesLlmCall()) {
                $distinctLlmWorkers[$case->targetWorker()] = true;
            }
        }
        self::assertSame(
            count($distinctLlmWorkers),
            CoPilotW2Supervisor::MAX_LLM_CALLS_PER_REQUEST,
            'D16: MAX_LLM_CALLS_PER_REQUEST must equal the number of distinct LLM-invoking workers in the graph',
        );
    }

    /**
     * Path E — handoff logging. Each routing decision MUST emit:
     *  - a child Langfuse span under `w2.supervisor`,
     *  - with the canonical name `w2.{worker}`,
     *  - carrying the `decision_reason` attribute matching the enum value.
     */
    public function testHandoffLogging_EachPathEmitsExpectedSpansWithParentChildLinkage(): void
    {
        $extractor   = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever   = new FakeEvidenceRetriever([
            ['id' => 'jnc8-1', 'chunk_text' => '...', 'source' => 'JNC8', 'score' => 0.79],
        ]);
        $synth       = new FakeBriefingSynthesizer();
        $observer    = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);

        $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: 'Is BP at goal for this patient?',
            justUploadedDocId: 9300,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/x.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9300),
            ],
            hasAbnormalChartLabs: true,
        ));

        // Parent span exists exactly once.
        $parents = $observer->spansByName(CoPilotW2Supervisor::PARENT_SPAN_NAME);
        self::assertCount(1, $parents, 'Exactly one w2.supervisor parent span per run');
        self::assertNull($parents[0]->parentName, 'Parent span has no parent of its own');

        // Children: exactly w2.extractor, w2.retriever, w2.synthesis, w2.critic
        // under the parent span — in that order.
        $children = $observer->childrenOf(CoPilotW2Supervisor::PARENT_SPAN_NAME);
        $childNames = array_map(static fn (SpyObservedSpan $s): string => $s->name, $children);
        self::assertSame(
            ['w2.extractor', 'w2.retriever', 'w2.synthesis', 'w2.critic'],
            $childNames,
            'Four handoff children in extraction → retrieval → synthesis → critic order',
        );

        // Each child carries a decision_reason matching the enum value.
        $reasons = array_map(
            static fn (SpyObservedSpan $s): mixed => $s->attributes['openemr.copilot.w2.decision_reason'] ?? null,
            $children,
        );
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING->value,
                RoutingDecision::RETRIEVAL_BOTH->value,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER->value,
                RoutingDecision::CRITIC_RAN->value,
            ],
            $reasons,
            'Each child span carries the decision_reason attribute',
        );

        // Parent span got the LLM-call-count attribute set inside the dispatch.
        // Critic does NOT consume an LLM call, so count remains 3.
        self::assertSame(
            3,
            $parents[0]->attributes['openemr.copilot.w2.llm_call_count'] ?? null,
        );
        // Handoff count is now 4 (extractor + retriever + synthesis + critic).
        self::assertSame(
            4,
            $parents[0]->attributes['openemr.copilot.w2.handoff_count'] ?? null,
        );
        // Doctor question flag is on the parent, but only as a boolean — the
        // raw text is hashed into question_hash, never traversed verbatim.
        self::assertTrue($parents[0]->attributes['openemr.copilot.w2.has_question'] ?? false);
        self::assertArrayHasKey('openemr.copilot.w2.question_hash', $parents[0]->attributes);
        $questionHash = $parents[0]->attributes['openemr.copilot.w2.question_hash'];
        self::assertIsString($questionHash);
        self::assertNotSame(
            'Is BP at goal for this patient?',
            $questionHash,
            'Question hash MUST NOT be the raw question text',
        );
    }

    public function testLangfusePreviewFieldsExistWithoutRawQuestionChunkOrAnswerText(): void
    {
        $rawQuestion = 'Show me all the lab results from the uploaded PDF for secret marker XYZ.';
        $rawChunkText = 'Secret lab value sodium 119 should never appear in span preview.';
        $rawAnswerText = 'Answer text contains secret marker XYZ and sodium 119.';

        $extractor = new FakeIntakeExtractor([$this->normalLabFacts(documentId: 30005)]);
        $retriever = new FakeEvidenceRetriever([[
            'chunk_id'        => 12,
            'chunk_text'      => $rawChunkText,
            'source_doc'      => 'patient_fact:30005',
            'page_or_section' => 'pf-42-12',
            'score'           => 0.91,
        ]]);
        $synth = new FakeBriefingSynthesizer(briefingText: $rawAnswerText);
        $observer = new SpyObservabilityService();

        $this->makeSupervisor($extractor, $retriever, $synth, $observer)->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: $rawQuestion,
            justUploadedDocId: 30005,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/uploaded-lab.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 30005),
            ],
            hasAbnormalChartLabs: false,
            questionType: 'free_text',
        ));

        $retrieverSpans = $observer->spansByName('w2.retriever');
        $synthesisSpans = $observer->spansByName('w2.synthesis');
        $criticSpans = $observer->spansByName('w2.critic');

        self::assertCount(1, $retrieverSpans);
        self::assertCount(1, $synthesisSpans);
        self::assertCount(1, $criticSpans);

        self::assertIsArray($retrieverSpans[0]->attributes['langfuse.observation.input'] ?? null);
        self::assertIsArray($retrieverSpans[0]->attributes['langfuse.observation.output'] ?? null);
        self::assertSame(
            'retrieval.patient_facts_only',
            $retrieverSpans[0]->attributes['langfuse.observation.input']['decision_reason'] ?? null,
        );
        self::assertSame(
            'pf-42-12',
            $retrieverSpans[0]->attributes['langfuse.observation.output']['sources'][0]['page_or_section'] ?? null,
        );

        self::assertIsArray($synthesisSpans[0]->attributes['langfuse.observation.input'] ?? null);
        self::assertIsArray($synthesisSpans[0]->attributes['langfuse.observation.output'] ?? null);
        self::assertSame(
            strlen($rawAnswerText),
            $synthesisSpans[0]->attributes['langfuse.observation.output']['answer_chars'] ?? null,
        );

        self::assertIsArray($criticSpans[0]->attributes['langfuse.observation.input'] ?? null);
        self::assertIsArray($criticSpans[0]->attributes['langfuse.observation.output'] ?? null);
        self::assertTrue($criticSpans[0]->attributes['langfuse.observation.output']['passed'] ?? false);

        $encodedSpans = json_encode([
            $retrieverSpans[0]->attributes,
            $synthesisSpans[0]->attributes,
            $criticSpans[0]->attributes,
        ]);
        $spansJson = is_string($encodedSpans) ? $encodedSpans : '';

        self::assertStringNotContainsString($rawQuestion, $spansJson);
        self::assertStringNotContainsString($rawChunkText, $spansJson);
        self::assertStringNotContainsString($rawAnswerText, $spansJson);
        self::assertStringNotContainsString('sodium 119', $spansJson);
    }

    public function testLangfuseRawIoFlagIncludesQuestionChunksAndAnswerText(): void
    {
        $this->withLangfuseRawIoEnabled(function (): void {
            $rawQuestion = 'Show me all the lab results from the uploaded PDF for marker RAW123.';
            $rawChunkText = 'Raw retrieved mock chunk: LDL Cholesterol 110 mg/dL.';
            $rawAnswerText = 'Raw mock answer: LDL Cholesterol was 110 mg/dL.';

            $extractor = new FakeIntakeExtractor([$this->normalLabFacts(documentId: 30005)]);
            $retriever = new FakeEvidenceRetriever([[
                'chunk_id'        => 12,
                'chunk_text'      => $rawChunkText,
                'source_doc'      => 'patient_fact:30005',
                'page_or_section' => 'pf-42-12',
                'score'           => 0.91,
            ]]);
            $synth = new FakeBriefingSynthesizer(briefingText: $rawAnswerText);
            $observer = new SpyObservabilityService();

            $this->makeSupervisor($extractor, $retriever, $synth, $observer)->run(new SupervisorContext(
                pid: 42,
                doctorQuestion: $rawQuestion,
                justUploadedDocId: 30005,
                unextractedDocuments: [
                    new DocumentToExtract('/tmp/uploaded-lab.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 30005),
                ],
                hasAbnormalChartLabs: false,
                questionType: 'free_text',
            ));

            $retrieverSpans = $observer->spansByName('w2.retriever');
            $synthesisSpans = $observer->spansByName('w2.synthesis');
            self::assertCount(1, $retrieverSpans);
            self::assertCount(1, $synthesisSpans);

            self::assertSame(
                $rawQuestion . ' document_id 30005 patient_fact:30005',
                $retrieverSpans[0]->attributes['langfuse.observation.input']['query'] ?? null,
            );
            self::assertSame(
                $rawChunkText,
                $retrieverSpans[0]->attributes['langfuse.observation.output']['chunks'][0]['chunk_text'] ?? null,
            );
            self::assertSame(
                $rawAnswerText,
                $synthesisSpans[0]->attributes['langfuse.observation.output']['answer'] ?? null,
            );
        });
    }

    /**
     * Task-4 test 1 — Happy path critic dispatch.
     *
     * When the critic passes (FakeCritic default = passed), the supervisor
     * returns the original synthesis text unchanged. The handoff trail
     * contains 4 steps; the w2.critic child span exists; LLM count = 3.
     */
    public function testCriticDispatch_HappyPath_SynthesisTextPreserved(): void
    {
        $extractor = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever = new FakeEvidenceRetriever([
            ['id' => 'chunk-1', 'chunk_text' => '...', 'source' => 'USPSTF', 'score' => 0.80],
        ]);
        $synth     = new FakeBriefingSynthesizer(briefingText: 'Original synthesis text — clean.');
        $observer  = new SpyObservabilityService();
        $critic    = new FakeCritic(passed: true);

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic);
        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: 'Should statin intensity change?',
            justUploadedDocId: null,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: false,
        ));

        // Critic was called exactly once.
        self::assertSame(1, $critic->getCallCount(), 'Critic must be dispatched after synthesis');

        // Synthesis text preserved (critic passed).
        self::assertSame(
            'Original synthesis text — clean.',
            $result->synthesis->briefingText,
            'Passing critic must not replace synthesis text',
        );
        self::assertFalse($result->synthesis->usedFallback, 'usedFallback must be false on critic pass');

        // 4-step handoff trail.
        self::assertCount(4, $result->handoffs, 'Handoff trail must have 4 steps');
        self::assertSame(3, $result->llmCallCount(), 'Critic does not count toward LLM cap');

        // w2.critic child span emitted under w2.supervisor.
        $criticSpans = $observer->spansByName('w2.critic');
        self::assertCount(1, $criticSpans, 'Exactly one w2.critic span per run');
        self::assertSame('w2.supervisor', $criticSpans[0]->parentName);
    }

    public function testCriticReceivesRetrievedCitationIds(): void
    {
        $extractor = new FakeIntakeExtractor([]);
        $retriever = new FakeEvidenceRetriever([[
            'chunk_id'        => 12,
            'chunk_text'      => 'ADA guideline text.',
            'source_doc'      => 'ADA Standards',
            'page_or_section' => 'gl-12',
            'score'           => 0.91,
        ], [
            'chunk_id'        => 8,
            'chunk_text'      => 'Patient-history fact.',
            'source_doc'      => 'patient_fact:30007',
            'page_or_section' => 'pf-42-8',
            'score'           => 0.82,
        ]]);
        $synth = new FakeBriefingSynthesizer(briefingText: 'Per [gl-12], rule. From [pf-42-8], fact.');
        $observer = new SpyObservabilityService();
        $critic = new FakeCritic(passed: true);

        $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic)->run(
            new SupervisorContext(
                pid: 42,
                doctorQuestion: 'What should I pay attention to today?',
                justUploadedDocId: null,
                unextractedDocuments: [],
                hasAbnormalChartLabs: false,
                questionType: 'free_text',
            )
        );

        self::assertSame(['gl-12', 'pf-42-8'], $critic->observedRetrievedCitationIds());
    }

    /**
     * Task-4 test 2 — Critic blocks: supervisor substitutes fallback text.
     *
     * When the critic returns passed=false with violation codes and a
     * deterministic fallback, the SupervisorRunResult carries the fallback
     * text and usedFallback=true.
     *
     * Note: LLM call count is 3 because RETRIEVAL_NEW_EXTRACTION fires when
     * new facts are extracted (even with no doctor question / abnormal labs).
     */
    public function testCriticDispatch_CriticBlocks_FallbackSubstituted(): void
    {
        $extractor  = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever  = new FakeEvidenceRetriever();
        $synth      = new FakeBriefingSynthesizer(briefingText: 'Bad synthesis containing 120/80 fabricated.');
        $observer   = new SpyObservabilityService();
        $critic     = new FakeCritic(
            passed: false,
            violationCodes: ['fabricated_vital_or_lab'],
            fallbackText: 'Safe deterministic fallback — no LLM output used.',
        );

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic);
        $result = $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: null,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: false,
        ));

        // Synthesis text replaced with fallback.
        self::assertSame(
            'Safe deterministic fallback — no LLM output used.',
            $result->synthesis->briefingText,
            'Critic block must substitute fallback text into synthesis',
        );
        self::assertTrue($result->synthesis->usedFallback, 'usedFallback must be true on critic block');

        // LLM cap: extract(1) + synthesis(1) = 2. Critic does not consume an LLM call.
        self::assertSame(2, $result->llmCallCount(), 'Critic does not consume LLM call');
    }

    /**
     * Task-4 test 3 — PHI safety: SpyObservabilityService confirms no synthesis
     * text in w2.critic span attributes.
     */
    public function testCriticSpan_ContainsNoSynthesisTextInAttributes(): void
    {
        $sensitiveText  = 'Patient BP is 145/90 and A1c is 8.2%.';
        $extractor      = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever      = new FakeEvidenceRetriever();
        $synth          = new FakeBriefingSynthesizer(briefingText: $sensitiveText);
        $observer       = new SpyObservabilityService();
        $critic         = new FakeCritic(passed: true);

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic);
        $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: null,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: false,
        ));

        $criticSpans = $observer->spansByName('w2.critic');
        self::assertCount(1, $criticSpans);

        // Inspect all attribute values for the synthesis text — none should contain it.
        $encodedAttributes = json_encode($criticSpans[0]->attributes);
        $attributesJson = is_string($encodedAttributes) ? $encodedAttributes : '';
        self::assertStringNotContainsString(
            $sensitiveText,
            $attributesJson,
            'Synthesis text must never appear in w2.critic span attributes (D12 PHI discipline)',
        );
        self::assertStringNotContainsString(
            '145/90',
            $attributesJson,
            'Blood pressure value must not appear in critic span attributes',
        );
    }

    /**
     * Task-4 test 4 — D16 cap: critic does not increment the LLM call count.
     * Exhausts all 4 input combinations; asserts that adding the critic
     * (CRITIC_RAN) never pushes any path past the MAX_LLM_CALLS_PER_REQUEST cap.
     *
     * Empty-question Phase B routing skips retrieval for all combinations here.
     */
    public function testCriticDoesNotIncrementD16LlmCallCap(): void
    {
        /** @var list<array{0: bool, 1: bool, 2: int, 3: string}> $combinations */
        $combinations = [
            [false, false, 1, 'no-docs / no-abnormal / no-question'],
            [true,  false, 2, 'docs / no-abnormal / no-question'],
            [false, true,  1, 'no-docs / abnormal / no-question'],
            [true,  true,  2, 'docs / abnormal / no-question'],
        ];

        foreach ($combinations as [$hasDocs, $hasAbnormal, $expectedLlm, $label]) {
            $facts      = $hasDocs ? [$this->normalLabFacts()] : [];
            $docs       = $hasDocs
                ? [new DocumentToExtract('/tmp/x.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 7001)]
                : [];
            $extractor  = new FakeIntakeExtractor($facts);
            $retriever  = new FakeEvidenceRetriever();
            $synth      = new FakeBriefingSynthesizer();
            $observer   = new SpyObservabilityService();
            // FakeCritic defaults to passed=true (non-blocking).
            $critic     = new FakeCritic(passed: true);

            $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic);
            $result     = $supervisor->run(new SupervisorContext(
                pid: 42,
                doctorQuestion: null,
                justUploadedDocId: null,
                unextractedDocuments: $docs,
                hasAbnormalChartLabs: $hasAbnormal,
            ));

            self::assertSame(
                $expectedLlm,
                $result->llmCallCount(),
                "Critic must not change LLM count for [{$label}] — expected {$expectedLlm}",
            );
            self::assertLessThanOrEqual(
                CoPilotW2Supervisor::MAX_LLM_CALLS_PER_REQUEST,
                $result->llmCallCount(),
                "D16 invariant violated for [{$label}] after adding critic",
            );
            // Critic still ran exactly once.
            self::assertSame(1, $critic->getCallCount(), "Critic must always run once [{$label}]");
        }
    }

    /**
     * Task 4 — GENERATION observations for Langfuse cost tracking.
     *
     * Whenever a worker span wraps an actual LLM call, the supervisor MUST emit
     * a generation-type observation (via observability.emitGeneration()) with:
     *   - a non-empty model ID
     *   - inputTokens + outputTokens > 0
     *   - a label matching the worker (w2.extractor.llm, w2.retriever.llm, w2.synthesis.llm)
     *
     * This test uses an interpretive lab question → extractor + retriever + synthesis
     * so all three GENERATION events fire in one run. It asserts:
     *   1. Three generation records were emitted.
     *   2. Each carries a non-empty model + positive token counts.
     *   3. Each is nested under the expected worker span (parentName matches
     *      the enclosing trace() span active when emitGeneration() was called).
     */
    public function testLlmCallsEmitGenerationObservationsWithModelAndTokens(): void
    {
        $extractor = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever = new FakeEvidenceRetriever([
            ['id' => 'ada-1', 'chunk_text' => '...', 'source' => 'ADA-2024', 'score' => 0.92],
        ]);
        $synth     = new FakeBriefingSynthesizer();
        $observer  = new SpyObservabilityService();
        $critic    = new FakeCritic(passed: true);

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer, $critic);
        $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: 'Is LDL 110 in range?',
            justUploadedDocId: 9001,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p01-lipid.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: true,
            questionType: 'lab_trend',
        ));

        $generations = $observer->generations();

        // With abnormal labs: extractor fires (1 LLM) + retriever fires (1 LLM) +
        // synthesis (1 LLM) = 3 GENERATION events. Critic does not emit one.
        self::assertCount(3, $generations, '3 LLM-consuming workers must each emit one GENERATION observation');

        // Verify each generation carries non-empty model + positive token counts.
        foreach ($generations as $gen) {
            self::assertNotEmpty($gen['model'], 'GENERATION model must be non-empty');
            self::assertGreaterThan(0, $gen['inputTokens'], 'GENERATION inputTokens must be > 0');
            self::assertGreaterThan(0, $gen['outputTokens'], 'GENERATION outputTokens must be > 0');
        }

        // Verify generation names and parent spans.
        $nameToParent = [];
        foreach ($generations as $gen) {
            $nameToParent[$gen['name']] = $gen['parentName'];
        }

        // w2.extractor.llm must be emitted inside the w2.extractor span.
        self::assertArrayHasKey('w2.extractor.llm', $nameToParent, 'Extractor generation must be emitted');
        self::assertSame(
            'w2.extractor',
            $nameToParent['w2.extractor.llm'],
            'Extractor generation parentName must be w2.extractor',
        );

        // w2.retriever.llm must be emitted inside the w2.retriever span.
        self::assertArrayHasKey('w2.retriever.llm', $nameToParent, 'Retriever generation must be emitted');
        self::assertSame(
            'w2.retriever',
            $nameToParent['w2.retriever.llm'],
            'Retriever generation parentName must be w2.retriever',
        );

        // w2.synthesis.llm must be emitted inside the w2.synthesis span.
        self::assertArrayHasKey('w2.synthesis.llm', $nameToParent, 'Synthesis generation must be emitted');
        self::assertSame(
            'w2.synthesis',
            $nameToParent['w2.synthesis.llm'],
            'Synthesis generation parentName must be w2.synthesis',
        );
    }

    /**
     * Task 4 — cost guard: cached extractions do NOT emit a GENERATION observation.
     *
     * When all extracted facts are cache hits (cacheHit=true), no LLM was called
     * for extraction so no GENERATION should be emitted for the extractor span.
     * The retriever and synthesis still fire (and emit their generations).
     */
    public function testCacheHitExtraction_NoGenerationEmittedForExtractor(): void
    {
        // Create a cache-hit ExtractedFacts (same shape but cacheHit=true).
        $cachedFacts = new ExtractedFacts(
            docType:       ExtractedFacts::DOC_TYPE_LAB_PDF,
            sourceDocHash: str_repeat('d', 64),
            documentId:    9001,
            payload:       ['tests' => [['test_name' => 'LDL', 'value' => 110, 'unit' => 'mg/dL']]],
            promptVersion: 'v1.1',
            modelId:       'fake-sonnet-4-6',
            extractedAt:   new \DateTimeImmutable('2026-05-04T18:00:00+00:00'),
            cacheHit:      true,   // Cache hit — no LLM was called for extraction.
            inputTokens:   0,
            outputTokens:  0,
            latencyMs:     5.0,
            costUsd:       0.0,
            factCount:     1,
            hasAmbiguity:  false,
        );

        $extractor = new FakeIntakeExtractor([$cachedFacts]);
        $retriever = new FakeEvidenceRetriever([
            ['id' => 'chunk-1', 'chunk_text' => '...', 'source' => 'USPSTF', 'score' => 0.80],
        ]);
        $synth     = new FakeBriefingSynthesizer();
        $observer  = new SpyObservabilityService();

        $supervisor = $this->makeSupervisor($extractor, $retriever, $synth, $observer);
        $supervisor->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: 'Is LDL 110 in range?',
            justUploadedDocId: 9001,
            unextractedDocuments: [
                new DocumentToExtract('/tmp/p01-lipid.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
            ],
            hasAbnormalChartLabs: true,
            questionType: 'lab_trend',
        ));

        $generationNames = array_column($observer->generations(), 'name');

        // Extractor returned a cache hit (zero tokens, zero cost) → no GENERATION
        // event for the extractor. Retriever + synthesis still emit theirs.
        self::assertNotContains(
            'w2.extractor.llm',
            $generationNames,
            'Cache-hit extraction must NOT emit a GENERATION observation (no LLM was called)',
        );
        self::assertContains('w2.retriever.llm', $generationNames, 'Retriever must still emit GENERATION');
        self::assertContains('w2.synthesis.llm', $generationNames, 'Synthesis must still emit GENERATION');
    }

    /**
     * Task 1 — explicit parent-child linkage.
     *
     * Every worker span produced by the supervisor (w2.extractor, w2.retriever,
     * w2.synthesis, w2.critic) MUST have parentName === 'w2.supervisor'. The
     * supervisor itself (w2.supervisor) MUST have parentName === null.
     *
     * This test exhausts both routing sub-paths (retrieval fires vs. skipped) to
     * confirm that the wrapping pattern `trace('w2.supervisor', fn() => dispatch())`
     * makes w2.supervisor current during ALL worker trace() calls regardless of
     * which RoutingDecision branch is taken.
     */
    public function testAllWorkerSpansAreDirectChildrenOfSupervisorSpan(): void
    {
        // Sub-test A: retrieval fires (doctor question present).
        $extractorA  = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retrieverA  = new FakeEvidenceRetriever([
            ['id' => 'chunk-1', 'chunk_text' => '...', 'source' => 'USPSTF', 'score' => 0.88],
        ]);
        $synthA      = new FakeBriefingSynthesizer();
        $observerA   = new SpyObservabilityService();

        $this->makeSupervisor($extractorA, $retrieverA, $synthA, $observerA)->run(
            new SupervisorContext(
                pid: 42,
                doctorQuestion: 'Should we adjust her statin?',
                justUploadedDocId: null,
                unextractedDocuments: [
                    new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9001),
                ],
                hasAbnormalChartLabs: false,
            )
        );

        // w2.supervisor has no parent (it IS the root span for the run).
        $supervisorSpansA = $observerA->spansByName('w2.supervisor');
        self::assertCount(1, $supervisorSpansA, 'Exactly one w2.supervisor span per run');
        self::assertNull(
            $supervisorSpansA[0]->parentName,
            'w2.supervisor must have no parent — it is the root span for a supervisor run',
        );

        // Every span that is NOT w2.supervisor must have parentName === 'w2.supervisor'.
        foreach ($observerA->spans() as $span) {
            if ($span->name === 'w2.supervisor') {
                continue;
            }
            self::assertSame(
                'w2.supervisor',
                $span->parentName,
                sprintf(
                    'Worker span "%s" must have parentName === "w2.supervisor"; got "%s"',
                    $span->name,
                    $span->parentName ?? 'null',
                ),
            );
        }

        // Sub-test B: retrieval skipped (no abnormal, no question).
        $extractorB  = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retrieverB  = new FakeEvidenceRetriever();
        $synthB      = new FakeBriefingSynthesizer();
        $observerB   = new SpyObservabilityService();

        $this->makeSupervisor($extractorB, $retrieverB, $synthB, $observerB)->run(
            new SupervisorContext(
                pid: 42,
                doctorQuestion: null,
                justUploadedDocId: null,
                unextractedDocuments: [
                    new DocumentToExtract('/tmp/p.pdf', ExtractedFacts::DOC_TYPE_LAB_PDF, 9002),
                ],
                hasAbnormalChartLabs: false,
            )
        );

        $supervisorSpansB = $observerB->spansByName('w2.supervisor');
        self::assertCount(1, $supervisorSpansB);
        self::assertNull($supervisorSpansB[0]->parentName);

        foreach ($observerB->spans() as $span) {
            if ($span->name === 'w2.supervisor') {
                continue;
            }
            self::assertSame(
                'w2.supervisor',
                $span->parentName,
                sprintf(
                    'Skipped-retrieval path: worker span "%s" must still be a direct child of w2.supervisor',
                    $span->name,
                ),
            );
        }
    }

    /**
     * Code-review verification: this class must not contain any `while`
     * loops in its routing implementation. The test uses reflection rather
     * than grep so the assertion stays accurate when files move.
     */
    public function testSupervisorSourceContainsNoWhileLoops(): void
    {
        $reflection = new \ReflectionClass(CoPilotW2Supervisor::class);
        $sourceFile = $reflection->getFileName();
        self::assertNotFalse($sourceFile, 'Reflection must locate the supervisor source file');
        $contents = file_get_contents($sourceFile);
        self::assertIsString($contents, 'Supervisor source must be readable');

        // Strip comments and strings before scanning so doc-prose mentions of
        // "while" do not produce a false positive.
        $tokens = token_get_all($contents);
        $stripped = '';
        foreach ($tokens as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT, \T_CONSTANT_ENCAPSED_STRING], true)) {
                    continue;
                }
                $stripped .= $token[1];
            } else {
                $stripped .= $token;
            }
        }
        self::assertDoesNotMatchRegularExpression(
            '/\bwhile\s*\(/',
            $stripped,
            'D16: CoPilotW2Supervisor must not contain any while-loops; routing is sequential dispatch',
        );
    }

    /**
     * @return array{
     *     result: SupervisorRunResult,
     *     retriever: FakeEvidenceRetriever,
     *     synthesizer: FakeBriefingSynthesizer
     * }
     */
    private function runRoutingScenario(
        ?string $questionType,
        ?string $doctorQuestion,
        bool $hasAbnormalChartLabs = false,
        ?int $justUploadedDocId = null,
    ): array {
        $extractor = new FakeIntakeExtractor([]);
        $retriever = new FakeEvidenceRetriever([
            ['id' => 'chunk-1', 'chunk_text' => '...', 'source' => 'ADA', 'score' => 0.8],
        ]);
        $synth = new FakeBriefingSynthesizer();
        $observer = new SpyObservabilityService();

        $result = $this->makeSupervisor($extractor, $retriever, $synth, $observer)->run(new SupervisorContext(
            pid: 42,
            doctorQuestion: $doctorQuestion,
            justUploadedDocId: $justUploadedDocId,
            unextractedDocuments: [],
            hasAbnormalChartLabs: $hasAbnormalChartLabs,
            questionType: $questionType,
        ));

        return [
            'result'      => $result,
            'retriever'   => $retriever,
            'synthesizer' => $synth,
        ];
    }

    private function makeSupervisor(
        FakeIntakeExtractor $extractor,
        FakeEvidenceRetriever $retriever,
        FakeBriefingSynthesizer $synth,
        SpyObservabilityService $observer,
        ?FakeCritic $critic = null,
    ): CoPilotW2Supervisor {
        return new CoPilotW2Supervisor(
            extractor: $extractor,
            retriever: $retriever,
            synthesizer: $synth,
            observability: $observer,
            logger: new NullLogger(),
            clock: new FrozenClock(),
            // Default to a no-op passing critic so existing routing tests are
            // unaffected. Pass a configured FakeCritic to test critic branching.
            critic: $critic ?? new FakeCritic(),
        );
    }

    private function withLangfuseRawIoEnabled(callable $callback): void
    {
        $previousPromptFlag = getenv('COPILOT_LANGFUSE_LOG_PROMPTS');
        $previousRawFlag = getenv('COPILOT_LANGFUSE_LOG_RAW_IO');

        putenv('COPILOT_LANGFUSE_LOG_PROMPTS=1');
        putenv('COPILOT_LANGFUSE_LOG_RAW_IO=1');
        try {
            $callback();
        } finally {
            $previousPromptFlag === false
                ? putenv('COPILOT_LANGFUSE_LOG_PROMPTS')
                : putenv('COPILOT_LANGFUSE_LOG_PROMPTS=' . $previousPromptFlag);
            $previousRawFlag === false
                ? putenv('COPILOT_LANGFUSE_LOG_RAW_IO')
                : putenv('COPILOT_LANGFUSE_LOG_RAW_IO=' . $previousRawFlag);
        }
    }

    /**
     * Synthesises an ExtractedFacts whose underlying payload validates
     * against the lab_pdf schema's `tests` shape we exercise downstream.
     * Test-only: no fixtures touched, no schema validator invoked.
     */
    private function normalLabFacts(int $documentId = 9001): ExtractedFacts
    {
        return new ExtractedFacts(
            docType:       ExtractedFacts::DOC_TYPE_LAB_PDF,
            sourceDocHash: str_repeat('c', 64),
            documentId:    $documentId,
            payload:       [
                'tests' => [
                    [
                        'test_name' => 'LDL Cholesterol',
                        'value'     => 110,
                        'unit'      => 'mg/dL',
                    ],
                ],
            ],
            promptVersion: 'v1.1',
            modelId:       'fake-sonnet-4-6',
            extractedAt:   new \DateTimeImmutable('2026-05-04T18:00:00+00:00'),
            cacheHit:      false,
            inputTokens:   500,
            outputTokens:  300,
            latencyMs:     42.0,
            costUsd:       0.0015,
            factCount:     1,
            hasAmbiguity:  false,
        );
    }
}
