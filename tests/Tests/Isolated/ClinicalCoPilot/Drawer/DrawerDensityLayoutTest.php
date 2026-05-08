<?php

/**
 * DrawerDensityLayoutTest — locks the wider drawer and compact source rail layout.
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

final class DrawerDensityLayoutTest extends TestCase
{
    private function panel(): string
    {
        $path = __DIR__ . '/../../../../../templates/patient/copilot/panel.html.twig';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function testDrawerUsesHalfPageWidthAndCompactSourcesRail(): void
    {
        $panel = $this->panel();

        self::assertStringContainsString('width: clamp(640px, 50vw, 860px);', $panel);
        self::assertStringContainsString('max-width: 100vw;', $panel);
        self::assertStringContainsString('.cp-trust-row #cp-sources.cp-sources--inline', $panel);
        self::assertStringContainsString('.cp-sources-msg:has(.cp-sources-filename)', $panel);
        self::assertStringContainsString('.cp-trust-row #cp-sources .cp-sources-chips', $panel);
        self::assertStringContainsString('.cp-trust-row #cp-sources .cp-sources-actions', $panel);
        self::assertStringContainsString('id="cp-sources-detail"', $panel);
        self::assertStringContainsString('class="cp-sources-detail__chips"', $panel);
        self::assertStringContainsString('display: none;', $panel);
        self::assertStringContainsString('class="cp-citation-modal__panel"', $panel);
    }

    public function testSourcesBadgeLivesBesideBriefingFreshness(): void
    {
        $panel = $this->panel();
        $freshnessPos = strpos($panel, 'id="cp-freshness-badge"');
        $sourcesPos = strpos($panel, 'id="cp-sources"');
        $confidencePos = strpos($panel, 'id="cp-confidence-badge"');

        self::assertIsInt($freshnessPos);
        self::assertIsInt($sourcesPos);
        self::assertIsInt($confidencePos);
        self::assertGreaterThan($freshnessPos, $sourcesPos);
        self::assertLessThan($confidencePos, $sourcesPos);
    }

    public function testSourceDetailsLiveUnderBriefing(): void
    {
        $panel = $this->panel();
        $briefingPos = strpos($panel, 'id="cp-briefing-text"');
        $detailPos = strpos($panel, 'id="cp-sources-detail"');
        $questionsPos = strpos($panel, 'id="cp-patient-questions-card"');

        self::assertIsInt($briefingPos);
        self::assertIsInt($detailPos);
        self::assertIsInt($questionsPos);
        self::assertGreaterThan($briefingPos, $detailPos);
        self::assertLessThan($questionsPos, $detailPos);
    }
}
