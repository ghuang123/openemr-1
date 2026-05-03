<?php

/**
 * PromptRegistryPhase1Test — locks the prompt's chart-data block for the four
 * Phase 1 evidence types.
 *
 * Each new section (Social History, Immunizations, Family History, Procedure
 * Orders) renders only when populated and is omitted entirely when empty.
 * The model relies on these section headers verbatim — drift here changes
 * the prompt at the LLM seam.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PromptRegistryPhase1Test extends TestCase
{
    public function testChartDataBlockIncludesSocialHistorySection(): void
    {
        $bundle = $this->makeVerifiedBundle(socialHistory: [
            'tobacco_status' => 'Former smoker, quit 2018',
            'alcohol_status' => '2 drinks/week',
            'drugs_status'   => null,
            'occupation'     => 'Retired teacher',
            'exercise'       => 'Walks 30 min daily',
            'last_updated'   => '2026-04-15',
        ]);

        $block = PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringContainsString('## Social History', $block);
        self::assertStringContainsString('Tobacco: Former smoker, quit 2018', $block);
        self::assertStringContainsString('Alcohol: 2 drinks/week', $block);
        self::assertStringContainsString('Occupation: Retired teacher', $block);
        // Null fields are skipped — drugs not rendered when null.
        self::assertStringNotContainsString('Recreational drugs:', $block);
    }

    public function testChartDataBlockIncludesImmunizationsSection(): void
    {
        $bundle = $this->makeVerifiedBundle(immunizations: [
            ['id' => 1, 'cvx' => '141', 'name' => '', 'date' => '2024-10-01', 'note' => 'Annual flu'],
            ['id' => 2, 'cvx' => '20',  'name' => '', 'date' => '2010-04-12', 'note' => null],
        ]);

        $block = PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringContainsString('## Immunizations', $block);
        self::assertStringContainsString('CVX 141', $block);
        self::assertStringContainsString('on 2024-10-01', $block);
        self::assertStringContainsString('Annual flu', $block);
        self::assertStringContainsString('CVX 20', $block);
    }

    public function testChartDataBlockIncludesFamilyHistorySection(): void
    {
        $bundle = $this->makeVerifiedBundle(familyHistory: [
            ['relation' => 'mother', 'condition' => 'Diabetes type 2', 'age_of_onset' => '52', 'deceased_age' => null],
            ['relation' => 'father', 'condition' => 'CAD', 'age_of_onset' => null, 'deceased_age' => '78'],
        ]);

        $block = PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringContainsString('## Family History', $block);
        self::assertStringContainsString('mother: Diabetes type 2', $block);
        self::assertStringContainsString('onset age 52', $block);
        self::assertStringContainsString('father: CAD', $block);
        self::assertStringContainsString('deceased age 78', $block);
    }

    public function testChartDataBlockIncludesProceduresSection(): void
    {
        $bundle = $this->makeVerifiedBundle(procedures: [
            ['procedure_name' => 'Lipid Panel', 'ordered_date' => '2026-04-15', 'result_status' => 'complete', 'report_date' => '2026-04-16'],
            ['procedure_name' => 'BMP',         'ordered_date' => '2026-02-20', 'result_status' => null,       'report_date' => null],
        ]);

        $block = PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringContainsString('## Procedure Orders', $block);
        self::assertStringContainsString('Lipid Panel', $block);
        self::assertStringContainsString('ordered 2026-04-15', $block);
        self::assertStringContainsString('[complete]', $block);
        self::assertStringContainsString('reported 2026-04-16', $block);
        // Pending order with no report renders [no report] sentinel.
        self::assertStringContainsString('[no report]', $block);
    }

    public function testChartDataBlockOmitsPhase1SectionsWhenEmpty(): void
    {
        $bundle = $this->makeVerifiedBundle();

        $block = PromptRegistry::buildChartDataBlock($bundle);

        // None of the four Phase 1 sections should render on an empty bundle —
        // empty sections waste tokens and confuse the model.
        self::assertStringNotContainsString('## Social History', $block);
        self::assertStringNotContainsString('## Immunizations', $block);
        self::assertStringNotContainsString('## Family History', $block);
        self::assertStringNotContainsString('## Procedure Orders', $block);
    }

    public function testChartDataBlockContainsAgeAndSexWhenKnown(): void
    {
        $evidence = new \OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle(
            pid: 3,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-05-03T00:00:00+00:00'),
            patientAgeYears: 19,
            patientSex: 'Female',
        );
        $bundle = (new \OpenEMR\ClinicalCoPilot\Verification\VerificationLayer(new \Psr\Log\NullLogger()))->verify($evidence);
        $block  = \OpenEMR\ClinicalCoPilot\Llm\PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringContainsString('Patient age: 19 years', $block);
        self::assertStringContainsString('sex: Female', $block);
    }

    public function testChartDataBlockOmitsAgeLineWhenNull(): void
    {
        $evidence = new \OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle(
            pid: 3,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-05-03T00:00:00+00:00'),
            patientAgeYears: null,
            patientSex: null,
        );
        $bundle = (new \OpenEMR\ClinicalCoPilot\Verification\VerificationLayer(new \Psr\Log\NullLogger()))->verify($evidence);
        $block  = \OpenEMR\ClinicalCoPilot\Llm\PromptRegistry::buildChartDataBlock($bundle);

        self::assertStringNotContainsString('Patient age:', $block);
    }

    public function testSystemPromptContainsAgeAppropriatenessConstraint(): void
    {
        $prompt = \OpenEMR\ClinicalCoPilot\Llm\PromptRegistry::buildBriefingSystemPrompt();
        self::assertStringContainsString('age- and sex-appropriate', $prompt);
    }

    /**
     * @param list<array<string, mixed>>      $immunizations
     * @param list<array<string, mixed>>      $familyHistory
     * @param array<string, mixed>|null       $socialHistory
     * @param list<array<string, mixed>>      $procedures
     */
    private function makeVerifiedBundle(
        array $immunizations = [],
        array $familyHistory = [],
        ?array $socialHistory = null,
        array $procedures = [],
    ): VerifiedBundle {
        $evidence = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-05-01T00:00:00+00:00'),
            immunizations: $immunizations,
            familyHistory: $familyHistory,
            socialHistory: $socialHistory,
            procedures: $procedures,
        );

        return (new VerificationLayer(new NullLogger()))->verify($evidence);
    }
}
