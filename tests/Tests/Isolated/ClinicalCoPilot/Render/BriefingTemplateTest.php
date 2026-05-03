<?php

/**
 * BriefingTemplateTest — locks the structured-payload renderer (S12).
 *
 * The renderer is the single source of truth for the doctor-facing 3-section
 * markdown layout. Both LLM-success and deterministic-fallback paths feed
 * the same payload shape into this renderer, which is what gives the panel
 * structural determinism.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Render;

use OpenEMR\ClinicalCoPilot\Render\BriefingTemplate;
use PHPUnit\Framework\TestCase;

final class BriefingTemplateTest extends TestCase
{
    public function testRendersThreeSectionsAlways(): void
    {
        $template = new BriefingTemplate();
        $output = $template->render($this->emptyPayload());

        // Headers always present, exactly once each, in deterministic order.
        self::assertSame(1, substr_count($output, 'TODAY:'));
        self::assertSame(1, substr_count($output, 'ATTENTION:'));
        self::assertSame(1, substr_count($output, 'KEY CONTEXT:'));
        self::assertLessThan(strpos($output, 'ATTENTION:'), strpos($output, 'TODAY:'));
        self::assertLessThan(strpos($output, 'KEY CONTEXT:'), strpos($output, 'ATTENTION:'));
    }

    public function testEmptySectionsRenderEmptyMessages(): void
    {
        $template = new BriefingTemplate();
        $output = $template->render($this->emptyPayload());

        self::assertStringContainsString('No same-day attention items flagged', $output);
        self::assertStringContainsString('No visit-day attention items flagged', $output);
        self::assertStringContainsString('No additional context recorded.', $output);
    }

    public function testRendersTodayItemsAsBullets(): void
    {
        $template = new BriefingTemplate();
        $payload = $this->emptyPayload();
        $payload['today'][] = [
            'id' => 't1',
            'tier' => 'critical',
            'text' => 'BP 142/117 — severely elevated, recheck on arrival',
            'source_flag_kind' => 'CriticalVitalSign',
            'source_record_id' => 42,
        ];

        $output = $template->render($payload);

        self::assertStringContainsString('- BP 142/117 — severely elevated, recheck on arrival', $output);
        self::assertStringNotContainsString('No same-day attention items flagged', $output);
    }

    public function testRendersKeyContextWhenPopulated(): void
    {
        $template = new BriefingTemplate();
        $payload = $this->emptyPayload();
        $payload['key_context'] = [
            'active_problems' => ['Hypertension', 'Type 2 diabetes'],
            'active_meds'     => ['Lisinopril 10 mg', 'Metformin 500 mg'],
            'allergies'       => [
                ['name' => 'Penicillin', 'severity' => 'severe'],
                ['name' => 'Latex',      'severity' => 'unknown'],
            ],
            'last_vitals' => ['date' => '2026-04-15', 'bp' => '142/117', 'trend_summary' => 'BP trending up'],
            'last_encounter_date' => '2026-04-15',
        ];

        $output = $template->render($payload);

        self::assertStringContainsString('Active problems: Hypertension; Type 2 diabetes', $output);
        self::assertStringContainsString('Active medications: Lisinopril 10 mg; Metformin 500 mg', $output);
        self::assertStringContainsString('Penicillin (severe)', $output);
        self::assertStringContainsString('Latex (unknown)', $output);
        self::assertStringContainsString('BP 142/117 on 2026-04-15 — BP trending up', $output);
        self::assertStringContainsString('Last encounter: 2026-04-15', $output);
    }

    public function testStructuralDeterminismSameInputSameOutput(): void
    {
        // The structural-determinism guarantee: the renderer is pure, so the
        // same input produces byte-identical output across N runs. Any flake
        // here means the renderer absorbed nondeterminism (clock, random,
        // hash-key order) and the doctor would see drift across reloads.
        $template = new BriefingTemplate();
        $payload = $this->emptyPayload();
        $payload['today'][] = [
            'tier' => 'critical',
            'text' => 'Critical item A',
            'source_flag_kind' => 'CriticalVitalSign',
        ];
        $payload['attention'][] = [
            'tier' => 'urgent',
            'text' => 'Urgent item B',
            'source_flag_kind' => 'PastDueReminder',
        ];

        $first = $template->render($payload);
        for ($i = 0; $i < 10; $i++) {
            self::assertSame($first, $template->render($payload), 'Render run ' . $i . ' diverged');
        }
    }

    /**
     * @return array{
     *   today: list<array<string, mixed>>,
     *   attention: list<array<string, mixed>>,
     *   key_context: array<string, mixed>
     * }
     */
    private function emptyPayload(): array
    {
        return [
            'today' => [],
            'attention' => [],
            'key_context' => [
                'active_problems' => [],
                'active_meds' => [],
                'allergies' => [],
                'last_vitals' => null,
                'last_encounter_date' => null,
            ],
        ];
    }
}
