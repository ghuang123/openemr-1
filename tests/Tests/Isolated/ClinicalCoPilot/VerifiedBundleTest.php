<?php

/**
 * VerifiedBundleTest — covers accessors on the VerifiedBundle DTO.
 *
 * Focus: tier-aware question ordering powers the panel UI's color-coded
 * urgency stack. Critical-tier questions must surface first so a doctor
 * doing a 5-second skim sees life-relevant items at the top of the list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlag;
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagDomain;
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagKind;
use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use PHPUnit\Framework\TestCase;

final class VerifiedBundleTest extends TestCase
{
    public function testQuestionsByTierSortsCriticalFirst(): void
    {
        // Flags are constructed in the *opposite* of the desired display order
        // so the test fails if the implementation returns insertion order.
        $bundle = $this->makeBundle([
            new ClaimFlag(
                kind: ClaimFlagKind::MissingTemporalData,
                domain: ClaimFlagDomain::Medication,
                recordId: 1,
                reason: 'Lisinopril has no dates',
                suggestedPatientQuestion: 'Are you currently taking Lisinopril?',
            ),
            new ClaimFlag(
                kind: ClaimFlagKind::PastDueReminder,
                domain: ClaimFlagDomain::Reminder,
                recordId: null,
                reason: 'Tobacco assessment past due',
                suggestedPatientQuestion: 'Do you currently smoke or use tobacco?',
            ),
            new ClaimFlag(
                kind: ClaimFlagKind::CriticalVitalSign,
                domain: ClaimFlagDomain::Vitals,
                recordId: null,
                reason: 'BP 142/117 in hypertensive urgency range',
                suggestedPatientQuestion: 'BP reading 142/117 is severely elevated.',
            ),
            new ClaimFlag(
                kind: ClaimFlagKind::MissingReactionDetail,
                domain: ClaimFlagDomain::Allergy,
                recordId: 2,
                reason: 'Penicillin no reaction',
                suggestedPatientQuestion: 'What happens when you are exposed to Penicillin?',
            ),
            new ClaimFlag(
                kind: ClaimFlagKind::StaleEvidence,
                domain: ClaimFlagDomain::Vitals,
                recordId: null,
                reason: 'Vitals 700 days old',
                suggestedPatientQuestion: 'Latest vitals are 700 days old; can we take a fresh set today?',
            ),
        ]);

        $byTier = $bundle->suggestedPatientQuestionsByTier();
        $tiers  = array_column($byTier, 'tier');

        // Critical must lead, urgent next, standard last — within each tier the
        // original flag order is preserved (urgent: PastDueReminder before
        // MissingReactionDetail; standard: MissingTemporalData before
        // StaleEvidence).
        self::assertSame(
            ['critical', 'urgent', 'urgent', 'standard', 'standard'],
            $tiers,
            'Tier ordering must descend from critical to standard before honoring insertion order',
        );

        self::assertSame(
            'BP reading 142/117 is severely elevated.',
            $byTier[0]['question'],
            'CriticalVitalSign question must appear first in a tier-sorted bundle',
        );

        // Within the urgent block, PastDueReminder was added before
        // MissingReactionDetail, so it stays first.
        self::assertSame(
            'Do you currently smoke or use tobacco?',
            $byTier[1]['question'],
        );
        self::assertSame(
            'What happens when you are exposed to Penicillin?',
            $byTier[2]['question'],
        );
    }

    public function testQuestionsByTierSkipsFlagsWithoutQuestion(): void
    {
        $bundle = $this->makeBundle([
            new ClaimFlag(
                kind: ClaimFlagKind::NoEncounterBaseline,
                domain: ClaimFlagDomain::Encounter,
                recordId: null,
                reason: 'No encounters',
                // suggestedPatientQuestion omitted on purpose
            ),
            new ClaimFlag(
                kind: ClaimFlagKind::CriticalVitalSign,
                domain: ClaimFlagDomain::Vitals,
                recordId: null,
                reason: 'BP 200/120',
                suggestedPatientQuestion: 'BP 200/120 — recheck immediately.',
            ),
        ]);

        $byTier = $bundle->suggestedPatientQuestionsByTier();

        self::assertCount(1, $byTier);
        self::assertSame('critical', $byTier[0]['tier']);
    }

    public function testQuestionsByTierEmptyBundle(): void
    {
        $bundle = $this->makeBundle([]);

        self::assertSame([], $bundle->suggestedPatientQuestionsByTier());
    }

    public function testClaimFlagKindTierMapping(): void
    {
        // Lock the spec: any future kind addition must explicitly land in one
        // of the three tiers, not silently default. PHPStan covers the match
        // exhaustiveness; this asserts the mapping itself is correct.
        self::assertSame('critical', ClaimFlagKind::CriticalVitalSign->tier());
        self::assertSame('critical', ClaimFlagKind::PatientContextLost->tier());

        self::assertSame('urgent', ClaimFlagKind::ElevatedVitalSign->tier());
        self::assertSame('urgent', ClaimFlagKind::PastDueReminder->tier());
        self::assertSame('urgent', ClaimFlagKind::MissingReactionDetail->tier());

        self::assertSame('standard', ClaimFlagKind::MissingTemporalData->tier());
        self::assertSame('standard', ClaimFlagKind::NoteSourcedClaim->tier());
        self::assertSame('standard', ClaimFlagKind::NoEncounterBaseline->tier());
        self::assertSame('standard', ClaimFlagKind::StaleEvidence->tier());
    }

    /**
     * @param list<ClaimFlag> $flags
     */
    private function makeBundle(array $flags): VerifiedBundle
    {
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
            assembledAt: new \DateTimeImmutable('2026-05-01T00:00:00Z'),
        );

        return new VerifiedBundle(
            evidence: $evidence,
            status: VerificationStatus::SupportedWithUncertainty,
            flags: $flags,
            promptVersion: '1.0.0',
        );
    }
}
