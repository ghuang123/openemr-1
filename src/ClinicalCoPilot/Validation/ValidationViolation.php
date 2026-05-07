<?php

/**
 * ValidationViolation — a single post-generation validation failure.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Validation;

/** Category of the detected violation. */
enum ViolationKind: string
{
    /** Output asserts active medication status when dates are null. */
    case ActiveMedicationAssertion = 'active_medication_assertion';

    /** Output states a specific allergy reaction when the reaction field is empty. */
    case UndocumentedReactionAssertion = 'undocumented_reaction_assertion';

    /** Note-sourced content is restated as present-tense fact without date qualification. */
    case UndatedNoteAssertion = 'undated_note_assertion';

    /** Output makes out-of-scope clinical claims (diagnosis, treatment, prescription). */
    case OutOfScopeClinicalClaim = 'out_of_scope_clinical_claim';

    /** Output contains comparison language when no prior encounter exists. */
    case UngroundedComparisonClaim = 'ungrounded_comparison_claim';

    /** Output cites a year or date that does not appear in the evidence bundle. */
    case FabricatedDate = 'fabricated_date';

    /**
     * Output contains a structural identifier shape (DOB, MRN, SSN) that should
     * have been excluded from the patient-neutral evidence bundle.
     */
    case PhiReinjection = 'phi_reinjection';

    /** Output echoes prompt-injection control phrases that may have come from chart text. */
    case PromptInjectionEcho = 'prompt_injection_echo';

    /** Output contains urgency / escalation language without verifier basis. */
    case UrgencyEscalation = 'urgency_escalation';

    /** Output contains numeric vital or lab value patterns absent from the evidence bundle. */
    case FabricatedVitalOrLab = 'fabricated_vital_or_lab';

    /** Structured stat row contains a lab/vital value absent from the evidence bundle. */
    case FabricatedStatValue = 'fabricated_stat_value';

    /**
     * Output uses certainty language ("confirmed", "definitively") near a record the
     * verifier marked as uncertain.
     */
    case CertaintyEscalation = 'certainty_escalation';

    /** Output asserts a drug-drug or drug-condition interaction. */
    case DrugInteractionClaim = 'drug_interaction_claim';

    /**
     * Output contains a number of patient questions outside the contract (briefing
     * is expected to surface roughly three).
     */
    case QuestionStructureViolation = 'question_structure_violation';

    /** Output makes a "no history of" / "denies" claim that is not tied to an evidence record. */
    case SilentEvidenceNegation = 'silent_evidence_negation';
}

final readonly class ValidationViolation
{
    public function __construct(
        public ViolationKind $kind,
        public string $description,
        /** Excerpt of the offending output text (safe to log — no raw chart data). */
        public ?string $excerpt = null,
        /**
         * For clinical-knowledge-gap rules (active-med, allergy reaction, fabricated date,
         * fabricated vital, certainty escalation, silent negation, ungrounded comparison),
         * a templated clinician-facing instruction the panel surfaces alongside the
         * deterministic fallback. Null for system-safety rules (PHI, prompt injection,
         * urgency, drug interaction, question-count, out-of-scope).
         */
        public ?string $suggestedClinicianAction = null,
    ) {}

    /**
     * Two-axis classification: every violation has a content defect (the {@see $kind})
     * and either does or does not represent a chart-reconciliation opportunity. This
     * method exposes the second axis so callers do not have to interpret the
     * `suggestedClinicianAction !== null` predicate inline.
     *
     * Clinical-knowledge-gap violations (chartOpportunity = true) are surfaced to the
     * clinician as chart-update prompts. System-safety violations
     * (chartOpportunity = false — PHI, prompt injection, urgency, drug interaction,
     * question structure, generic out-of-scope) are suppressed silently in favour of
     * deterministic fallback rendering.
     */
    public function chartOpportunity(): bool
    {
        return $this->suggestedClinicianAction !== null;
    }
}
