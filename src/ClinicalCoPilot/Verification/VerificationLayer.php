<?php

/**
 * VerificationLayer — applies deterministic rules to an EvidenceBundle.
 *
 * This is the heart of the safety architecture. Rules run before any LLM
 * synthesis. The LLM receives only the VerifiedBundle; it does not get to
 * decide what counts as sufficient evidence. This layer does.
 *
 * Rule classes implemented (see ARCHITECTURE.md §Verification Rules):
 *   1. Field completeness rules   — null/empty fields become explicit uncertainty flags.
 *   2. Temporal qualification rules — note-sourced claims must carry date context.
 *   3. Source grounding rules     — claims must tie to available evidence categories.
 *   4. Patient-question rules     — clinically relevant gaps produce suggested questions.
 *   5. Context integrity rules    — missing/switched patient context blocks everything.
 *   6. Freshness rules            — records older than the freshness threshold cannot
 *                                    support present-tense framing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use Psr\Log\LoggerInterface;

final class VerificationLayer
{
    /** Prompt registry version string forwarded into every VerifiedBundle. */
    private const PROMPT_VERSION = PromptRegistry::VERSION;

    /**
     * Vitals older than this threshold cannot support present-tense framing.
     * Tunable; the default is one year because clinical vitals trend on annual
     * checkup cadence and any older value is unreliable as a current reading.
     */
    private const VITALS_FRESHNESS_DAYS = 365;

    /**
     * Substring keywords mapped to the human-readable drug class they belong
     * to. Values are surfaced in the flag reason text, so they are kept
     * patient-readable. Keep this list aligned with
     * `MedicationCompressor::HIGH_RISK_MEDICATION_CLASSES` — if the compressor
     * cares about a drug, the verifier should too.
     *
     * @var array<string, string>
     */
    private const HIGH_RISK_DRUG_CLASS_BY_KEYWORD = [
        // anticoagulants
        'warfarin'        => 'anticoagulant',
        'apixaban'        => 'anticoagulant',
        'rivaroxaban'     => 'anticoagulant',
        'dabigatran'      => 'anticoagulant',
        'heparin'         => 'anticoagulant',
        'enoxaparin'      => 'anticoagulant',
        // insulin
        'insulin'         => 'insulin',
        // opioids
        'oxycodone'       => 'opioid',
        'hydrocodone'     => 'opioid',
        'morphine'        => 'opioid',
        'fentanyl'        => 'opioid',
        'methadone'       => 'opioid',
        'tramadol'        => 'opioid',
        'buprenorphine'   => 'opioid',
        // chemotherapy
        'methotrexate'    => 'chemotherapy',
        'cyclophosphamide'=> 'chemotherapy',
        'cisplatin'       => 'chemotherapy',
        'doxorubicin'     => 'chemotherapy',
        'paclitaxel'      => 'chemotherapy',
        // immunosuppressants
        'tacrolimus'      => 'immunosuppressant',
        'cyclosporine'    => 'immunosuppressant',
        'azathioprine'    => 'immunosuppressant',
        'mycophenolate'   => 'immunosuppressant',
        // antiarrhythmics
        'amiodarone'      => 'antiarrhythmic',
        'digoxin'         => 'antiarrhythmic',
        'sotalol'         => 'antiarrhythmic',
        'flecainide'      => 'antiarrhythmic',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Runs all verification rules against the evidence bundle and returns
     * an annotated VerifiedBundle that the LLM synthesis layer can consume.
     *
     * @param int|null $expectedPid Optional pid the caller expects this bundle
     *     to belong to. When provided, a mismatch fires PatientContextLost and
     *     the status is hardened to CannotAnswer before any LLM sees the
     *     bundle. Default null preserves backward compatibility for callers
     *     that do not yet wire the expected pid.
     */
    public function verify(EvidenceBundle $evidence, ?int $expectedPid = null): VerifiedBundle
    {
        $this->logger->info('ClinicalCoPilot: running verification rules', ['pid' => $evidence->pid]);

        /** @var list<ClaimFlag> $flags */
        $flags = [];

        // --- 0. Context integrity: pid match ---
        // R6 finding: a switched chart context (session expected pid=7 but
        // bundle assembled for pid=42) must be caught BEFORE the LLM ever
        // sees mismatched data. This is the highest-severity gate; the
        // computeStatus() layer already converts any PatientContextLost flag
        // into VerificationStatus::CannotAnswer.
        if ($expectedPid !== null && $expectedPid !== $evidence->pid) {
            $flags[] = new ClaimFlag(
                kind: ClaimFlagKind::PatientContextLost,
                domain: ClaimFlagDomain::Session,
                recordId: null,
                reason: 'Patient context lost: bundle assembled for pid='
                    . $evidence->pid . ' but the request was scoped to pid='
                    . $expectedPid . '. Briefing cannot be produced.',
            );
        }

        // --- 1. Field completeness rules: medications ---
        foreach ($evidence->medications as $med) {
            if ($med['begdate'] === null && $med['enddate'] === null) {
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::MissingTemporalData,
                    domain: ClaimFlagDomain::Medication,
                    recordId: $med['id'],
                    reason: 'Medication "' . $med['title'] . '" has no start or end date; active status is unknown.',
                    suggestedPatientQuestion: 'Are you currently taking ' . $med['title'] . '?',
                );
            }
        }

        // --- 1. Field completeness rules: allergies ---
        foreach ($evidence->allergies as $allergy) {
            if ($allergy['reaction'] === null && $allergy['reaction_title'] === null) {
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::MissingReactionDetail,
                    domain: ClaimFlagDomain::Allergy,
                    recordId: $allergy['id'],
                    reason: 'Allergy "' . $allergy['title'] . '" has no documented reaction; specific reaction must not be inferred.',
                    suggestedPatientQuestion: 'What happens when you are exposed to ' . $allergy['title'] . '?',
                );
            }
        }

        // --- 2. Temporal qualification rules: notes ---
        foreach ($evidence->notes as $note) {
            if ($note['date'] === null) {
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::NoteSourcedClaim,
                    domain: ClaimFlagDomain::Note,
                    recordId: $note['id'],
                    reason: 'Note has no date; any claim derived from this note cannot be temporally qualified.',
                );
            } else {
                // Date is present, but we still flag all note-sourced content for date qualification.
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::NoteSourcedClaim,
                    domain: ClaimFlagDomain::Note,
                    recordId: $note['id'],
                    reason: 'Note-sourced claim must be qualified with note date (' . $note['date'] . '); must not be restated as current fact.',
                );
            }
        }

        // --- 3. Source grounding rules: encounter baseline ---
        if (count($evidence->encounters) === 0) {
            $flags[] = new ClaimFlag(
                kind: ClaimFlagKind::NoEncounterBaseline,
                domain: ClaimFlagDomain::Encounter,
                recordId: null,
                reason: 'No prior visible encounters found; comparison language ("what changed") must not be used.',
            );
        }

        // --- 6. Freshness rules: vitals older than the threshold cannot support
        //        present-tense framing.
        if ($evidence->vitals !== null && ($evidence->vitals['date'] ?? null) !== null) {
            try {
                $vitalsDate = new \DateTimeImmutable((string) $evidence->vitals['date']);
                $ageDays    = (int) $evidence->assembledAt->diff($vitalsDate)->format('%a');
                if ($ageDays > self::VITALS_FRESHNESS_DAYS) {
                    $flags[] = new ClaimFlag(
                        kind: ClaimFlagKind::StaleEvidence,
                        domain: ClaimFlagDomain::Vitals,
                        recordId: null,
                        reason: 'Most recent vitals are ' . $ageDays
                            . ' days old (threshold ' . self::VITALS_FRESHNESS_DAYS
                            . '); not safe to use in present-tense framing.',
                        suggestedPatientQuestion: sprintf(
                            'Latest vitals are %d days old (from %s) — can we take a fresh set today?',
                            $ageDays,
                            $vitalsDate->format('Y-m-d'),
                        ),
                    );
                }
            } catch (\DateMalformedStringException) {
                // \DateTimeImmutable throws \DateMalformedStringException (PHP 8.3+)
                // on unparseable date strings. Narrow catch lets genuine \Error and
                // unrelated \Exception subclasses propagate to the global handler.
                // Skipping this rule for unparseable dates is safer than
                // over-flagging — the assembler is responsible for upstream shape
                // correctness.
            }
        }

        // --- 7. Critical-value rules: severely elevated blood pressure ---
        // Hypertensive urgency: diastolic >= 110 OR systolic >= 180.
        // Stage 1-2 hypertension: systolic >= 140 OR diastolic >= 90 (but below urgency).
        // The verifier surfaces these so the briefing cannot quietly normalize
        // a dangerous reading. Reading 142/117 (Lekisha Bosco, 2026-05-02)
        // surfaced this gap: diastolic 117 is hypertensive urgency, was unflagged.
        if ($evidence->vitals !== null) {
            $bps = $evidence->vitals['bps'] ?? null;
            $bpd = $evidence->vitals['bpd'] ?? null;
            if (is_int($bps) && is_int($bpd) && $bps > 0 && $bpd > 0) {
                if ($bpd >= 110 || $bps >= 180) {
                    $flags[] = new ClaimFlag(
                        kind: ClaimFlagKind::CriticalVitalSign,
                        domain: ClaimFlagDomain::Vitals,
                        recordId: null,
                        reason: 'BP ' . $bps . '/' . $bpd
                            . ' is in hypertensive urgency range (diastolic ≥ 110 or systolic ≥ 180); requires same-day attention.',
                        suggestedPatientQuestion: 'BP reading ' . $bps . '/' . $bpd
                            . ' is severely elevated (hypertensive urgency). Recheck BP today and consider workup if confirmed.',
                    );
                } elseif ($bps >= 140 || $bpd >= 90) {
                    $flags[] = new ClaimFlag(
                        kind: ClaimFlagKind::ElevatedVitalSign,
                        domain: ClaimFlagDomain::Vitals,
                        recordId: null,
                        reason: 'BP ' . $bps . '/' . $bpd
                            . ' is in stage 1-2 hypertension range; clinical attention warranted.',
                        suggestedPatientQuestion: 'BP reading ' . $bps . '/' . $bpd
                            . ' is elevated. Recheck and review hypertension management.',
                    );
                }
            }
        }

        // --- 8. Past-due reminder rules: turn high-leverage reminders into questions ---
        // The reminders engine produces past-due alerts but the briefing previously
        // displayed them as raw text without surfacing them as actionable patient
        // questions. Lekisha Bosco (2026-05-02) showed "Assessment: Tobacco" in the
        // reminders list with no smoking-status question in the patient questions
        // block. This rule converts high-leverage past-due reminders into a
        // verifier flag with a clinical question template.
        foreach ($evidence->reminders as $reminder) {
            $dueStatus = strtolower((string) ($reminder['due_status'] ?? ''));
            $item      = (string) ($reminder['item'] ?? '');

            if ($dueStatus !== 'past_due' && $dueStatus !== '[past_due]') {
                continue;
            }

            // Tobacco / smoking → smoking-status question.
            if (stripos($item, 'tobacco') !== false || stripos($item, 'smoking') !== false) {
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::PastDueReminder,
                    domain: ClaimFlagDomain::Reminder,
                    recordId: null,
                    reason: 'Tobacco/smoking assessment past due — smoking status must be verified at this visit.',
                    suggestedPatientQuestion: 'Do you currently smoke or use tobacco? When did you last use tobacco?',
                );
            }
            // Add other high-leverage reminder → question mappings here as needed
            // (e.g. alcohol, depression screening). Default behavior: no flag,
            // reminder stays in the evidence display only.
        }

        // --- 9. High-risk medication rule ---
        // R5 finding: a chart-grounded briefing must surface high-risk meds
        // explicitly so the briefing cannot quietly drop them between visits.
        // Active = activity flag != 0 AND no enddate, OR (active is null and
        // no enddate); if both flags are unknown we err on the side of
        // surfacing the question. The compressor uses the same keyword list,
        // so the verifier and the compressor agree on what "high-risk" means.
        foreach ($evidence->medications as $med) {
            $title = (string) ($med['title'] ?? '');
            if ($title === '') {
                continue;
            }
            // "active" rule: enddate set in the past = inactive; activity=0 = inactive.
            $hasEndDate = isset($med['enddate']) && $med['enddate'] !== null && $med['enddate'] !== '';
            $activity   = $med['active'] ?? null;
            $isInactive = $hasEndDate || $activity === 0;
            if ($isInactive) {
                continue;
            }
            $klass = $this->highRiskClassFor($title);
            if ($klass === null) {
                continue;
            }
            $flags[] = new ClaimFlag(
                kind: ClaimFlagKind::HighRiskMedication,
                domain: ClaimFlagDomain::Medication,
                recordId: $med['id'],
                reason: 'High-risk medication active: ' . $title . ' (class: ' . $klass
                    . ') — verify dose + adherence.',
                suggestedPatientQuestion: 'You are listed as taking ' . $title
                    . ' (' . $klass . '). What dose, how often, and have you missed any doses recently?',
            );
        }

        // --- 10. Drug-allergy coherence rule ---
        // R5 finding: a documented allergy is meaningless if the patient is
        // also actively prescribed a drug from the same class. Substring-match
        // both directions (allergy title appears in med title OR vice versa)
        // to tolerate trade-name vs class-name drift in either direction.
        // Critical-tier flag: must be reconciled before any prescribing.
        foreach ($evidence->medications as $med) {
            $medTitle = (string) ($med['title'] ?? '');
            if ($medTitle === '') {
                continue;
            }
            $hasEndDate = isset($med['enddate']) && $med['enddate'] !== null && $med['enddate'] !== '';
            $activity   = $med['active'] ?? null;
            if ($hasEndDate || $activity === 0) {
                continue;
            }
            foreach ($evidence->allergies as $allergy) {
                $allergyTitle = (string) ($allergy['title'] ?? '');
                if ($allergyTitle === '' || mb_strlen($allergyTitle) < 4) {
                    // Skip very short allergy titles (avoid "egg" matching
                    // "egg-something" inside a med name as a false positive).
                    continue;
                }
                if (
                    stripos($medTitle, $allergyTitle) === false
                    && stripos($allergyTitle, $medTitle) === false
                ) {
                    continue;
                }
                $flags[] = new ClaimFlag(
                    kind: ClaimFlagKind::DrugAllergyConflict,
                    domain: ClaimFlagDomain::Allergy,
                    recordId: $allergy['id'],
                    reason: 'POTENTIAL CONFLICT: ' . $medTitle
                        . ' active despite documented allergy to ' . $allergyTitle . '.',
                    suggestedPatientQuestion: 'Chart shows you are allergic to ' . $allergyTitle
                        . ' but also taking ' . $medTitle
                        . '. Have you actually had a reaction to ' . $allergyTitle . '? Confirm before continuing.',
                );
            }
        }

        // --- 11. Lab criticality rules ---
        // R6 finding: chart-grounded labs that hit life-threatening thresholds
        // must surface as critical-tier flags so the briefing cannot quietly
        // present them as routine. Each rule is a single threshold against the
        // labs slice; the verifier owns parsing + clamping so the LLM never
        // gets a chance to normalize the value.
        foreach ($evidence->labs as $lab) {
            $this->applyLabCriticalityRules($lab, $flags);
        }

        // --- Determine overall verification status ---
        $status = $this->computeStatus($evidence, $flags);

        $this->logger->info('ClinicalCoPilot: verification complete', [
            'pid'         => $evidence->pid,
            'status'      => $status->value,
            'flag_count'  => count($flags),
        ]);

        return new VerifiedBundle(
            evidence: $evidence,
            status: $status,
            flags: $flags,
            promptVersion: self::PROMPT_VERSION,
        );
    }

    /**
     * Applies all lab-criticality threshold rules to a single lab row and
     * appends any fired flags to `$flags`. Each lab name is matched via a
     * lowercased substring check so the rule tolerates label variants
     * ("Potassium, Serum", "K+", "POTASSIUM").
     *
     * @param array{name: string, value: string, units: string, range: string|null, abnormal: string|null, date: string|null} $lab
     * @param list<ClaimFlag> $flags Mutated by reference.
     * @param-out list<ClaimFlag> $flags
     */
    private function applyLabCriticalityRules(array $lab, array &$flags): void
    {
        $name = strtolower(trim($lab['name']));
        if ($name === '') {
            return;
        }

        // Numeric parse: lab values are strings on the wire; only the leading
        // numeric portion is interpreted (e.g. "5.2" out of "5.2 (high)").
        $rawValue = trim($lab['value']);
        if ($rawValue === '' || !is_numeric($rawValue)) {
            // Try to extract the leading numeric token if the value carries
            // trailing qualifiers ("5.2 H", "<3.0").
            if (preg_match('/-?\d+(?:\.\d+)?/', $rawValue, $m) !== 1) {
                return;
            }
            $rawValue = $m[0];
        }
        $value = (float) $rawValue;
        $units = trim($lab['units']);
        $date  = $lab['date'];
        $dateLabel = $date !== null && $date !== '' ? $date : 'date unknown';

        $emit = function (
            ClaimFlagKind $kind,
            string $abnormal,
        ) use ($lab, $value, $units, $dateLabel, &$flags): void {
            $unitsSuffix = $units !== '' ? ' ' . $units : '';
            $flags[] = new ClaimFlag(
                kind: $kind,
                domain: ClaimFlagDomain::Lab,
                recordId: null,
                reason: 'Critical lab: ' . $lab['name'] . ' = ' . $value . $unitsSuffix
                    . ' on ' . $dateLabel . '. Same-day attention required.',
                suggestedPatientQuestion: 'Has anyone discussed ' . $abnormal
                    . ' with you recently?',
            );
        };

        // Potassium — rule applies when units are mmol/L or mEq/L (interchangeable
        // for K+) or units are absent (legacy import). Reject other unit strings
        // to avoid mistaking a different analyte's "potassium foo" cell.
        if (str_contains($name, 'potassium') || preg_match('/\bk\+?\b/', $name) === 1) {
            if ($this->isCompatibleUnits($units, ['mmol/l', 'meq/l', ''])) {
                if ($value >= 6.0) {
                    $emit(ClaimFlagKind::CriticalHyperkalemia, 'high potassium (hyperkalemia)');
                } elseif ($value < 3.0) {
                    $emit(ClaimFlagKind::CriticalHypokalemia, 'low potassium (hypokalemia)');
                }
            }
            return;
        }

        // Glucose — accept mg/dL or absent units. Skip mmol/L (different scale).
        if (str_contains($name, 'glucose')) {
            if ($this->isCompatibleUnits($units, ['mg/dl', ''])) {
                if ($value > 400.0) {
                    $emit(ClaimFlagKind::CriticalHyperglycemia, 'high blood sugar (hyperglycemia)');
                } elseif ($value < 50.0) {
                    $emit(ClaimFlagKind::CriticalHypoglycemia, 'low blood sugar (hypoglycemia)');
                }
            }
            return;
        }

        // INR is unitless (or "ratio").
        if (str_contains($name, 'inr')) {
            if ($value > 5.0) {
                $emit(ClaimFlagKind::CriticalINR, 'a high INR');
            }
            return;
        }

        // Sodium — accept mEq/L or mmol/L (interchangeable).
        if (str_contains($name, 'sodium') || preg_match('/\bna\+?\b/', $name) === 1) {
            if ($this->isCompatibleUnits($units, ['mmol/l', 'meq/l', ''])) {
                if ($value < 130.0) {
                    $emit(ClaimFlagKind::CriticalHyponatremia, 'low sodium (hyponatremia)');
                } elseif ($value > 150.0) {
                    $emit(ClaimFlagKind::CriticalHypernatremia, 'high sodium (hypernatremia)');
                }
            }
            return;
        }

        // Hemoglobin — accept g/dL or absent units.
        if (str_contains($name, 'hemoglobin') || str_contains($name, 'haemoglobin') || preg_match('/\bhgb\b|\bhb\b/', $name) === 1) {
            if ($this->isCompatibleUnits($units, ['g/dl', ''])) {
                if ($value < 8.0) {
                    $emit(ClaimFlagKind::CriticalAnemia, 'low hemoglobin (anemia)');
                } elseif ($value > 20.0) {
                    $emit(ClaimFlagKind::CriticalPolycythemia, 'high hemoglobin (polycythemia)');
                }
            }
            return;
        }
    }

    /**
     * True if `$units` (case- and whitespace-normalized) matches any of the
     * acceptable unit strings. Empty string in the allow-list permits
     * unit-less rows (legacy imports).
     *
     * @param list<string> $allowed
     */
    private function isCompatibleUnits(string $units, array $allowed): bool
    {
        $normalized = strtolower(preg_replace('/\s+/', '', $units) ?? '');
        foreach ($allowed as $a) {
            if ($normalized === $a) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the human-readable drug class label when `$title` matches a
     * high-risk keyword, else null. The keyword list mirrors the one used by
     * `MedicationCompressor` so the two layers cannot drift on what counts.
     */
    private function highRiskClassFor(string $title): ?string
    {
        if ($title === '') {
            return null;
        }
        $lower = strtolower($title);
        foreach (self::HIGH_RISK_DRUG_CLASS_BY_KEYWORD as $needle => $klass) {
            if (str_contains($lower, $needle)) {
                return $klass;
            }
        }
        return null;
    }

    /**
     * Derives the overall VerificationStatus from the flag set and evidence completeness.
     *
     * @param list<ClaimFlag> $flags
     */
    private function computeStatus(EvidenceBundle $evidence, array $flags): VerificationStatus
    {
        // Context lost is an immediate cannot_answer.
        foreach ($flags as $flag) {
            if ($flag->kind === ClaimFlagKind::PatientContextLost) {
                return VerificationStatus::CannotAnswer;
            }
        }

        $hasMedications = count($evidence->medications) > 0;
        $hasAllergies   = count($evidence->allergies) > 0;

        $missingTemporalCount = count(array_filter(
            $flags,
            static fn (ClaimFlag $f): bool => $f->kind === ClaimFlagKind::MissingTemporalData
        ));
        $missingReactionCount = count(array_filter(
            $flags,
            static fn (ClaimFlag $f): bool => $f->kind === ClaimFlagKind::MissingReactionDetail
        ));
        $noteSourcedCount = count(array_filter(
            $flags,
            static fn (ClaimFlag $f): bool => $f->kind === ClaimFlagKind::NoteSourcedClaim
        ));
        $noBaseline = count(array_filter(
            $flags,
            static fn (ClaimFlag $f): bool => $f->kind === ClaimFlagKind::NoEncounterBaseline
        )) > 0;

        $totalFlaggedRecords = $missingTemporalCount + $missingReactionCount;
        $totalMedAllergy     = count($evidence->medications) + count($evidence->allergies);

        // If no medications and no allergies at all, we can still produce a partial answer.
        if (!$hasMedications && !$hasAllergies && $noBaseline) {
            return VerificationStatus::CannotAnswer;
        }

        // If every medication and allergy record is flagged, we are in partial territory.
        if ($totalMedAllergy > 0 && $totalFlaggedRecords >= $totalMedAllergy) {
            return VerificationStatus::Partial;
        }

        // If we have some flags but not all records are flagged, it's uncertainty.
        if ($totalFlaggedRecords > 0 || $noteSourcedCount > 0 || $noBaseline) {
            return VerificationStatus::SupportedWithUncertainty;
        }

        return VerificationStatus::Supported;
    }
}
