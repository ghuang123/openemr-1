<?php

/**
 * VerificationLayerTest — covers deterministic verification rules from ARCHITECTURE.md.
 *
 * Cases covered:
 *   1. Medication records with null dates → MissingTemporalData flag, status Partial or SupportedWithUncertainty
 *   2. Allergies with missing reaction details → MissingReactionDetail flag
 *   3. Note-sourced claims require date qualification → NoteSourcedClaim flag
 *   4. No prior visible encounter → NoEncounterBaseline flag, comparison language blocked
 *   7. Metadata-only trace — verifier result is recorded; no PHI in flag reason for session domain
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
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagDomain;
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagKind;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class VerificationLayerTest extends TestCase
{
    private VerificationLayer $layer;

    protected function setUp(): void
    {
        $this->layer = new VerificationLayer(new NullLogger());
    }

    // -----------------------------------------------------------------
    // Case 1: Medication with null dates → MissingTemporalData flag
    // -----------------------------------------------------------------

    public function testMedicationWithNullDatesFlagsAsUnknown(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Lisinopril', begdate: null, enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $temporalFlags = $result->flagsOfKind(ClaimFlagKind::MissingTemporalData);
        $this->assertCount(1, $temporalFlags, 'Medication with null dates must produce MissingTemporalData flag');
        $this->assertSame(ClaimFlagDomain::Medication, $temporalFlags[0]->domain);
        $this->assertStringContainsString('Lisinopril', $temporalFlags[0]->reason);
        $this->assertNotNull($temporalFlags[0]->suggestedPatientQuestion);
        $this->assertStringContainsString('Lisinopril', $temporalFlags[0]->suggestedPatientQuestion ?? '');
    }

    public function testMedicationWithNullDatesProducesPartialOrUncertainStatus(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Metformin', begdate: null, enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertContains(
            $result->status,
            [VerificationStatus::SupportedWithUncertainty, VerificationStatus::Partial],
            'All-null-date medications must degrade status to at least SupportedWithUncertainty'
        );
    }

    public function testMedicationWithDatesProducesNoTemporalFlag(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Atorvastatin', begdate: '2023-01-01', enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::MissingTemporalData));
    }

    // -----------------------------------------------------------------
    // Case 2: Allergy with empty reaction → MissingReactionDetail flag
    // -----------------------------------------------------------------

    public function testAllergyWithEmptyReactionFlagsCorrectly(): void
    {
        $bundle = $this->makeBundle(
            allergies: [
                $this->allergy('Penicillin', reaction: null, reactionTitle: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $reactionFlags = $result->flagsOfKind(ClaimFlagKind::MissingReactionDetail);
        $this->assertCount(1, $reactionFlags, 'Allergy with no reaction must produce MissingReactionDetail flag');
        $this->assertSame(ClaimFlagDomain::Allergy, $reactionFlags[0]->domain);
        $this->assertStringContainsString('Penicillin', $reactionFlags[0]->reason);
        $this->assertNotNull($reactionFlags[0]->suggestedPatientQuestion);
    }

    public function testAllergyWithDocumentedReactionProducesNoReactionFlag(): void
    {
        $bundle = $this->makeBundle(
            allergies: [
                $this->allergy('Sulfa', reaction: 'hives', reactionTitle: 'Hives'),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::MissingReactionDetail));
    }

    // -----------------------------------------------------------------
    // Case 3: Note-sourced claims must be date-qualified
    // -----------------------------------------------------------------

    public function testNoteWithDateFlagsAsNoteSourcedClaim(): void
    {
        $bundle = $this->makeBundle(
            notes: [
                $this->note(id: 1, date: '2024-06-15', body: 'Patient reports feeling better.'),
            ],
        );

        $result = $this->layer->verify($bundle);

        $noteFlags = $result->flagsOfKind(ClaimFlagKind::NoteSourcedClaim);
        $this->assertCount(1, $noteFlags, 'Every note must be flagged for date qualification');
        $this->assertStringContainsString('2024-06-15', $noteFlags[0]->reason);
    }

    public function testNoteWithNullDateFlagsAsUndateable(): void
    {
        $bundle = $this->makeBundle(
            notes: [
                $this->note(id: 2, date: null, body: 'Some old note.'),
            ],
        );

        $result = $this->layer->verify($bundle);

        $noteFlags = $result->flagsOfKind(ClaimFlagKind::NoteSourcedClaim);
        $this->assertCount(1, $noteFlags);
        $this->assertStringContainsString('no date', $noteFlags[0]->reason);
    }

    // -----------------------------------------------------------------
    // Case 4: No prior encounter → NoEncounterBaseline flag
    // -----------------------------------------------------------------

    public function testNoEncounterProducesBaselineFlag(): void
    {
        $bundle = $this->makeBundle(encounters: []);

        $result = $this->layer->verify($bundle);

        $baselineFlags = $result->flagsOfKind(ClaimFlagKind::NoEncounterBaseline);
        $this->assertCount(1, $baselineFlags, 'No encounters must produce NoEncounterBaseline flag');
        $this->assertStringContainsString('comparison', strtolower($baselineFlags[0]->reason));
    }

    public function testHavingEncountersProducesNoBaselineFlag(): void
    {
        $bundle = $this->makeBundle(
            encounters: [
                ['id' => 1, 'date' => '2024-11-01', 'reason' => 'Follow-up', 'facility' => 'Clinic', 'provider_id' => 5],
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::NoEncounterBaseline));
    }

    // -----------------------------------------------------------------
    // Case 7: Metadata check — suggestedPatientQuestions are well-formed
    // -----------------------------------------------------------------

    public function testSuggestedPatientQuestionsAreCollectedAcrossDomains(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Metoprolol', begdate: null, enddate: null),
            ],
            allergies: [
                $this->allergy('Aspirin', reaction: null, reactionTitle: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $questions = $result->suggestedPatientQuestions();
        $this->assertCount(2, $questions, 'Each flagged gap should produce one suggested patient question');
        foreach ($questions as $q) {
            $this->assertNotEmpty($q);
        }
    }

    // -----------------------------------------------------------------
    // CannotAnswer status: no data at all
    // -----------------------------------------------------------------

    public function testEmptyBundleProducesCannotAnswerStatus(): void
    {
        $bundle = $this->makeBundle();

        $result = $this->layer->verify($bundle);

        $this->assertSame(VerificationStatus::CannotAnswer, $result->status);
    }

    // -----------------------------------------------------------------
    // Rule 6: Freshness — vitals older than 365 days produce StaleEvidence flag
    // -----------------------------------------------------------------

    public function testStaleVitalsFireFreshnessFlag(): void
    {
        $assembledAt = new \DateTimeImmutable('2026-04-30T00:00:00Z');
        $vitals = $this->vitals('2024-01-01', bps: 120, bpd: 80);
        $bundle = $this->makeBundle(vitals: $vitals, assembledAt: $assembledAt);

        $result = $this->layer->verify($bundle);

        $stale = $result->flagsOfKind(ClaimFlagKind::StaleEvidence);
        $this->assertCount(1, $stale, 'Vitals older than 365 days must produce StaleEvidence flag');
        $this->assertSame(ClaimFlagDomain::Vitals, $stale[0]->domain);
        $this->assertNotNull($stale[0]->suggestedPatientQuestion);
    }

    public function testFreshVitalsDoNotFireFreshnessFlag(): void
    {
        $assembledAt = new \DateTimeImmutable('2026-04-30T00:00:00Z');
        $vitals = $this->vitals('2026-02-14', bps: 120, bpd: 80);
        $bundle = $this->makeBundle(vitals: $vitals, assembledAt: $assembledAt);

        $result = $this->layer->verify($bundle);

        $stale = $result->flagsOfKind(ClaimFlagKind::StaleEvidence);
        $this->assertCount(0, $stale, 'Recent vitals must not produce StaleEvidence flag');
    }

    public function testNullVitalsDoNotFireFreshnessFlag(): void
    {
        $bundle = $this->makeBundle();

        $result = $this->layer->verify($bundle);

        $stale = $result->flagsOfKind(ClaimFlagKind::StaleEvidence);
        $this->assertCount(0, $stale, 'Null vitals must not produce StaleEvidence flag');
    }

    public function testUnparseableVitalsDateSkipsFreshnessRuleSilently(): void
    {
        $assembledAt = new \DateTimeImmutable('2026-04-30T00:00:00Z');
        $vitals = $this->vitals('not-a-date', bps: 120, bpd: 80);
        $bundle = $this->makeBundle(vitals: $vitals, assembledAt: $assembledAt);

        // Must not throw; freshness rule must skip silently.
        $result = $this->layer->verify($bundle);

        $stale = $result->flagsOfKind(ClaimFlagKind::StaleEvidence);
        $this->assertCount(0, $stale, 'Unparseable vitals date must not produce a freshness flag');
    }

    // -----------------------------------------------------------------
    // Rule 7: Critical BP — hypertensive urgency / stage 1-2 hypertension
    // -----------------------------------------------------------------

    public function testHypertensiveUrgencyDiastolicFiresCriticalFlag(): void
    {
        // Lekisha Bosco (2026-05-02): BP 142/117 — diastolic 117 ≥ 110 → urgency.
        $vitals = $this->vitals('2026-04-15', bps: 142, bpd: 117);
        $bundle = $this->makeBundle(vitals: $vitals);

        $result = $this->layer->verify($bundle);

        $critical = $result->flagsOfKind(ClaimFlagKind::CriticalVitalSign);
        $this->assertCount(1, $critical, 'Diastolic ≥ 110 must fire CriticalVitalSign');
        $this->assertSame(ClaimFlagDomain::Vitals, $critical[0]->domain);
        $this->assertNotNull($critical[0]->suggestedPatientQuestion);
        $this->assertStringContainsString('142/117', $critical[0]->suggestedPatientQuestion ?? '');

        // Critical fires; elevated does NOT additionally fire (mutually exclusive).
        $elevated = $result->flagsOfKind(ClaimFlagKind::ElevatedVitalSign);
        $this->assertCount(0, $elevated);
    }

    public function testHypertensiveUrgencySystolicFiresCriticalFlag(): void
    {
        $vitals = $this->vitals('2026-04-15', bps: 185, bpd: 100);
        $bundle = $this->makeBundle(vitals: $vitals);

        $result = $this->layer->verify($bundle);

        $critical = $result->flagsOfKind(ClaimFlagKind::CriticalVitalSign);
        $this->assertCount(1, $critical, 'Systolic ≥ 180 must fire CriticalVitalSign');
    }

    public function testStage12HypertensionFiresElevatedFlag(): void
    {
        $vitals = $this->vitals('2026-04-15', bps: 145, bpd: 95);
        $bundle = $this->makeBundle(vitals: $vitals);

        $result = $this->layer->verify($bundle);

        $elevated = $result->flagsOfKind(ClaimFlagKind::ElevatedVitalSign);
        $this->assertCount(1, $elevated, 'BP 145/95 must fire ElevatedVitalSign');
        $this->assertSame(ClaimFlagDomain::Vitals, $elevated[0]->domain);
        $this->assertNotNull($elevated[0]->suggestedPatientQuestion);

        // Elevated fires; critical does NOT (below urgency threshold).
        $critical = $result->flagsOfKind(ClaimFlagKind::CriticalVitalSign);
        $this->assertCount(0, $critical);
    }

    public function testNormalBpFiresNoSeverityFlag(): void
    {
        $vitals = $this->vitals('2026-04-15', bps: 120, bpd: 80);
        $bundle = $this->makeBundle(vitals: $vitals);

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalVitalSign));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::ElevatedVitalSign));
    }

    public function testNullBpFiresNoSeverityFlag(): void
    {
        $vitals = $this->vitals('2026-04-15', bps: null, bpd: null);
        $bundle = $this->makeBundle(vitals: $vitals);

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalVitalSign));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::ElevatedVitalSign));
    }

    // -----------------------------------------------------------------
    // Rule 8: Past-due reminders → patient questions (tobacco-only in v1)
    // -----------------------------------------------------------------

    public function testPastDueTobaccoReminderFiresSmokingQuestion(): void
    {
        // Lekisha Bosco (2026-05-02): "[PAST_DUE] Assessment: Tobacco" was in the
        // reminders block but no smoking question in the patient questions list.
        $bundle = $this->makeBundleWithReminders([
            ['category' => 'Assessment', 'item' => 'Tobacco', 'due_status' => 'past_due'],
        ]);

        $result = $this->layer->verify($bundle);

        $reminderFlags = $result->flagsOfKind(ClaimFlagKind::PastDueReminder);
        $this->assertCount(1, $reminderFlags, 'Past-due tobacco reminder must fire PastDueReminder flag');
        $this->assertSame(ClaimFlagDomain::Reminder, $reminderFlags[0]->domain);
        $this->assertNotNull($reminderFlags[0]->suggestedPatientQuestion);
        $this->assertStringContainsString('smoke', $reminderFlags[0]->suggestedPatientQuestion ?? '');
    }

    public function testPastDueTobaccoReminderHandlesBracketedDueStatus(): void
    {
        // The legacy reminders display formats due_status as "[PAST_DUE]" in some
        // call paths. Rule must accept both bare and bracketed forms.
        $bundle = $this->makeBundleWithReminders([
            ['category' => 'Assessment', 'item' => 'Tobacco', 'due_status' => '[past_due]'],
        ]);

        $result = $this->layer->verify($bundle);

        $reminderFlags = $result->flagsOfKind(ClaimFlagKind::PastDueReminder);
        $this->assertCount(1, $reminderFlags);
    }

    public function testNonTobaccoReminderDoesNotFireFlag(): void
    {
        // Pap smear is past-due but not currently mapped to a question template.
        $bundle = $this->makeBundleWithReminders([
            ['category' => 'Examination', 'item' => 'Pap Smear', 'due_status' => 'past_due'],
        ]);

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::PastDueReminder));
    }

    public function testFutureDueTobaccoReminderDoesNotFireFlag(): void
    {
        $bundle = $this->makeBundleWithReminders([
            ['category' => 'Assessment', 'item' => 'Tobacco', 'due_status' => 'due'],
        ]);

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::PastDueReminder));
    }

    // -----------------------------------------------------------------
    // Rule 9: High-risk medication → urgent flag
    // -----------------------------------------------------------------

    public function testHighRiskMedicationFiresUrgentFlag(): void
    {
        // Warfarin is the canonical R5 case. Active medication (no enddate)
        // with a recognised high-risk substring must surface an urgent flag.
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Warfarin 5 mg', begdate: '2025-01-01', enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $hr = $result->flagsOfKind(ClaimFlagKind::HighRiskMedication);
        $this->assertCount(1, $hr, 'Active warfarin must fire HighRiskMedication flag');
        $this->assertSame(ClaimFlagDomain::Medication, $hr[0]->domain);
        $this->assertSame('urgent', $hr[0]->kind->tier());
        $this->assertStringContainsString('anticoagulant', $hr[0]->reason);
        $this->assertNotNull($hr[0]->suggestedPatientQuestion);
        $this->assertStringContainsString('Warfarin', $hr[0]->suggestedPatientQuestion ?? '');
    }

    public function testInactiveHighRiskMedicationDoesNotFireFlag(): void
    {
        // Med with enddate set → inactive → no flag.
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Warfarin 5 mg', begdate: '2018-01-01', enddate: '2019-06-01'),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::HighRiskMedication));
    }

    public function testNonHighRiskMedicationDoesNotFireFlag(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Lisinopril 10 mg', begdate: '2023-01-01', enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::HighRiskMedication));
    }

    // -----------------------------------------------------------------
    // Rule 10: Drug-allergy conflict → critical flag
    // -----------------------------------------------------------------

    public function testDrugAllergyConflictFiresCriticalFlag(): void
    {
        // Documented allergy "Penicillin" + active prescription "Penicillin V".
        // Substring match in either direction should trigger a critical flag.
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Penicillin V 500mg', begdate: '2026-04-01', enddate: null, id: 10),
            ],
            allergies: [
                $this->allergy('Penicillin', reaction: 'hives', reactionTitle: 'Hives', id: 20),
            ],
        );

        $result = $this->layer->verify($bundle);

        $conflicts = $result->flagsOfKind(ClaimFlagKind::DrugAllergyConflict);
        $this->assertCount(1, $conflicts, 'Penicillin med + Penicillin allergy must fire DrugAllergyConflict');
        $this->assertSame('critical', $conflicts[0]->kind->tier());
        $this->assertSame(ClaimFlagDomain::Allergy, $conflicts[0]->domain);
        $this->assertStringContainsString('POTENTIAL CONFLICT', $conflicts[0]->reason);
        $this->assertStringContainsString('Penicillin V', $conflicts[0]->reason);
        $this->assertNotNull($conflicts[0]->suggestedPatientQuestion);
    }

    public function testDrugAllergyConflictNotTriggeredForUnrelatedNames(): void
    {
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Lisinopril 10 mg', begdate: '2023-01-01', enddate: null),
            ],
            allergies: [
                $this->allergy('Sulfa', reaction: 'rash', reactionTitle: 'Rash'),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::DrugAllergyConflict));
    }

    public function testDrugAllergyConflictSkipsInactiveMedication(): void
    {
        // Conflict only applies to ACTIVE meds; expired prescription must not
        // fire the flag (the patient is no longer exposed).
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Penicillin V 500mg', begdate: '2018-04-01', enddate: '2018-05-01'),
            ],
            allergies: [
                $this->allergy('Penicillin', reaction: null, reactionTitle: null),
            ],
        );

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::DrugAllergyConflict));
    }

    // -----------------------------------------------------------------
    // Rule 0: PatientContextLost — pid mismatch hardens to CannotAnswer
    // -----------------------------------------------------------------

    public function testPatientContextLostFiresWhenPidMismatch(): void
    {
        // Bundle assembled for pid=7 but caller expects pid=42.
        $bundle = $this->makeBundle();

        $result = $this->layer->verify($bundle, expectedPid: 42);

        $contextFlags = $result->flagsOfKind(ClaimFlagKind::PatientContextLost);
        $this->assertCount(1, $contextFlags, 'pid mismatch must fire PatientContextLost');
        $this->assertSame(ClaimFlagDomain::Session, $contextFlags[0]->domain);
        $this->assertSame('critical', $contextFlags[0]->kind->tier());
        $this->assertSame(VerificationStatus::CannotAnswer, $result->status,
            'PatientContextLost must harden status to CannotAnswer before any LLM sees the bundle');
        $this->assertStringContainsString('pid=1', $contextFlags[0]->reason);
        $this->assertStringContainsString('pid=42', $contextFlags[0]->reason);
    }

    public function testNoFlagWhenPidMatches(): void
    {
        // Bundle pid=1, expected pid=1 — no flag, status determined by other rules.
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Atorvastatin', begdate: '2024-01-01', enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle, expectedPid: 1);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::PatientContextLost));
        $this->assertNotSame(VerificationStatus::CannotAnswer, $result->status);
    }

    public function testNoFlagWhenExpectedPidNull(): void
    {
        // Default null expectedPid preserves backward compatibility — caller
        // that does not yet wire the pid must not see a PatientContextLost flag.
        $bundle = $this->makeBundle(
            medications: [
                $this->med('Atorvastatin', begdate: '2024-01-01', enddate: null),
            ],
        );

        $result = $this->layer->verify($bundle); // no expectedPid

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::PatientContextLost));
    }

    // -----------------------------------------------------------------
    // Rule 11: Lab criticality thresholds — emit critical flags
    // -----------------------------------------------------------------

    public function testCriticalHyperkalemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Potassium', '6.2', 'mmol/L', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHyperkalemia);
        $this->assertCount(1, $flags, 'K+ ≥ 6.0 must fire CriticalHyperkalemia');
        $this->assertSame(ClaimFlagDomain::Lab, $flags[0]->domain);
        $this->assertSame('critical', $flags[0]->kind->tier());
        $this->assertStringContainsString('Potassium', $flags[0]->reason);
        $this->assertStringContainsString('Same-day attention', $flags[0]->reason);
        $this->assertNotNull($flags[0]->suggestedPatientQuestion);
    }

    public function testCriticalHypokalemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Potassium', '2.8', 'mmol/L', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHypokalemia);
        $this->assertCount(1, $flags, 'K+ < 3.0 must fire CriticalHypokalemia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalHyperglycemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Glucose', '450', 'mg/dL', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHyperglycemia);
        $this->assertCount(1, $flags, 'Glucose > 400 must fire CriticalHyperglycemia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalHypoglycemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Glucose', '42', 'mg/dL', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHypoglycemia);
        $this->assertCount(1, $flags, 'Glucose < 50 must fire CriticalHypoglycemia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalINRFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('INR', '6.1', '', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalINR);
        $this->assertCount(1, $flags, 'INR > 5.0 must fire CriticalINR');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalHyponatremiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Sodium', '128', 'mEq/L', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHyponatremia);
        $this->assertCount(1, $flags, 'Na < 130 must fire CriticalHyponatremia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalHypernatremiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Sodium', '152', 'mEq/L', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalHypernatremia);
        $this->assertCount(1, $flags, 'Na > 150 must fire CriticalHypernatremia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalAnemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Hemoglobin', '7.2', 'g/dL', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalAnemia);
        $this->assertCount(1, $flags, 'Hgb < 8 must fire CriticalAnemia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testCriticalPolycythemiaFires(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Hemoglobin', '21.5', 'g/dL', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $flags = $result->flagsOfKind(ClaimFlagKind::CriticalPolycythemia);
        $this->assertCount(1, $flags, 'Hgb > 20 must fire CriticalPolycythemia');
        $this->assertSame('critical', $flags[0]->kind->tier());
    }

    public function testNormalLabsFireNoCriticalityFlags(): void
    {
        $bundle = $this->makeBundleWithLabs([
            $this->lab('Potassium', '4.1', 'mmol/L', '2026-04-15'),
            $this->lab('Glucose', '110', 'mg/dL', '2026-04-15'),
            $this->lab('INR', '1.1', '', '2026-04-15'),
            $this->lab('Sodium', '140', 'mEq/L', '2026-04-15'),
            $this->lab('Hemoglobin', '14.0', 'g/dL', '2026-04-15'),
        ]);

        $result = $this->layer->verify($bundle);

        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHyperkalemia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHypokalemia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHyperglycemia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHypoglycemia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalINR));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHyponatremia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalHypernatremia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalAnemia));
        $this->assertCount(0, $result->flagsOfKind(ClaimFlagKind::CriticalPolycythemia));
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @param list<array<string, mixed>>  $medications
     * @param list<array<string, mixed>>  $allergies
     * @param list<array<string, mixed>>  $encounters
     * @param list<array<string, mixed>>  $notes
     * @param array<string, mixed>|null   $vitals
     */
    private function makeBundle(
        array $medications = [],
        array $allergies   = [],
        array $encounters  = [],
        array $notes       = [],
        ?array $vitals     = null,
        ?\DateTimeImmutable $assembledAt = null,
    ): EvidenceBundle {
        return new EvidenceBundle(
            pid: 1,
            medications: $medications,
            allergies: $allergies,
            encounters: $encounters,
            notes: $notes,
            problems: [],
            vitals: $vitals,
            reminders: [],
            labs: [],
            assembledAt: $assembledAt ?? new \DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
    }

    /**
     * @param list<array{name: string, value: string, units: string, range: string|null, abnormal: string|null, date: string|null}> $labs
     */
    private function makeBundleWithLabs(array $labs): EvidenceBundle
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
            labs: $labs,
            assembledAt: new \DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
    }

    /**
     * @return array{name: string, value: string, units: string, range: string|null, abnormal: string|null, date: string|null}
     */
    private function lab(string $name, string $value, string $units, ?string $date): array
    {
        return [
            'name'     => $name,
            'value'    => $value,
            'units'    => $units,
            'range'    => null,
            'abnormal' => null,
            'date'     => $date,
        ];
    }

    /**
     * @param list<array{category: string, item: string, due_status: string}> $reminders
     */
    private function makeBundleWithReminders(array $reminders): EvidenceBundle
    {
        return new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: $reminders,
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
    }

    /** @return array<string, mixed> */
    private function vitals(
        ?string $date,
        ?int $bps = null,
        ?int $bpd = null,
        ?int $pulse = null,
        ?float $temperature = null,
    ): array {
        return [
            'date'        => $date,
            'bps'         => $bps,
            'bpd'         => $bpd,
            'weight'      => null,
            'BMI'         => null,
            'pulse'       => $pulse,
            'temperature' => $temperature,
        ];
    }

    /** @return array<string, mixed> */
    private function med(
        string $title,
        ?string $begdate,
        ?string $enddate,
        int $id = 1,
    ): array {
        return [
            'id'       => $id,
            'title'    => $title,
            'begdate'  => $begdate,
            'enddate'  => $enddate,
            'dosage'   => null,
            'route'    => null,
            'size'     => null,
            'interval' => null,
            'drug_id'  => null,
            'active'   => null,
        ];
    }

    /** @return array<string, mixed> */
    private function allergy(
        string $title,
        ?string $reaction,
        ?string $reactionTitle,
        int $id = 1,
    ): array {
        return [
            'id'                  => $id,
            'title'               => $title,
            'begdate'             => null,
            'enddate'             => null,
            'reaction'            => $reaction,
            'reaction_title'      => $reactionTitle,
            'severity'            => null,
            'verification_status' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function note(int $id, ?string $date, string $body): array
    {
        return [
            'id'           => $id,
            'date'         => $date,
            'body'         => $body,
            'encounter_id' => null,
        ];
    }
}
