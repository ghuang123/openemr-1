<?php

/**
 * EvidenceBundlePhase1Test — locks the Phase 1 evidence-type fields on
 * EvidenceBundle.
 *
 * The four new fields (immunizations, familyHistory, socialHistory,
 * procedures) all carry safe defaults so existing call sites continue to
 * compile without modification. This test asserts both the default-empty
 * shape and that populated values round-trip through evidenceHash() to
 * trigger cache invalidation when any of them change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use PHPUnit\Framework\TestCase;

final class EvidenceBundlePhase1Test extends TestCase
{
    public function testDefaultPhase1FieldsAreEmpty(): void
    {
        $bundle = $this->minimalBundle();

        // All four Phase 1 fields default to empty list / null when omitted —
        // this is what keeps existing FhirEvidenceSource / HybridEvidenceSource
        // call sites working without modification.
        self::assertSame([], $bundle->immunizations);
        self::assertSame([], $bundle->familyHistory);
        self::assertNull($bundle->socialHistory);
        self::assertSame([], $bundle->procedures);
    }

    public function testPhase1FieldsAcceptPopulatedValues(): void
    {
        $bundle = new EvidenceBundle(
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
            immunizations: [
                ['id' => 1, 'cvx' => '141', 'name' => '', 'date' => '2024-10-01', 'note' => null],
            ],
            familyHistory: [
                ['relation' => 'mother', 'condition' => 'HTN', 'age_of_onset' => null, 'deceased_age' => null],
            ],
            socialHistory: [
                'tobacco_status' => 'Never smoker',
                'alcohol_status' => null,
                'drugs_status'   => null,
                'occupation'     => 'Teacher',
                'exercise'       => null,
                'last_updated'   => '2026-04-01',
            ],
            procedures: [
                ['procedure_name' => 'Lipid Panel', 'ordered_date' => '2026-03-10', 'result_status' => 'complete', 'report_date' => '2026-03-12'],
            ],
        );

        self::assertCount(1, $bundle->immunizations);
        self::assertSame('141', $bundle->immunizations[0]['cvx']);
        self::assertCount(1, $bundle->familyHistory);
        self::assertSame('mother', $bundle->familyHistory[0]['relation']);
        self::assertNotNull($bundle->socialHistory);
        self::assertSame('Never smoker', $bundle->socialHistory['tobacco_status']);
        self::assertCount(1, $bundle->procedures);
        self::assertSame('Lipid Panel', $bundle->procedures[0]['procedure_name']);
    }

    public function testEvidenceHashChangesWhenImmunizationsChange(): void
    {
        $base = $this->minimalBundle();

        $withImms = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: $base->assembledAt,
            immunizations: [
                ['id' => 1, 'cvx' => '141', 'name' => '', 'date' => '2024-10-01', 'note' => null],
            ],
        );

        self::assertNotSame(
            $base->evidenceHash(),
            $withImms->evidenceHash(),
            'Adding an immunization must invalidate the cache hash',
        );
    }

    public function testEvidenceHashChangesWhenSocialHistoryChanges(): void
    {
        $base = $this->minimalBundle();

        $withSocial = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: $base->assembledAt,
            socialHistory: [
                'tobacco_status' => 'Current smoker',
                'alcohol_status' => null,
                'drugs_status'   => null,
                'occupation'     => null,
                'exercise'       => null,
                'last_updated'   => '2026-05-01',
            ],
        );

        self::assertNotSame(
            $base->evidenceHash(),
            $withSocial->evidenceHash(),
            'Adding social history must invalidate the cache hash',
        );
    }

    public function testEvidenceHashChangesWhenProceduresChange(): void
    {
        $base = $this->minimalBundle();

        $withProcs = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: $base->assembledAt,
            procedures: [
                ['procedure_name' => 'CBC', 'ordered_date' => '2026-03-10', 'result_status' => 'complete', 'report_date' => '2026-03-11'],
            ],
        );

        self::assertNotSame(
            $base->evidenceHash(),
            $withProcs->evidenceHash(),
            'Adding a procedure order must invalidate the cache hash',
        );
    }

    public function testPatientAgeAndSexDefaultToUnknown(): void
    {
        $bundle = $this->minimalBundle();
        self::assertNull($bundle->patientAgeYears, 'Default age must be null (not yet resolved)');
        self::assertNull($bundle->patientSex, 'Default sex must be null (not yet resolved)');
    }

    public function testPatientAgeAndSexRoundTrip(): void
    {
        $bundle = new EvidenceBundle(
            pid: 99,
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
        self::assertSame(19, $bundle->patientAgeYears);
        self::assertSame('Female', $bundle->patientSex);
    }

    public function testPatientAgeAndSexAffectEvidenceHash(): void
    {
        $base = $this->minimalBundle();

        $withAge = new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: $base->assembledAt,
            patientAgeYears: 19,
        );

        self::assertNotSame(
            $base->evidenceHash(),
            $withAge->evidenceHash(),
            'Setting patientAgeYears must change the evidence hash',
        );
    }

    private function minimalBundle(): EvidenceBundle
    {
        return new EvidenceBundle(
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
        );
    }
}
