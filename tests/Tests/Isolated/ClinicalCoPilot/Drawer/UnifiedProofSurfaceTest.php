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

        self::assertStringContainsString('aria-label="Chart loading"', $panel);
        self::assertStringContainsString('● Chart loading', $panel);
        self::assertStringContainsString('● Chart synced', $panel);
        self::assertStringNotContainsString('● Chart loaded', $panel);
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
}
