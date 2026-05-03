<?php

/**
 * PostGenerationValidatorPhase1Test — locks the deterministic-fallback
 * rendering of the four Phase 1 evidence types.
 *
 * The fallback path is the safety net when the LLM output fails validation;
 * its sections must therefore be deterministic and recognized by the JS
 * section-deriver (lines ending in `:`). When a Phase 1 slice is empty the
 * corresponding section must not appear at all.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Validation;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PostGenerationValidatorPhase1Test extends TestCase
{
    private PostGenerationValidator $validator;
    private VerificationLayer $verificationLayer;

    protected function setUp(): void
    {
        $this->validator         = new PostGenerationValidator(new NullLogger());
        $this->verificationLayer = new VerificationLayer(new NullLogger());
    }

    public function testFallbackIncludesSocialHistorySection(): void
    {
        $bundle = $this->makeVerifiedBundle(socialHistory: [
            'tobacco_status' => 'Never smoker',
            'alcohol_status' => 'Occasional',
            'drugs_status'   => null,
            'occupation'     => 'Engineer',
            'exercise'       => null,
            'last_updated'   => '2026-04-01',
        ]);

        $fallback = $this->validator->buildSafeFallback($bundle);

        self::assertStringContainsString('Social history:', $fallback);
        self::assertStringContainsString('Tobacco: Never smoker', $fallback);
        self::assertStringContainsString('Alcohol: Occasional', $fallback);
        self::assertStringContainsString('Occupation: Engineer', $fallback);
    }

    public function testFallbackIncludesImmunizationsSection(): void
    {
        $bundle = $this->makeVerifiedBundle(immunizations: [
            ['id' => 1, 'cvx' => '141', 'name' => '', 'date' => '2024-10-01', 'note' => null],
        ]);

        $fallback = $this->validator->buildSafeFallback($bundle);

        self::assertStringContainsString('Immunizations:', $fallback);
        self::assertStringContainsString('CVX 141', $fallback);
        self::assertStringContainsString('2024-10-01', $fallback);
    }

    public function testFallbackIncludesFamilyHistorySection(): void
    {
        $bundle = $this->makeVerifiedBundle(familyHistory: [
            ['relation' => 'mother', 'condition' => 'HTN', 'age_of_onset' => null, 'deceased_age' => null],
            ['relation' => 'father', 'condition' => 'CAD', 'age_of_onset' => null, 'deceased_age' => null],
        ]);

        $fallback = $this->validator->buildSafeFallback($bundle);

        self::assertStringContainsString('Family history:', $fallback);
        self::assertStringContainsString('Mother: HTN', $fallback);
        self::assertStringContainsString('Father: CAD', $fallback);
    }

    public function testFallbackIncludesProceduresSection(): void
    {
        $bundle = $this->makeVerifiedBundle(procedures: [
            ['procedure_name' => 'Lipid Panel', 'ordered_date' => '2026-04-15', 'result_status' => 'complete', 'report_date' => '2026-04-16'],
            ['procedure_name' => 'BMP',         'ordered_date' => '2026-02-20', 'result_status' => null,       'report_date' => null],
        ]);

        $fallback = $this->validator->buildSafeFallback($bundle);

        self::assertStringContainsString('Procedure orders:', $fallback);
        self::assertStringContainsString('Lipid Panel', $fallback);
        self::assertStringContainsString('ordered 2026-04-15', $fallback);
        self::assertStringContainsString('[complete]', $fallback);
        self::assertStringContainsString('[no report]', $fallback);
    }

    public function testFallbackOmitsPhase1SectionsWhenEmpty(): void
    {
        $bundle = $this->makeVerifiedBundle();

        $fallback = $this->validator->buildSafeFallback($bundle);

        self::assertStringNotContainsString('Social history:', $fallback);
        self::assertStringNotContainsString('Immunizations:', $fallback);
        self::assertStringNotContainsString('Family history:', $fallback);
        self::assertStringNotContainsString('Procedure orders:', $fallback);
    }

    public function testFabricatedDateRuleHonorsImmunizationDates(): void
    {
        // Immunization administered in 2018 — output that mentions "2018"
        // must NOT trip Rule 5 (FabricatedDate) because the year is anchored
        // in the evidence bundle.
        $bundle = $this->makeVerifiedBundle(immunizations: [
            ['id' => 1, 'cvx' => '20', 'name' => '', 'date' => '2018-04-12', 'note' => null],
        ]);
        $output = 'Tdap administered 2018 per immunization record.';

        $violations = $this->validator->validate($output, $bundle);

        $kinds = array_map(static fn ($v) => $v->kind, $violations);
        self::assertNotContains(
            \OpenEMR\ClinicalCoPilot\Validation\ViolationKind::FabricatedDate,
            $kinds,
            'Year present in immunization evidence must not trigger FabricatedDate',
        );
    }

    public function testFabricatedDateRuleHonorsProcedureDates(): void
    {
        $bundle = $this->makeVerifiedBundle(procedures: [
            ['procedure_name' => 'A1c', 'ordered_date' => '2019-03-10', 'result_status' => 'complete', 'report_date' => '2019-03-12'],
        ]);
        $output = 'Last A1c on file from 2019.';

        $violations = $this->validator->validate($output, $bundle);

        $kinds = array_map(static fn ($v) => $v->kind, $violations);
        self::assertNotContains(
            \OpenEMR\ClinicalCoPilot\Validation\ViolationKind::FabricatedDate,
            $kinds,
        );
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

        return $this->verificationLayer->verify($evidence);
    }
}
