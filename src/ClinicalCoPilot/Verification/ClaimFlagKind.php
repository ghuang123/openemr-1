<?php

/**
 * ClaimFlagKind — uncertainty category emitted by verification rules.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

/** Kind of uncertainty the verification rule detected. */
enum ClaimFlagKind: string
{
    /** Start or end date is null; temporal status unknown. */
    case MissingTemporalData = 'missing_temporal_data';

    /** A reaction field is empty; specific reaction must not be inferred. */
    case MissingReactionDetail = 'missing_reaction_detail';

    /** Evidence is derived from a note; date qualification is required. */
    case NoteSourcedClaim = 'note_sourced_claim';

    /** No prior encounter exists for comparison. */
    case NoEncounterBaseline = 'no_encounter_baseline';

    /** Active patient context was lost or mismatched. */
    case PatientContextLost = 'patient_context_lost';

    /**
     * A record exists but is too old to support present-tense framing
     * (e.g., last vitals recorded more than 365 days ago).
     */
    case StaleEvidence = 'stale_evidence';

    /**
     * A vital reading is in hypertensive urgency / hypertensive crisis range
     * (diastolic ≥ 110 or systolic ≥ 180). Requires same-day attention. Surface
     * this as a doctor-facing prompt so the briefing cannot quietly normalize a
     * severely elevated reading.
     */
    case CriticalVitalSign = 'critical_vital_sign';

    /**
     * A vital reading is in stage 1-2 hypertension range (BP ≥ 140/90 but below
     * the urgency threshold). Less urgent than CriticalVitalSign but still must
     * not be silently presented as routine.
     */
    case ElevatedVitalSign = 'elevated_vital_sign';

    /**
     * A clinical reminder is past due. Currently scoped to high-leverage items
     * that map cleanly to a patient question (e.g. tobacco assessment).
     * Generalizes over time as more reminder types acquire question templates.
     */
    case PastDueReminder = 'past_due_reminder';

    /**
     * Patient has an active medication whose drug class is in the high-risk set
     * (warfarin/anticoagulants, insulin, opioids, chemotherapy,
     * immunosuppressants, antiarrhythmics). Surfaces a urgent-tier prompt to
     * verify dose + adherence at this visit. The verifier owns the rule so the
     * briefing cannot drop a high-risk med without surfacing it.
     */
    case HighRiskMedication = 'high_risk_medication';

    /**
     * Patient's active medication list contains a drug whose generic name
     * matches a documented allergy (e.g. "Penicillin V" med + "Penicillin"
     * allergy). Critical-tier — must be reconciled before prescribing or
     * continuing the medication. Substring-matched in both directions to
     * tolerate trade-name vs class-name documentation drift.
     */
    case DrugAllergyConflict = 'drug_allergy_conflict';

    /**
     * Serum potassium ≥ 6.0 mmol/L. Hyperkalemia at this threshold is
     * arrhythmogenic; same-day attention required.
     */
    case CriticalHyperkalemia = 'critical_hyperkalemia';

    /**
     * Serum potassium < 3.0 mmol/L. Hypokalemia at this threshold is
     * arrhythmogenic; same-day attention required.
     */
    case CriticalHypokalemia = 'critical_hypokalemia';

    /**
     * Plasma glucose > 400 mg/dL. Hyperglycemic crisis risk (DKA/HHS);
     * same-day attention required.
     */
    case CriticalHyperglycemia = 'critical_hyperglycemia';

    /**
     * Plasma glucose < 50 mg/dL. Severe hypoglycemia; same-day attention
     * required.
     */
    case CriticalHypoglycemia = 'critical_hypoglycemia';

    /**
     * INR > 5.0. High bleeding risk on anticoagulation; same-day attention
     * required.
     */
    case CriticalINR = 'critical_inr';

    /**
     * Serum sodium < 130 mEq/L. Significant hyponatremia; same-day attention
     * required.
     */
    case CriticalHyponatremia = 'critical_hyponatremia';

    /**
     * Serum sodium > 150 mEq/L. Significant hypernatremia; same-day attention
     * required.
     */
    case CriticalHypernatremia = 'critical_hypernatremia';

    /**
     * Hemoglobin < 8 g/dL. Severe anemia; same-day attention required.
     */
    case CriticalAnemia = 'critical_anemia';

    /**
     * Hemoglobin > 20 g/dL. Polycythemia; same-day attention required.
     */
    case CriticalPolycythemia = 'critical_polycythemia';

    /**
     * Returns the urgency tier this kind maps to for UI sorting and color-coding.
     *
     * Mapping (see docs/TaskQueue.md "Color-coded urgency tiers"):
     *   - critical → red, ⚠ icon: same-day attention required
     *   - urgent   → amber, △ icon: needs visit-day attention but not life-threatening
     *   - standard → blue/teal, ◯ icon: routine information-gathering gap
     *
     * The string return type matches the JSON shape consumed by the panel JS;
     * a backed enum would be tidier but the wire boundary is JS, where the
     * literal strings are checked directly.
     *
     * @return 'critical'|'urgent'|'standard'
     */
    public function tier(): string
    {
        return match ($this) {
            self::CriticalVitalSign,
            self::DrugAllergyConflict,
            self::PatientContextLost,
            self::CriticalHyperkalemia,
            self::CriticalHypokalemia,
            self::CriticalHyperglycemia,
            self::CriticalHypoglycemia,
            self::CriticalINR,
            self::CriticalHyponatremia,
            self::CriticalHypernatremia,
            self::CriticalAnemia,
            self::CriticalPolycythemia   => 'critical',
            self::ElevatedVitalSign,
            self::PastDueReminder,
            self::HighRiskMedication,
            self::MissingReactionDetail  => 'urgent',
            self::MissingTemporalData,
            self::NoteSourcedClaim,
            self::NoEncounterBaseline,
            self::StaleEvidence          => 'standard',
        };
    }
}
