<?php

/**
 * FallbackJsonShapeTest — locks the structured-fallback contract (S12).
 *
 * The deterministic fallback emits the SAME JSON shape as the LLM-success
 * path so the renderer (BriefingTemplate) produces an identical 3-card
 * layout regardless of which path was taken. This is the
 * "structural-determinism guarantee" — verified across N runs of the same
 * input below.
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
use OpenEMR\ClinicalCoPilot\Render\BriefingTemplate;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class FallbackJsonShapeTest extends TestCase
{
    private PostGenerationValidator $validator;
    private VerificationLayer $verifier;

    protected function setUp(): void
    {
        $this->validator = new PostGenerationValidator(new NullLogger());
        $this->verifier  = new VerificationLayer(new NullLogger());
    }

    public function testFallbackEmitsCanonicalShape(): void
    {
        $bundle = $this->makeBundleForLekishaClass();

        $structured = $this->validator->buildSafeFallbackStructured($bundle);

        // Top-level keys present and ordered.
        self::assertArrayHasKey('today', $structured);
        self::assertArrayHasKey('attention', $structured);
        self::assertArrayHasKey('key_context', $structured);
        self::assertSame(['today', 'attention', 'key_context'], array_keys($structured));

        // key_context keys present and ordered.
        $expectedKcKeys = ['active_problems', 'active_meds', 'allergies', 'last_vitals', 'last_encounter_date'];
        self::assertSame($expectedKcKeys, array_keys($structured['key_context']));
    }

    public function testFallbackPassesItsOwnValidator(): void
    {
        $bundle = $this->makeBundleForLekishaClass();

        $structured = $this->validator->buildSafeFallbackStructured($bundle);
        $violations = $this->validator->validateStructured($structured, $bundle);

        self::assertCount(0, $violations, 'Fallback shape must satisfy validateStructured()');
    }

    public function testFallbackRendersThroughTemplate(): void
    {
        $bundle = $this->makeBundleForLekishaClass();

        $structured = $this->validator->buildSafeFallbackStructured($bundle);
        $rendered = (new BriefingTemplate())->render($structured);

        self::assertStringContainsString('TODAY:', $rendered);
        self::assertStringContainsString('ATTENTION:', $rendered);
        self::assertStringContainsString('KEY CONTEXT:', $rendered);
        // Critical vital flag present in fallback today section.
        self::assertStringContainsString('Active problems:', $rendered);
    }

    public function testStructuralDeterminismAcrossTenRuns(): void
    {
        // Same input × 10 fallback runs → byte-identical structured shape.
        // This is the contract that lets the doctor see consistent layout
        // across reloads when the LLM is unavailable.
        $bundle = $this->makeBundleForLekishaClass();

        $first = json_encode($this->validator->buildSafeFallbackStructured($bundle));
        self::assertIsString($first);

        for ($i = 0; $i < 10; $i++) {
            $next = json_encode($this->validator->buildSafeFallbackStructured($bundle));
            self::assertSame($first, $next, 'Fallback run ' . $i . ' diverged from first');
        }
    }

    public function testCriticalVitalRoutesToTodaySection(): void
    {
        $bundle = $this->makeBundleForLekishaClass();

        $structured = $this->validator->buildSafeFallbackStructured($bundle);

        // The verifier raises CriticalVitalSign for BP 142/117 (diastolic ≥ 110)
        // and that flag must appear in `today`, not `attention`.
        $todayKinds = array_map(
            static fn (array $i) => $i['source_flag_kind'],
            $structured['today']
        );
        self::assertContains('CriticalVitalSign', $todayKinds);
    }

    /**
     * Lekisha-class patient: severe-range BP, an allergy with no documented
     * reaction, an active problem, an active medication. This is the
     * fixture the panel demos against.
     */
    private function makeBundleForLekishaClass(): VerifiedBundle
    {
        $evidence = new EvidenceBundle(
            pid: 9999,
            medications: [
                ['id' => 11, 'title' => 'Lisinopril', 'begdate' => '2024-01-01', 'enddate' => null,
                 'dosage' => '10 mg', 'route' => null, 'size' => null, 'interval' => null,
                 'drug_id' => null, 'active' => 1],
            ],
            allergies: [
                ['id' => 21, 'title' => 'Penicillin', 'begdate' => null, 'enddate' => null,
                 'reaction' => null, 'reaction_title' => null, 'severity' => null,
                 'verification_status' => null],
            ],
            encounters: [
                ['id' => 31, 'date' => '2026-04-15', 'reason' => 'Follow-up visit',
                 'facility' => null, 'provider_id' => null],
            ],
            notes: [],
            problems: [
                ['id' => 41, 'title' => 'Essential hypertension', 'diagnosis' => null,
                 'begdate' => '2023-01-01', 'enddate' => null, 'status' => null],
            ],
            vitals: [
                'id' => 51, 'date' => '2026-04-15 10:30:00',
                'bps' => 142, 'bpd' => 117, 'pulse' => 88,
                'temperature' => 98.4, 'weight' => 180, 'height' => null,
                'BMI' => 27.5, 'BMI_status' => null, 'oxygen_saturation' => null,
                'respiration' => null, 'pulse_oximetry' => null, 'note' => null,
            ],
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-05-01T00:00:00+00:00'),
        );

        return $this->verifier->verify($evidence);
    }
}
