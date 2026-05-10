<?php

/**
 * UploadedPdfQuerySuccessContractTest — approval-style contract for the
 * grader-visible Week 2 follow-up query after a source PDF is uploaded.
 *
 * This file deliberately reads like the acceptance criteria from the
 * AgentForge Week 2 handout:
 * - follow-up questions must stay grounded to the uploaded document,
 * - patient-record evidence and guideline evidence must remain separated,
 * - final-answer claims must expose the five-field citation contract, and
 * - the drawer must render click-to-source PDF chips instead of generic labels.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Contracts;

use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\RoutingDecision;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\W2ClarifyResponseMapper;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\CoPilotSynthesizerAdapter;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeBriefingSynthesizer;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeCritic;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeEvidenceRetriever;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeIntakeExtractor;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FrozenClock;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\SpyObservabilityService;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Synthesis\CapturingSynthesizerLlmClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UploadedPdfQuerySuccessContractTest extends TestCase
{
    private const PID = 42;
    private const DOCUMENT_ID = 30005;
    private const FACT_CITATION_ID = 'pf-42-30005-ldl';

    public function test_factual_uploaded_pdf_lab_query_success_contract(): void
    {
        $retriever = new FakeEvidenceRetriever([self::patientFactChunk()]);
        $synth = new FakeBriefingSynthesizer(
            briefingText: 'The uploaded PDF has LDL 142 mg/dL from the 2026-05-01 lipid panel. [' . self::FACT_CITATION_ID . ']'
        );

        $result = $this->makeSupervisor($retriever, $synth)->run(new SupervisorContext(
            pid: self::PID,
            doctorQuestion: 'Show me all the lab results from the uploaded PDF.',
            justUploadedDocId: self::DOCUMENT_ID,
            unextractedDocuments: [],
            hasAbnormalChartLabs: false,
            questionType: 'free_text',
        ));

        self::assertSame(
            RoutingDecision::RETRIEVAL_PATIENT_FACTS_ONLY,
            $result->decisionPath()[1],
            'Factual uploaded-PDF result questions must retrieve patient facts, not guideline chunks.'
        );
        self::assertSame([self::PID], $retriever->observedPids());
        self::assertStringContainsString('patient_fact:' . self::DOCUMENT_ID, $retriever->observedQueries()[0] ?? '');
        self::assertSame(1, $synth->getCallCount());

        $payload = W2ClarifyResponseMapper::fromSupervisorResult($result, traceId: 'trace-contract', latencyMs: 50.0);
        $citation = $payload['citations'][0] ?? [];

        self::assertSame('supported', $payload['verification_status']);
        self::assertSame('patient_fact', $citation['source_type'] ?? null);
        self::assertSame((string) self::DOCUMENT_ID, $citation['source_id'] ?? null);
        self::assertSame('p1', $citation['page_or_section'] ?? null);
        self::assertSame('/tests/0/value', $citation['field_or_chunk_id'] ?? null);
        self::assertSame('LDL 142 mg/dL on 2026-05-01', $citation['quote_or_value'] ?? null);
        self::assertArrayNotHasKey(1, $payload['citations'], 'The factual answer should not surface unrelated source pills.');
    }

    public function test_factual_uploaded_pdf_lab_query_rejects_screenshot_failure_mode(): void
    {
        $badAnswer = <<<'TEXT'
I'm not able to make that clinical decision - that's your clinical judgment.

## Lab Results from the Uploaded PDF

The structured patient chart shows:

> **"labs": []** — the labs array is empty.

No laboratory results are present in the uploaded document or the extracted data available to me. The chart contains medications, problems, allergies, and encounters, but no lab values were captured or structured from the PDF.

---

What Is Available in the Chart

Potentially Relevant Guideline Context (if labs are ordered)

- Per p32 §2.1, fasting plasma glucose, OGTT, or HbA1c are acceptable screening tests.
TEXT;

        self::assertSame(
            [
                'decision_refusal',
                'guideline_drift',
                'chart_dump',
                'empty_lab_dump',
            ],
            self::factualUploadedPdfAnswerViolations($badAnswer)
        );

        $goodAnswer = 'The uploaded lab PDF lists LDL 142 mg/dL on 2026-05-01. No unrelated chart history or guideline context is needed for this factual result request.';

        self::assertSame([], self::factualUploadedPdfAnswerViolations($goodAnswer));
    }

    public function test_interpretive_uploaded_pdf_lab_query_allows_guidelines_but_keeps_patient_citation(): void
    {
        $retriever = new FakeEvidenceRetriever([
            self::patientFactChunk(),
            self::guidelineChunk(),
        ]);

        $result = $this->makeSupervisor($retriever)->run(new SupervisorContext(
            pid: self::PID,
            doctorQuestion: 'Interpret the latest lab results from the uploaded PDF against ADA guidance.',
            justUploadedDocId: self::DOCUMENT_ID,
            unextractedDocuments: [],
            hasAbnormalChartLabs: false,
            questionType: 'free_text',
        ));

        self::assertSame(RoutingDecision::RETRIEVAL_BOTH, $result->decisionPath()[1]);

        $payload = W2ClarifyResponseMapper::fromSupervisorResult($result, traceId: 'trace-contract', latencyMs: 50.0);
        $sourceTypes = array_column($payload['citations'], 'source_type');

        self::assertContains('patient_fact', $sourceTypes);
        self::assertContains('guideline', $sourceTypes);
    }

    public function test_answer_model_prompt_for_factual_uploaded_pdf_query_is_source_scoped(): void
    {
        $fake = new CapturingSynthesizerLlmClient('The uploaded PDF contains LDL 142 mg/dL. [' . self::FACT_CITATION_ID . ']');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $adapter->synthesize(
            pid: self::PID,
            doctorQuestion: 'What were the last lab results from the uploaded PDF?',
            extractedFacts: [],
            retrieval: new EvidenceRetrievalBatch(
                chunks: [self::patientFactChunk()],
                modelId: 'fake-reranker',
                latencyMs: 1.0,
                inputTokens: 0,
                outputTokens: 0,
                costUsd: 0.0,
            ),
            verifiedBundle: null,
            questionType: 'free_text',
            currentDocumentId: self::DOCUMENT_ID,
        );

        $system = self::messageContent($fake, 'system');
        $prompt = self::messageContent($fake, 'user');

        self::assertStringContainsString('Do not dump the full chart', $system);
        self::assertStringContainsString('<answer_style>', $prompt);
        self::assertStringContainsString('Start with a one-sentence direct answer', $prompt);
        self::assertStringContainsString('Do not include unrelated chart history', $prompt);
        self::assertStringContainsString('Prioritize retrieved patient-history citations from document_id ' . self::DOCUMENT_ID, $prompt);
        self::assertStringContainsString('If the retrieved source is an immunization record', $prompt);
    }

    public function test_drawer_contract_renders_pdf_citation_chips_for_clarify_answers(): void
    {
        $panel = self::repoFile('templates/patient/copilot/panel.html.twig');
        $sources = self::repoFile('public/copilot/js/copilot-sources.js');
        $modal = self::repoFile('public/copilot/js/pdf-citation-modal.js');
        $ajax = self::repoFile('interface/patient_file/summary/clinical_copilot_ajax.php');

        self::assertStringContainsString('CP._renderClarifyCitationChips($bubble, CP._normalizeClarifyCitations(data.citations || []));', $panel);
        self::assertStringContainsString('class="cp-source-pill mono"', $panel);
        self::assertStringContainsString('CP._citationDocumentId', $panel);
        self::assertStringContainsString('$pill.addClass(\'cp-fact-chip\');', $panel);
        self::assertStringContainsString(".attr('data-source-type', citation.source_type)", $panel);
        self::assertStringContainsString(".attr('data-document-id', documentId)", $panel);
        self::assertStringContainsString(".attr('data-page', CP._citationPage(citation.page_or_section))", $panel);
        self::assertStringContainsString(".attr('data-quote', citation.quote_or_value)", $panel);
        self::assertStringContainsString('window.__CopilotLastUploadedDocumentId', $sources);
        self::assertStringContainsString('copilot:source-document-selected', $sources);
        self::assertStringContainsString('class="cp-sources-filename cp-source-link cp-fact-chip"', $sources);
        self::assertStringContainsString('data-page="1"', $sources);
        self::assertStringContainsString('data-quote=""', $sources);
        self::assertStringContainsString("+ 'action=retrieve_source_pdf'", $sources);
        self::assertStringContainsString('CP._factChipForSourceLink', $panel);
        self::assertStringContainsString('window.OpenEMRCopilotCitationModal.open($match[0])', $panel);
        self::assertStringContainsString("var CHIP_SELECTOR = '.cp-fact-chip';", $modal);
        self::assertStringContainsString('var PDF_SOURCE_TYPES = { lab_pdf: true, intake_form: true };', $modal);
        self::assertStringContainsString("+ 'action=retrieve_source_pdf'", $modal);
        self::assertStringContainsString('readCsrfToken()', $modal);
        self::assertStringContainsString("case 'retrieve_source_pdf':", $ajax);
        self::assertStringContainsString('$locator->loadDescriptorForExtraction($documentId, $pid)', $ajax);
        self::assertStringContainsString('header_remove(\'Content-Type\')', $ajax);
        self::assertStringContainsString('PDF loaded. Select a cited fact to highlight the exact value.', $modal);
    }

    private function makeSupervisor(
        FakeEvidenceRetriever $retriever,
        ?FakeBriefingSynthesizer $synth = null,
    ): CoPilotW2Supervisor {
        return new CoPilotW2Supervisor(
            extractor: new FakeIntakeExtractor([]),
            retriever: $retriever,
            synthesizer: $synth ?? new FakeBriefingSynthesizer(),
            observability: new SpyObservabilityService(),
            logger: new NullLogger(),
            clock: new FrozenClock(),
            critic: new FakeCritic(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function patientFactChunk(): array
    {
        return [
            'chunk_id' => 3000501,
            'chunk_text' => 'LDL 142 mg/dL on 2026-05-01',
            'source_doc' => 'patient_fact:' . self::DOCUMENT_ID,
            'page_or_section' => 'p1',
            'field_or_chunk_id' => '/tests/0/value',
            'score' => 0.95,
            'rationale' => 'LDL 142 mg/dL on 2026-05-01',
            'id' => self::FACT_CITATION_ID,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function guidelineChunk(): array
    {
        return [
            'chunk_id' => 12,
            'chunk_text' => 'ADA guideline context for lipid management.',
            'source_doc' => 'ADA Standards of Care 2024',
            'page_or_section' => 'gl-12',
            'score' => 0.91,
            'rationale' => 'Guideline context for interpretation.',
        ];
    }

    private static function messageContent(CapturingSynthesizerLlmClient $fake, string $role): string
    {
        foreach ($fake->lastMessages() as $message) {
            if (($message['role'] ?? '') === $role) {
                return $message['content'];
            }
        }

        self::fail('No captured message for role ' . $role);
    }

    /**
     * @return list<string>
     */
    private static function factualUploadedPdfAnswerViolations(string $answer): array
    {
        $violations = [];

        if (preg_match('/clinical (?:decision|judg(?:e)?ment)/i', $answer) === 1) {
            $violations[] = 'decision_refusal';
        }

        if (
            preg_match('/Potentially Relevant Guideline Context/i', $answer) === 1
            || preg_match('/\b(?:ADA|JNC8|GOLD COPD|fasting plasma glucose|OGTT|HbA1c)\b/i', $answer) === 1
        ) {
            $violations[] = 'guideline_drift';
        }

        if (
            preg_match('/structured patient chart shows/i', $answer) === 1
            || preg_match('/What Is Available in the Chart/i', $answer) === 1
            || preg_match('/chart contains medications, problems, allergies/i', $answer) === 1
        ) {
            $violations[] = 'chart_dump';
        }

        if (preg_match('/"?labs"?\s*[:=]\s*\[\]/i', $answer) === 1) {
            $violations[] = 'empty_lab_dump';
        }

        return $violations;
    }

    private static function repoFile(string $relativePath): string
    {
        $path = dirname(__DIR__, 6) . '/' . $relativePath;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
