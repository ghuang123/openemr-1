<?php

/**
 * ClarifySurfaceVisibilityTest — locks Path B starter answers against blank drawer regressions.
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

final class ClarifySurfaceVisibilityTest extends TestCase
{
    private function panel(): string
    {
        $path = __DIR__ . '/../../../../../templates/patient/copilot/panel.html.twig';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function testClarifyingStateKeepsAnswerSurfaceVisible(): void
    {
        $panel = $this->panel();

        self::assertStringContainsString(
            "CP.\$stateBriefed.prop('hidden', !(phase === 'briefed' || phase === 'clarifying'));",
            $panel
        );
        self::assertStringContainsString("data-cp-starter=\"meds_adherence\"", $panel);
        self::assertStringContainsString("questionType: 'meds_adherence'", $panel);
    }
}
