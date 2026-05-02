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
}
