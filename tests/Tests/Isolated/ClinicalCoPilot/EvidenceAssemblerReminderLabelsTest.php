<?php

/**
 * EvidenceAssemblerReminderLabelsTest — verifies the three-tier label resolution chain
 * (DB list_options → FALLBACK_RULE_LABELS → raw key) used by fetchClinicalReminders().
 *
 * The tests exercise resolveReminderLabels() directly, passing empty label maps to
 * simulate a missing list_options seed (e.g. schema drift), which is the exact
 * scenario that produced the "do past_due" garbage in the briefing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * Expose resolveReminderLabels() publicly so we can call it from tests without
 * needing a live DB or the clinical_rules.php infrastructure.
 */
final class TestableEvidenceAssembler extends EvidenceAssembler
{
    /**
     * @param list<mixed>           $rawActions
     * @param array<string, string> $categoryLabels
     * @param array<string, string> $itemLabels
     * @return list<array{category: string, item: string, due_status: string}>
     */
    public function publicResolveReminderLabels(
        array $rawActions,
        array $categoryLabels,
        array $itemLabels
    ): array {
        return $this->resolveReminderLabels($rawActions, $categoryLabels, $itemLabels);
    }
}

final class EvidenceAssemblerReminderLabelsTest extends TestCase
{
    private TestableEvidenceAssembler $assembler;

    protected function setUp(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 00:00:00');
            }
        };

        $this->assembler = new TestableEvidenceAssembler($clock, new NullLogger());
    }

    // ------------------------------------------------------------------
    // Case 1: Known category key in FALLBACK_RULE_LABELS
    // ------------------------------------------------------------------

    public function testKnownCategoryKeyResolvedFromFallbackMapWhenDbEmpty(): void
    {
        $rawActions = [
            ['category' => 'act_cat_measure', 'item' => 'act_bp', 'due_status' => 'due'],
        ];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, [], []);

        $this->assertCount(1, $result);
        $this->assertSame('Measurement', $result[0]['category'], 'act_cat_measure should map to "Measurement"');
    }

    // ------------------------------------------------------------------
    // Case 2: Known item key in FALLBACK_RULE_LABELS
    // ------------------------------------------------------------------

    public function testKnownItemKeyResolvedFromFallbackMapWhenDbEmpty(): void
    {
        $rawActions = [
            ['category' => 'act_cat_measure', 'item' => 'act_hemo_a1c', 'due_status' => 'past_due'],
        ];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, [], []);

        $this->assertCount(1, $result);
        $this->assertSame('Hemoglobin A1C', $result[0]['item'], 'act_hemo_a1c should map to "Hemoglobin A1C"');
    }

    // ------------------------------------------------------------------
    // Case 3: Completely unknown key gracefully degrades to raw key
    // ------------------------------------------------------------------

    public function testUnknownKeyDegradesToRawKeyAsLastResort(): void
    {
        $rawActions = [
            ['category' => 'act_cat_custom_xyz', 'item' => 'act_custom_item_999', 'due_status' => 'due'],
        ];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, [], []);

        $this->assertCount(1, $result);
        $this->assertSame(
            'act_cat_custom_xyz',
            $result[0]['category'],
            'Unrecognized category key should fall through to the raw key'
        );
        $this->assertSame(
            'act_custom_item_999',
            $result[0]['item'],
            'Unrecognized item key should fall through to the raw key'
        );
    }

    // ------------------------------------------------------------------
    // Case 4: The exact "do past_due" garbage reported in the field
    // ------------------------------------------------------------------

    public function testBareDoPastDueKeysResolveToHumanReadableLabels(): void
    {
        // Simulates the raw action that produced "[PAST DUE] do: past_due" in the briefing
        $rawActions = [
            ['category' => 'do', 'item' => 'past_due', 'due_status' => 'past_due'],
        ];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, [], []);

        $this->assertCount(1, $result);
        $this->assertSame(
            'Action',
            $result[0]['category'],
            '"do" should humanize to "Action" via the fallback map'
        );
        $this->assertSame(
            'Past Due',
            $result[0]['item'],
            '"past_due" should humanize to "Past Due" via the fallback map'
        );
    }

    // ------------------------------------------------------------------
    // Case 5: DB labels take priority over fallback map
    // ------------------------------------------------------------------

    public function testDbLabelsTakePriorityOverFallbackMap(): void
    {
        // DB provides a custom label for a key that also exists in the fallback map
        $rawActions = [
            ['category' => 'act_cat_measure', 'item' => 'act_bp', 'due_status' => 'due'],
        ];
        $dbCategoryLabels = ['act_cat_measure' => 'Custom Measurement Label'];
        $dbItemLabels     = ['act_bp' => 'Custom BP Label'];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, $dbCategoryLabels, $dbItemLabels);

        $this->assertCount(1, $result);
        $this->assertSame(
            'Custom Measurement Label',
            $result[0]['category'],
            'DB label must take priority over the fallback map'
        );
        $this->assertSame(
            'Custom BP Label',
            $result[0]['item'],
            'DB label must take priority over the fallback map'
        );
    }

    // ------------------------------------------------------------------
    // Case 6: Actions without due_status are skipped
    // ------------------------------------------------------------------

    public function testActionsWithoutDueStatusAreSkipped(): void
    {
        $rawActions = [
            ['category' => 'act_cat_measure', 'item' => 'act_bp'],             // missing due_status
            ['category' => 'act_cat_treat', 'item' => 'act_influvacc', 'due_status' => 'due'],
        ];

        $result = $this->assembler->publicResolveReminderLabels($rawActions, [], []);

        $this->assertCount(1, $result, 'Action without due_status should be skipped');
        $this->assertSame('Treatment', $result[0]['category']);
        $this->assertSame('Influenza Vaccine', $result[0]['item']);
    }
}
