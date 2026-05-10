<?php

/**
 * UnifiedProofSurfaceTest — locks the Co-Pilot drawer contract that live
 * questions, scribe insights, evidence chips, and chart writeback read as one
 * proof surface instead of separate features.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Drawer;

use PHPUnit\Framework\TestCase;

final class UnifiedProofSurfaceTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 5);
    }

    private function read(string $relativePath): string
    {
        $path = $this->repoRoot() . '/' . $relativePath;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testDrawerUsesUnifiedProofAndWritebackPrimitives(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString('cp-proof-chain', $panel);
        self::assertStringContainsString('cp-proof-chip--pdf', $panel);
        self::assertStringContainsString('cp-writeback-bar', $panel);
        self::assertStringContainsString('View in chart', $panel);
        self::assertStringContainsString('Ready to write to ', $panel);
        self::assertStringContainsString('CP._focusChartDestination', $panel);
        self::assertStringContainsString('CP._appendProofChip', $panel);
        self::assertStringNotContainsString('fonts.googleapis.com', $panel);
    }

    public function testSourcePillsExposeEvidenceKinds(): void
    {
        $css = $this->read('public/copilot/css/copilot-indigo.css');
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString('cp-source-pill--chart', $css);
        self::assertStringContainsString('cp-source-pill--pdf', $css);
        self::assertStringContainsString('cp-source-pill--transcript', $css);
        self::assertStringContainsString("data-source-kind', kind", $panel);
    }

    public function testClarifyAnswersRenderStructuredCitationChips(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString('CP._renderClarifyCitationChips', $panel);
        self::assertStringContainsString('CP._normalizeClarifyCitations(data.citations || [])', $panel);
        self::assertStringContainsString('CP._citationDocumentId', $panel);
        self::assertStringContainsString('class="cp-source-pill mono"', $panel);
        self::assertStringContainsString('$pill.addClass(\'cp-fact-chip\');', $panel);
        self::assertStringContainsString(".attr('data-source-type', citation.source_type)", $panel);
        self::assertStringContainsString(".attr('data-document-id', documentId)", $panel);
        self::assertStringContainsString(".attr('data-quote', citation.quote_or_value)", $panel);
        self::assertStringNotContainsString('data && data.citations' . "\n        ].forEach", $panel);
    }

    public function testClarifyAnswerProseStillRendersWhenStructuredArtifactExists(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString("var answerText = String(data.answer || '').trim();", $panel);
        self::assertStringContainsString('if (answerText) {', $panel);
        self::assertStringContainsString('if (data.artifact) {', $panel);
        self::assertStringContainsString('CP._renderClarifyArtifact($bubble, data.artifact);', $panel);
        self::assertStringContainsString('} else if (!answerText) {', $panel);

        $answerPos = strpos($panel, 'if (answerText) {');
        $artifactPos = strpos($panel, 'if (data.artifact) {');
        self::assertIsInt($answerPos);
        self::assertIsInt($artifactPos);
        self::assertLessThan($artifactPos, $answerPos);
    }

    public function testLatestLabsArtifactRendersCitationChipsForPdfRows(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString("type === 'latest_labs'", $panel);
        self::assertStringContainsString('CP._renderLatestLabsArtifact($bubble, artifact);', $panel);
        self::assertStringContainsString('cp-latest-labs-table', $panel);
        self::assertStringContainsString('CP._appendLatestLabSourceCell($tr, row.citation || null);', $panel);
        self::assertStringContainsString('CP._artifactOwnsSourceChips(data.artifact || null)', $panel);
        self::assertStringContainsString('!artifactOwnsSourceChips', $panel);
        self::assertStringContainsString('class="cp-source-pill mono"', $panel);
        self::assertStringContainsString('opensPreview = kind === \'pdf\' && documentId !== \'\'', $panel);
        self::assertStringContainsString(".attr('data-region', citation.field_or_chunk_id)", $panel);
        self::assertStringContainsString(".attr('data-quote', citation.quote_or_value)", $panel);
    }

    public function testClarifyCarriesCurrentUploadDocumentIdWhenQuestionReferencesUpload(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');
        $sources = $this->read('public/copilot/js/copilot-sources.js');
        $ajax = $this->read('interface/patient_file/summary/clinical_copilot_ajax.php');

        self::assertStringContainsString('copilot:source-document-selected', $sources);
        self::assertStringContainsString('window.__CopilotLastUploadedDocumentId', $sources);
        self::assertStringContainsString('CP._questionReferencesCurrentUpload(question)', $panel);
        self::assertStringContainsString('payload.source_document_id = sourceDocumentId;', $panel);
        self::assertStringContainsString("filter_input(INPUT_POST, 'source_document_id'", $ajax);
        self::assertStringContainsString('justUploadedDocId: $sourceDocumentId', $ajax);
    }

    public function testClarifyRejectsOpaqueTokenLikeQuestionsBeforeAnswering(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');
        $ajax = $this->read('interface/patient_file/summary/clinical_copilot_ajax.php');

        self::assertStringContainsString('autocomplete="off"', $panel);
        self::assertStringContainsString('CP._clarifyQuestionValidationError(q)', $panel);
        self::assertStringContainsString('CP._looksLikeOpaqueQuestionToken', $panel);
        self::assertStringContainsString('That does not look like a clinical question. Please retype the question.', $panel);
        self::assertStringContainsString('copilot_question_looks_like_opaque_token', $ajax);
        self::assertStringContainsString("copilot_error(400, 'ERR_INVALID_QUESTION'", $ajax);
        self::assertStringContainsString("'error_code' => 'ERR_INVALID_QUESTION'", $ajax);
    }

    public function testChartWriteResponseIncludesSectionAnchorMetadata(): void
    {
        $ajax = $this->read('interface/patient_file/summary/clinical_copilot_ajax.php');

        self::assertStringContainsString("'chart_target_category' => \$chartWriteCategory", $ajax);
        self::assertStringContainsString("'chart_anchor'      => \$chartWriteAnchor", $ajax);
        self::assertStringContainsString("'chart_write_external_id' => \$chartWriteExternalId", $ajax);
        self::assertStringContainsString("'medical_problem_ps_expand'", $ajax);
        self::assertStringContainsString("'medication_ps_expand'", $ajax);
        self::assertStringContainsString("'allergy_ps_expand'", $ajax);
        self::assertStringContainsString("'pnotes_ps_expand'", $ajax);
    }

    public function testHeaderUsesLoadingCopyAndBriefingAvoidsDuplicateSourcePills(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');
        $sources = $this->read('public/copilot/js/copilot-sources.js');

        self::assertStringContainsString('aria-label="Chart loaded"', $panel);
        self::assertStringContainsString('● Chart loading', $panel);
        self::assertStringContainsString('● Chart loaded', $panel);
        self::assertStringContainsString('● Chart synced', $panel);
        self::assertStringNotContainsString('● Syncing chart', $panel);
        self::assertStringContainsString("CP._setChartSyncPill('syncing', '● Chart loading')", $panel);
        self::assertStringContainsString("CP._setChartSyncPill('ready', '● Chart synced')", $panel);
        self::assertStringContainsString('CP._isChartSyncReady', $panel);
        self::assertStringContainsString("copilot:sources-' + name", $sources);
        self::assertStringContainsString("SourcesController._syncHeaderPill(name)", $sources);
        self::assertStringContainsString("text = '● Chart synced'", $sources);
        self::assertStringContainsString("SourcesController._emitStatus('loading'", $sources);
        self::assertStringContainsString("SourcesController._emitStatus('synced'", $sources);
        self::assertStringContainsString("SourcesController._emitStatus('error'", $sources);
        self::assertStringContainsString(
            'Rendering the same trace/PDF/fact chips under the briefing made',
            $panel
        );
        self::assertStringContainsString("CP.\$briefingText.find('> .cp-source-pills').remove();", $panel);
        self::assertStringContainsString('CP._displayModelLabel', $panel);
        self::assertStringContainsString("return 'chart-only fallback';", $panel);
    }

    public function testLiveQuestionsHaveQualityDedupeAndPlainAnswerFormatting(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');
        $prompt = $this->read('src/ClinicalCoPilot/Llm/PromptRegistry.php');

        self::assertStringContainsString('CP._normalizeLiveQuestion', $panel);
        self::assertStringContainsString('CP._liveQuestionIntent', $panel);
        self::assertStringContainsString("intent === CP._qaLastIntent", $panel);
        self::assertStringContainsString('CP._formatLiveQueryAnswer', $panel);
        self::assertStringContainsString('Do not use Markdown, tables, pipes, bullets, or bold text.', $prompt);
    }

    public function testBriefingFallsBackWhenProviderIsUnavailable(): void
    {
        $service = $this->read('src/ClinicalCoPilot/Service/CoPilotService.php');

        self::assertStringContainsString('catch (CoPilotException $e)', $service);
        self::assertStringContainsString('ClinicalCoPilot: LLM unavailable; using deterministic briefing fallback', $service);
        self::assertStringContainsString('clinical_copilot.provider_fallback_used', $service);
        self::assertStringContainsString("modelId: 'provider-unavailable'", $service);
        self::assertStringContainsString('$this->validator->buildSafeFallbackStructured($bundle)', $service);
    }

    public function testSessionCreationNormalizesAjaxPayloadBeforeTokenCheck(): void
    {
        $panel = $this->read('templates/patient/copilot/panel.html.twig');

        self::assertStringContainsString('CP._normalizeAjaxPayload', $panel);
        self::assertStringContainsString("if (payload.data && typeof payload.data === 'object')", $panel);
        self::assertStringContainsString("if (payload.session && typeof payload.session === 'object')", $panel);
        self::assertStringContainsString("data = CP._normalizeAjaxPayload(data);\n            if (data && data.token)", $panel);
        self::assertStringContainsString("CP.errorMsg      = CP._payloadError(data, 'Failed to create a co-pilot session.');", $panel);
    }
}
