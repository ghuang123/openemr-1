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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CoPilotW2SupervisorTest extends TestCase
{
    /**
     * Path A: a clean pre-visit briefing with no abnormal labs and no
     * doctor question. The supervisor MUST run extractor + synthesis only.
     * Retrieval is logged as `RETRIEVAL_SKIPPED` but does NOT consume an LLM.
     */
    public function testPathA_NoAbnormalNoQuestion_RunsExtractorThenSynthesis(): void
    {
        $extractor   = new FakeIntakeExtractor([$this->normalLabFacts()]);
        $retriever   = new FakeEvidenceRetriever();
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

        // Behavioural counts.
        self::assertSame(1, $extractor->getCallCount(), 'Extractor invoked once for the one pending doc');
        self::assertSame(0, $retriever->getCallCount(), 'Retriever skipped on Path A');
        self::assertSame(1, $synth->getCallCount(), 'Synthesis always runs');

        // LLM-call accounting per the iteration cap.
        self::assertSame(2, $result->llmCallCount(), 'Path A consumes exactly 2 LLM calls');

        // Decision path order is fixed.
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING,
                RoutingDecision::RETRIEVAL_SKIPPED,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
            ],
            $result->decisionPath(),
        );

        // Synthesizer received NO retrieval result.
        self::assertNull($synth->observedRetrieval(), 'Path A passes null retrieval to synthesis');
    }

    /**
     * Path B: chart contains abnormal labs. Retrieval is forced regardless
     * of whether the doctor asked a question.
     */
    public function testPathB_AbnormalLabsPresent_RunsExtractorRetrieverSynthesis(): void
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
        self::assertSame(1, $retriever->getCallCount(), 'Retriever fires on abnormal labs');
        self::assertSame(1, $synth->getCallCount());

        self::assertSame(3, $result->llmCallCount(), 'Path B consumes exactly 3 LLM calls');
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING,
                RoutingDecision::RETRIEVAL_ABNORMAL_VALUES,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
            ],
            $result->decisionPath(),
        );

        // Synthesizer received the retrieval result (the chunks travelled).
        $observed = $synth->observedRetrieval();
        self::assertNotNull($observed);
        self::assertSame(2, $observed->chunkCount());
    }

    /**
     * Path C: doctor asked an explicit clinical question, no abnormal labs.
     * Retrieval still fires, with decision reason DOCTOR_QUESTION.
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
                RoutingDecision::RETRIEVAL_DOCTOR_QUESTION,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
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
     *  - retriever handoff CAN be skipped (no abnormal, no question) → 0 or 1 LLM
     *  - synthesis ALWAYS runs → 1 LLM
     * Maximum is 1 + 1 + 1 = 3. Test all 4 combinations to guarantee no
     * code path yields >3.
     */
    public function testIterationCapNeverExceedsThreeLlmCalls(): void
    {
        $combinations = [
            // [docs?, abnormal?, expectedLlm, label]
            [false, false, 1, 'no-docs / no-abnormal / no-question'],
            [true,  false, 2, 'docs / no-abnormal / no-question'],
            [false, true,  2, 'no-docs / abnormal'],
            [true,  true,  3, 'docs / abnormal'],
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

        // The cap equals the number of distinct worker types the supervisor
        // dispatches to (extractor, retriever, synthesis). This couples the
        // constant to the worker graph rather than to a magic number — if a
        // 4th worker is added, the rubric forces the cap to be raised and a
        // new structural step added to dispatch().
        $distinctWorkers = [];
        foreach (RoutingDecision::cases() as $case) {
            $distinctWorkers[$case->targetWorker()] = true;
        }
        self::assertSame(
            count($distinctWorkers),
            CoPilotW2Supervisor::MAX_LLM_CALLS_PER_REQUEST,
            'D16: MAX_LLM_CALLS_PER_REQUEST must equal the number of distinct workers in the graph',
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

        // Children: exactly w2.extractor, w2.retriever, w2.synthesis under it.
        $children = $observer->childrenOf(CoPilotW2Supervisor::PARENT_SPAN_NAME);
        $childNames = array_map(static fn (SpyObservedSpan $s): string => $s->name, $children);
        self::assertSame(
            ['w2.extractor', 'w2.retriever', 'w2.synthesis'],
            $childNames,
            'Three handoff children in extraction → retrieval → synthesis order',
        );

        // Each child carries a decision_reason matching the enum value.
        $reasons = array_map(
            static fn (SpyObservedSpan $s): mixed => $s->attributes['openemr.copilot.w2.decision_reason'] ?? null,
            $children,
        );
        self::assertSame(
            [
                RoutingDecision::EXTRACTION_DOCS_PENDING->value,
                RoutingDecision::RETRIEVAL_ABNORMAL_VALUES->value,
                RoutingDecision::SYNTHESIS_READY_TO_ANSWER->value,
            ],
            $reasons,
            'Each child span carries the decision_reason attribute',
        );

        // Parent span got the LLM-call-count attribute set inside the dispatch.
        self::assertSame(
            3,
            $parents[0]->attributes['openemr.copilot.w2.llm_call_count'] ?? null,
        );
        self::assertSame(
            3,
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

    /**
     * Synthesises an ExtractedFacts whose underlying payload validates
     * against the lab_pdf schema's `tests` shape we exercise downstream.
     * Test-only: no fixtures touched, no schema validator invoked.
     */
    private function normalLabFacts(): ExtractedFacts
    {
        return new ExtractedFacts(
            docType:       ExtractedFacts::DOC_TYPE_LAB_PDF,
            sourceDocHash: str_repeat('c', 64),
            documentId:    9001,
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
