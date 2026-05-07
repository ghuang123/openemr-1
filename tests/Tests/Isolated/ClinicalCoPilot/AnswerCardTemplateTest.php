<?php

/**
 * AnswerCardTemplateTest — locks the inert Twig component contract used by
 * the JavaScript Brief-me renderer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use PHPUnit\Framework\TestCase;

final class AnswerCardTemplateTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    private function readTemplate(string $relativePath): string
    {
        $path = $this->repoRoot() . '/' . $relativePath;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testAnswerCardTemplateExposesRendererSlots(): void
    {
        $template = $this->readTemplate('templates/patient/copilot/components/answer-card.html.twig');

        $this->assertStringContainsString('id="cp-answer-card-template"', $template);
        $this->assertStringContainsString('cp-answer-card__index', $template);
        $this->assertStringContainsString('cp-answer-card__tier', $template);
        $this->assertStringContainsString('cp-answer-card__title', $template);
        $this->assertStringContainsString('cp-answer-card__content', $template);
    }

    public function testSourcePillTemplateUsesFocusableButtons(): void
    {
        $template = $this->readTemplate('templates/patient/copilot/components/source-pills.html.twig');

        $this->assertStringContainsString('id="cp-source-pills-template"', $template);
        $this->assertStringContainsString('id="cp-source-pill-template"', $template);
        $this->assertStringContainsString('<button type="button"', $template);
    }

    public function testStatTemplateExposesRendererSlots(): void
    {
        $template = $this->readTemplate('templates/patient/copilot/components/stat.html.twig');

        $this->assertStringContainsString('id="cp-stat-row-template"', $template);
        $this->assertStringContainsString('cp-stat-row__label', $template);
        $this->assertStringContainsString('cp-stat-row__value', $template);
    }

    public function testPanelIncludesAllPhaseEComponents(): void
    {
        $panel = $this->readTemplate('templates/patient/copilot/panel.html.twig');

        $this->assertStringContainsString("patient/copilot/components/answer-card.html.twig", $panel);
        $this->assertStringContainsString("patient/copilot/components/stat.html.twig", $panel);
        $this->assertStringContainsString("patient/copilot/components/source-pills.html.twig", $panel);
    }
}
