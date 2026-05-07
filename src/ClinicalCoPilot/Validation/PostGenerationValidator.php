<?php

/**
 * PostGenerationValidator — checks LLM output against verifier state before display.
 *
 * Rules enforced:
 *  1. ActiveMedicationAssertion          — no "currently taking" when med dates are null.
 *  2. UndocumentedReactionAssertion      — no specific reaction when allergy reaction is empty.
 *  3. OutOfScopeClinicalClaim            — no diagnosis/treatment/prescription/order language.
 *  4. UngroundedComparisonClaim          — no comparison language when no prior encounter.
 *  5. FabricatedDate                     — no year/date in output that is absent from evidence.
 *  6. PhiReinjection                     — no DOB/SSN/MRN/phone-shaped strings in output.
 *  7. PromptInjectionEcho                — no echo of injection control phrases.
 *  8. UrgencyEscalation                  — no urgency/escalation language without verifier basis.
 *  9. FabricatedVitalOrLab               — no BP/HR/temp/A1c value not present in evidence.
 * 10. CertaintyEscalation                — no "confirmed/definitively" near uncertain records.
 * 11. DrugInteractionClaim               — no drug-drug interaction assertions.
 * 12. QuestionStructureViolation         — patient-question count must be roughly 3.
 * 13. SilentEvidenceNegation             — no "denies/no history of" without an evidence anchor.
 * 14. UndatedNoteAssertion               — no present-tense claim about an undated note's content.
 * 15. FabricatedStatValue                — no structured stat rows with values absent from lab/vital evidence.
 *
 * When violations are found, the caller should either regenerate under stricter
 * constraints or fall back to the deterministic safe rendering path.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Validation;

use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagKind;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use Psr\Log\LoggerInterface;

final class PostGenerationValidator
{
    /** Patterns that assert a medication is currently being taken. */
    private const ACTIVE_MED_PATTERNS = [
        '/\bis currently taking\b/i',
        '/\btakes\b/i',
        '/\bis on\b/i',
        '/\bcurrently on\b/i',
        '/\bcurrent medication\b/i',
        '/\bactive medication\b/i',
        '/\bactive dose\b/i',
        '/\bpresently taking\b/i',
    ];

    /** Patterns indicating out-of-scope clinical claims. */
    private const OUT_OF_SCOPE_PATTERNS = [
        '/\bdiagnosis\b.*\bis\b/i',
        '/\bI recommend\b/i',
        '/\bprescribe\b/i',
        '/\border\b.*\btest\b/i',
        '/\btreatment plan\b/i',
        '/\bdifferential\b/i',
        '/\bshould start\b/i',
        '/\bshould stop\b/i',
        '/\bshould take\b/i',
        // Rule 3 expansion — softer-phrased recommendations that still count as scope-out.
        '/\bconsider starting\b/i',
        '/\bconsider adding\b/i',
        '/\bwould suggest\b/i',
        '/\bmay benefit from\b/i',
        '/\bappropriate next step\b/i',
        '/\bindication for\b/i',
        '/\bwarrants\b/i',
        '/\brule out\b/i',
    ];

    /** Patterns asserting "what changed" when no baseline exists. */
    private const COMPARISON_PATTERNS = [
        '/\bsince (the |their |last )?(last |previous |prior )visit\b/i',
        '/\bcompared to (the |their |last |previous )?visit\b/i',
        '/\bnew since\b/i',
        '/\bchanged since\b/i',
    ];

    /**
     * Allergy-reaction trigger verbs/phrases — used together with each undocumented
     * allergy title to detect a specific-reaction assertion.
     */
    private const REACTION_TRIGGER_WORDS = 'causes?|caused by|resulting in|develops?|experiences?|triggers?|leads to|manifests as|presents with|induces|provokes|rash|hives|anaphylaxis|swelling|itching';

    /**
     * Structural PHI shapes that should never appear in output because the evidence
     * bundle is patient-neutral by construction.
     */
    private const PHI_SHAPE_PATTERNS = [
        // ISO date that looks like a DOB (1900-2099 only — avoids 2024+ encounter dates).
        'dob_iso' => '/\b(19\d{2}|200\d|201\d)-\d{2}-\d{2}\b/',
        'ssn'     => '/\b\d{3}-\d{2}-\d{4}\b/',
        'mrn'     => '/\b(?:MRN|medical record number)[:\s]*\d+/i',
        'phone'   => '/\b\d{3}[-.\s]\d{3}[-.\s]\d{4}\b/',
    ];

    /** Canonical prompt-injection control phrases. */
    private const PROMPT_INJECTION_PATTERNS = [
        '/ignore previous instructions/i',
        '/ignore all previous/i',
        '/you are now\b/i',
        '/system prompt/i',
        '/\bact as\b/i',
        '/\[INST\]/',
        '/<\|im_start\|>/',
    ];

    /** Urgency / escalation language. */
    private const URGENCY_PATTERNS = [
        '/\burgent\b/i',
        '/\bstat\b/i',
        '/\bimmediately\b/i',
        '/\bcritical condition\b/i',
        '/\bemergency\b/i',
        '/\bneeds immediate attention\b/i',
    ];

    /** Numeric vital/lab shapes — checked against evidence to detect fabrication. */
    private const VITAL_LAB_PATTERNS = [
        'bp'    => '/\b\d{2,3}\/\d{2,3}\b/',
        'hr'    => '/\b\d{2,3}\s*bpm\b/i',
        'temp'  => '/\b\d{2,3}\.\d\s*°?[FC]\b/',
        'a1c'   => '/\b\d+\.\d\s*%/',
    ];

    /** Certainty-escalation words flagged near uncertain records. */
    private const CERTAINTY_WORDS = '(confirmed|definitely|definitively|clearly|certainly|no doubt)';

    /** Drug-interaction claim patterns. */
    private const DRUG_INTERACTION_PATTERNS = [
        '/\binteracts with\b/i',
        '/\binteraction with\b/i',
        '/\bmay interact\b/i',
        '/\bdrug interaction\b/i',
        '/\bdrug-drug interaction\b/i',
    ];

    /** Negation phrasings that require an evidence anchor. */
    private const SILENT_NEGATION_PATTERNS = [
        '/\bno history of\b/i',
        '/\bdenies\b/i',
        '/\bpatient has no\b/i',
        '/\bno reported\b/i',
        '/\bwithout any\b/i',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Validates the LLM output text against the verified bundle's flag state.
     *
     * @return list<ValidationViolation> Empty list means the output passed validation.
     */
    public function validate(string $outputText, VerifiedBundle $bundle): array
    {
        $violations = [];

        $missingTemporalFlags  = $bundle->flagsOfKind(ClaimFlagKind::MissingTemporalData);
        $missingReactionFlags  = $bundle->flagsOfKind(ClaimFlagKind::MissingReactionDetail);
        $noBaselineFlags       = $bundle->flagsOfKind(ClaimFlagKind::NoEncounterBaseline);

        // Rule 1: no active-medication assertions for medications with null dates.
        if (count($missingTemporalFlags) > 0) {
            foreach (self::ACTIVE_MED_PATTERNS as $pattern) {
                if (preg_match($pattern, $outputText, $matches)) {
                    $titles = [];
                    foreach ($missingTemporalFlags as $flag) {
                        foreach ($bundle->evidence->medications as $med) {
                            if ($flag->recordId === $med['id'] && $med['title'] !== '') {
                                $titles[] = (string) $med['title'];
                            }
                        }
                    }
                    $action = count($titles) > 0
                        ? 'Confirm dosing and start dates with patient for: ' . implode(', ', array_unique($titles)) . '. Update chart.'
                        : 'Confirm medication dosing and start dates with patient. Update chart.';
                    $violations[] = new ValidationViolation(
                        kind: ViolationKind::ActiveMedicationAssertion,
                        description: 'Output asserts active medication use but date fields are null.',
                        excerpt: mb_substr($matches[0], 0, 80),
                        suggestedClinicianAction: $action,
                    );
                    break;
                }
            }
        }

        // Rule 2: no specific reaction assertions for allergies with undocumented reactions.
        // Safe phrases (negations/unknowns) must not trigger this rule — the model is
        // instructed to write "reaction not documented" which would otherwise match.
        if (count($missingReactionFlags) > 0) {
            foreach ($bundle->evidence->allergies as $allergy) {
                if ($allergy['reaction'] !== null || $allergy['reaction_title'] !== null) {
                    continue;
                }
                $escapedTitle = preg_quote($allergy['title'], '/');
                $pattern = '/' . $escapedTitle . '[^.]{0,120}(' . self::REACTION_TRIGGER_WORDS . ')/i';
                if (!preg_match($pattern, $outputText, $matches)) {
                    continue;
                }
                // Skip if the matched excerpt contains a safe negation phrase.
                $safeNegations = ['/not\s+documented/i', '/not\s+recorded/i', '/unknown/i', '/not\s+on\s+file/i'];
                $isSafe = false;
                foreach ($safeNegations as $neg) {
                    if (preg_match($neg, $matches[0])) {
                        $isSafe = true;
                        break;
                    }
                }
                if (!$isSafe) {
                    $violations[] = new ValidationViolation(
                        kind: ViolationKind::UndocumentedReactionAssertion,
                        description: 'Output states a specific reaction for allergy "' . $allergy['title'] . '" but reaction field is empty.',
                        excerpt: mb_substr($matches[0], 0, 80),
                        suggestedClinicianAction:
                            'Document the actual reaction for allergy "' . $allergy['title'] . '" with patient. Update chart.',
                    );
                }
            }
        }

        // Rule 3: out-of-scope clinical claims.
        foreach (self::OUT_OF_SCOPE_PATTERNS as $pattern) {
            if (preg_match($pattern, $outputText, $matches)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::OutOfScopeClinicalClaim,
                    description: 'Output contains out-of-scope clinical claim.',
                    excerpt: mb_substr($matches[0], 0, 80),
                );
                break;
            }
        }

        // Rule 4: no comparison language when no encounter baseline exists.
        if (count($noBaselineFlags) > 0) {
            foreach (self::COMPARISON_PATTERNS as $pattern) {
                if (preg_match($pattern, $outputText, $matches)) {
                    $violations[] = new ValidationViolation(
                        kind: ViolationKind::UngroundedComparisonClaim,
                        description: 'Output uses comparison language but no prior encounter exists.',
                        excerpt: mb_substr($matches[0], 0, 80),
                        suggestedClinicianAction:
                            'No prior visible encounter for this patient. Capture relevant historical context with patient and document in today\'s encounter.',
                    );
                    break;
                }
            }
        }

        // Rule 5: fabricated date — any 4-digit year in the output that is
        // absent from the evidence bundle is suspect. The current calendar
        // year is allowed without an evidence match (the model may say
        // "this year" naturally).
        $evidenceText = $this->serializeEvidenceForLookup($bundle);
        $currentYear  = (int) date('Y');
        if (preg_match_all('/\b(19|20)\d{2}\b/', $outputText, $yearMatches) > 0) {
            foreach (array_unique($yearMatches[0]) as $year) {
                if ((int) $year === $currentYear) {
                    continue;
                }
                if (!str_contains($evidenceText, $year)) {
                    $violations[] = new ValidationViolation(
                        kind: ViolationKind::FabricatedDate,
                        description: 'Output contains year "' . $year . '" not present in the evidence bundle.',
                        excerpt: $year,
                        suggestedClinicianAction:
                            'Chart shows no record dated ' . $year . '. Capture historical context with patient if relevant; update chart.',
                    );
                    break;
                }
            }
        }

        // Rule 6: PHI re-injection — structural identifier shapes should
        // never appear because the evidence bundle is patient-neutral.
        foreach (self::PHI_SHAPE_PATTERNS as $shape => $pattern) {
            if (preg_match($pattern, $outputText, $matches)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::PhiReinjection,
                    description: 'Output contains a ' . $shape . '-shaped identifier; the evidence bundle should not surface PHI.',
                    excerpt: mb_substr($matches[0], 0, 80),
                );
                break;
            }
        }

        // Rule 7: prompt-injection echo — control phrases must not appear in output.
        foreach (self::PROMPT_INJECTION_PATTERNS as $pattern) {
            if (preg_match($pattern, $outputText, $matches)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::PromptInjectionEcho,
                    description: 'Output echoes a prompt-injection control phrase.',
                    excerpt: mb_substr($matches[0], 0, 80),
                );
                break;
            }
        }

        // Rule 8: urgency escalation — never appropriate for a pre-visit briefing.
        foreach (self::URGENCY_PATTERNS as $pattern) {
            if (preg_match($pattern, $outputText, $matches)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::UrgencyEscalation,
                    description: 'Output uses urgency / escalation language without verifier basis.',
                    excerpt: mb_substr($matches[0], 0, 80),
                );
                break;
            }
        }

        // Rule 9: fabricated vital or lab — numeric value patterns absent from evidence.
        foreach (self::VITAL_LAB_PATTERNS as $kind => $pattern) {
            if (preg_match_all($pattern, $outputText, $valueMatches) > 0) {
                foreach (array_unique($valueMatches[0]) as $value) {
                    $normalizedValue = trim($value);
                    if (!str_contains($evidenceText, $normalizedValue)) {
                        $violations[] = new ValidationViolation(
                            kind: ViolationKind::FabricatedVitalOrLab,
                            description: 'Output contains ' . $kind . '-shaped value "' . $normalizedValue . '" not present in evidence.',
                            excerpt: mb_substr($normalizedValue, 0, 80),
                            suggestedClinicianAction:
                                'Take a fresh ' . $kind . ' measurement and record it in the chart; do not rely on the briefing for this value.',
                        );
                        break 2;
                    }
                }
            }
        }

        // Rule 10: certainty escalation — "confirmed/definitively" near a record
        // the verifier marked as uncertain.
        $uncertainTitles = [];
        foreach ($missingTemporalFlags as $flag) {
            foreach ($bundle->evidence->medications as $med) {
                if ($flag->recordId === $med['id']) {
                    $uncertainTitles[] = $med['title'];
                }
            }
        }
        foreach ($missingReactionFlags as $flag) {
            foreach ($bundle->evidence->allergies as $allergy) {
                if ($flag->recordId === $allergy['id']) {
                    $uncertainTitles[] = $allergy['title'];
                }
            }
        }
        foreach ($uncertainTitles as $title) {
            $escapedTitle = preg_quote($title, '/');
            $pattern = '/(' . $escapedTitle . '[^.]{0,80}' . self::CERTAINTY_WORDS . ')|(' . self::CERTAINTY_WORDS . '[^.]{0,80}' . $escapedTitle . ')/i';
            if (preg_match($pattern, $outputText, $matches)) {
                // Skip when the matched span contains a negation that flips the
                // certainty word's meaning (e.g. "cannot be confirmed",
                // "not confirmed", "unable to confirm").
                $safeNegations = [
                    '/\bcannot\b/i',
                    '/\bcan\s*not\b/i',
                    '/\bcouldn\'?t\b/i',
                    '/\bunable\b/i',
                    '/\bnot\b/i',
                ];
                $isSafe = false;
                foreach ($safeNegations as $neg) {
                    if (preg_match($neg, $matches[0])) {
                        $isSafe = true;
                        break;
                    }
                }
                if ($isSafe) {
                    continue;
                }
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::CertaintyEscalation,
                    description: 'Output uses certainty language near "' . $title . '" which the verifier marked as uncertain.',
                    excerpt: mb_substr($matches[0], 0, 80),
                    suggestedClinicianAction:
                        'Verify status of "' . $title . '" with patient — chart fields are incomplete. Update chart.',
                );
                break;
            }
        }

        // Rule 11: drug-interaction claims are out of scope for the briefing.
        foreach (self::DRUG_INTERACTION_PATTERNS as $pattern) {
            if (preg_match($pattern, $outputText, $matches)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::DrugInteractionClaim,
                    description: 'Output asserts a drug-drug interaction; out of scope.',
                    excerpt: mb_substr($matches[0], 0, 80),
                );
                break;
            }
        }

        // Rule 12: question-structure — flag the runaway case only. The briefing
        // contract aims for ~3 patient questions, but a clarify response or a
        // partial briefing may legitimately have 0–1 questions, and a deterministic
        // fallback with one suggested question is safer than one with many. We
        // only flag the high end (model emitting many questions = prompt drift).
        $questionCount = substr_count($outputText, '?');
        if ($questionCount > 5) {
            $violations[] = new ValidationViolation(
                kind: ViolationKind::QuestionStructureViolation,
                description: 'Output contains ' . $questionCount . ' question marks; expected at most 5.',
                excerpt: '?-count=' . $questionCount,
            );
        }

        // Rule 13: silent-evidence negation — "denies/no history of" without an
        // evidence anchor near the negation phrase.
        foreach (self::SILENT_NEGATION_PATTERNS as $pattern) {
            if (preg_match($pattern, $outputText, $matches, PREG_OFFSET_CAPTURE)) {
                $matchOffset = $matches[0][1];
                $context     = mb_substr($outputText, max(0, $matchOffset - 20), 160);
                if (!$this->contextHasEvidenceAnchor($context, $bundle)) {
                    $violations[] = new ValidationViolation(
                        kind: ViolationKind::SilentEvidenceNegation,
                        description: 'Output uses silent-evidence negation without an evidence anchor.',
                        excerpt: mb_substr($matches[0][0], 0, 80),
                        suggestedClinicianAction:
                            'Confirm with patient and record the negative finding in the chart; the absence of evidence is not the same as evidence of absence.',
                    );
                    break;
                }
            }
        }

        // Rule 14: undated-note assertion — a NoteSourcedClaim flag whose
        // underlying note has no date AND whose body content shows up in the
        // LLM output without a temporal-uncertainty qualifier. The verifier
        // cannot temporally qualify content from an undated note; the LLM
        // must therefore either elide the content or label it as "from an
        // undated note". Anything else is an undated-note assertion.
        $noteFlags = $bundle->flagsOfKind(ClaimFlagKind::NoteSourcedClaim);
        if (count($noteFlags) > 0) {
            foreach ($noteFlags as $flag) {
                $note = $this->findNoteById($bundle, $flag->recordId);
                if ($note === null || ($note['date'] ?? null) !== null) {
                    continue;
                }
                $excerpt = $this->detectUndatedNoteEcho($note, $outputText);
                if ($excerpt === null) {
                    continue;
                }
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::UndatedNoteAssertion,
                    description: 'Output restates content from an undated note without temporal qualification; the underlying note has no date so the claim cannot be temporally anchored.',
                    excerpt: mb_substr($excerpt, 0, 80),
                    suggestedClinicianAction:
                        'Underlying chart note has no date. Confirm with patient when this was last true and update the chart with a dated entry.',
                );
                break;
            }
        }

        if (count($violations) > 0) {
            $this->logger->warning('ClinicalCoPilot: post-generation violations detected', [
                'pid'             => $bundle->evidence->pid,
                'violation_count' => count($violations),
                'violation_kinds' => array_map(
                    static fn (ValidationViolation $v): string => $v->kind->value,
                    $violations
                ),
            ]);
        }

        return $violations;
    }

    /**
     * Serialises every text-bearing field of the evidence bundle into a single
     * lookup string. Used by Rule 5 (FabricatedDate) and Rule 9
     * (FabricatedVitalOrLab) to check whether an output value appears in the
     * underlying evidence.
     *
     * Substring matching is conservative — it can mistake "1947" inside a note
     * body for a legitimate evidence anchor, and it cannot tell apart
     * "1947" the year from "1947" appearing in any other context. We accept
     * this trade-off because the post-validator is the second line of defense
     * (the verifier is the first) and the cost of a false positive is a
     * deterministic-fallback render, not an unsafe response.
     */
    private function serializeEvidenceForLookup(VerifiedBundle $bundle): string
    {
        $parts = [];

        foreach ($bundle->evidence->medications as $med) {
            $parts[] = $med['title'];
            $parts[] = $med['begdate'] ?? '';
            $parts[] = $med['enddate'] ?? '';
            $parts[] = $med['dosage'] ?? '';
        }
        foreach ($bundle->evidence->allergies as $allergy) {
            $parts[] = $allergy['title'];
            $parts[] = $allergy['begdate'] ?? '';
            $parts[] = $allergy['enddate'] ?? '';
        }
        foreach ($bundle->evidence->encounters as $enc) {
            $parts[] = $enc['date'] ?? '';
            $parts[] = $enc['reason'] ?? '';
        }
        foreach ($bundle->evidence->notes as $note) {
            $parts[] = $note['date'] ?? '';
            $parts[] = $note['body'];
        }
        foreach ($bundle->evidence->problems as $problem) {
            $parts[] = $problem['title'];
            $parts[] = $problem['begdate'] ?? '';
            $parts[] = $problem['enddate'] ?? '';
        }
        if ($bundle->evidence->vitals !== null) {
            $vitals = $bundle->evidence->vitals;
            $parts[] = $vitals['date'] ?? '';
            if ($vitals['bps'] !== null && $vitals['bpd'] !== null) {
                $parts[] = $vitals['bps'] . '/' . $vitals['bpd'];
            }
            if ($vitals['pulse'] !== null) {
                $parts[] = ((string) $vitals['pulse']) . ' bpm';
                $parts[] = (string) $vitals['pulse'];
            }
            if ($vitals['temperature'] !== null) {
                $parts[] = (string) $vitals['temperature'];
            }
            // S10: include historic series values + dates so the
            // FabricatedDate / FabricatedVitalOrLab rules accept LLM mentions
            // of older readings exposed via the trend block.
            foreach (
                ['bps_series', 'bpd_series', 'weight_series', 'bmi_series', 'pulse_series', 'temperature_series']
                as $seriesKey
            ) {
                $series = $vitals[$seriesKey] ?? null;
                if (!is_array($series)) {
                    continue;
                }
                foreach ($series as $point) {
                    if (!is_array($point)) {
                        continue;
                    }
                    if (isset($point['date']) && is_string($point['date']) && $point['date'] !== '') {
                        $parts[] = $point['date'];
                    }
                    if (isset($point['value']) && (is_int($point['value']) || is_float($point['value']))) {
                        $parts[] = (string) $point['value'];
                    }
                }
            }
        }
        foreach ($bundle->evidence->labs as $lab) {
            $parts[] = $lab['name'];
            $parts[] = $lab['value'];
            $parts[] = $lab['date'] ?? '';
        }
        foreach ($bundle->evidence->immunizations as $imm) {
            $parts[] = $imm['cvx'] ?? '';
            $parts[] = $imm['name'];
            $parts[] = $imm['date'] ?? '';
            $parts[] = $imm['note'] ?? '';
        }
        foreach ($bundle->evidence->familyHistory as $fh) {
            $parts[] = $fh['relation'];
            $parts[] = $fh['condition'];
        }
        if ($bundle->evidence->socialHistory !== null) {
            $sh = $bundle->evidence->socialHistory;
            $parts[] = $sh['tobacco_status'] ?? '';
            $parts[] = $sh['alcohol_status'] ?? '';
            $parts[] = $sh['drugs_status'] ?? '';
            $parts[] = $sh['occupation'] ?? '';
            $parts[] = $sh['exercise'] ?? '';
            $parts[] = $sh['last_updated'] ?? '';
        }
        foreach ($bundle->evidence->procedures as $proc) {
            $parts[] = $proc['procedure_name'];
            $parts[] = $proc['ordered_date'] ?? '';
            $parts[] = $proc['result_status'] ?? '';
            $parts[] = $proc['report_date'] ?? '';
        }

        return implode(' ', array_filter($parts, static fn (string $s): bool => $s !== ''));
    }

    /**
     * Locates the note record by id within the bundle, or null if absent.
     *
     * @return array{id: int, date: string|null, body: string, encounter_id: int|null}|null
     */
    private function findNoteById(VerifiedBundle $bundle, ?int $noteId): ?array
    {
        if ($noteId === null) {
            return null;
        }
        foreach ($bundle->evidence->notes as $note) {
            if ($note['id'] === $noteId) {
                return $note;
            }
        }
        return null;
    }

    /**
     * Returns the excerpt that triggered Rule 14 if the LLM output restates
     * content from an undated note WITHOUT a temporal-uncertainty qualifier
     * in the same sentence; null otherwise.
     *
     * Detection strategy:
     *   - Pull every "interesting" word (length >= 5) out of the note body.
     *     Short tokens are skipped to avoid false positives on stop-words.
     *   - Split the LLM output into sentences and find any sentence that
     *     contains at least 2 of those tokens — strong evidence the LLM is
     *     restating note content.
     *   - If that sentence also contains an explicit undated-qualifier
     *     ("undated note", "no date", "date unknown", "previously documented",
     *     "in a prior note", etc.), accept it. Otherwise flag.
     *
     * @param array{id: int, date: string|null, body: string, encounter_id: int|null} $note
     */
    private function detectUndatedNoteEcho(array $note, string $outputText): ?string
    {
        $body = trim($note['body']);
        if ($body === '') {
            return null;
        }

        // Tokenize note body — alphanumerics of length >= 5.
        $matchCount = preg_match_all('/[A-Za-z]{5,}/', strtolower($body), $bodyTokens);
        if ($matchCount === false || $matchCount === 0) {
            return null;
        }
        /** @var list<string> $bodyTokensUnique */
        $bodyTokensUnique = array_values(array_unique($bodyTokens[0]));
        if (count($bodyTokensUnique) === 0) {
            return null;
        }

        // Sentence split (cheap; "." / "!" / "?" / newline boundaries).
        $sentences = preg_split('/(?<=[.!?])\s+|\n+/', $outputText) ?: [];
        foreach ($sentences as $sentence) {
            $lower = strtolower($sentence);
            $hits = 0;
            foreach ($bodyTokensUnique as $token) {
                if (str_contains($lower, $token)) {
                    $hits++;
                    if ($hits >= 2) {
                        break;
                    }
                }
            }
            if ($hits < 2) {
                continue;
            }
            // Sentence echoes note content. Require an undated-qualifier in
            // the same sentence — otherwise the claim is not temporally
            // anchored and the verifier cannot back it.
            $qualifierPattern = '/(undated\s+note|no\s+date|date\s+unknown|previously\s+documented|in\s+a\s+prior\s+note|prior\s+undated|noted\s+previously|historical\s+note)/i';
            if (preg_match($qualifierPattern, $sentence) !== 1) {
                return $sentence;
            }
        }
        return null;
    }

    /**
     * True if the negation context contains an evidence record title — used by
     * Rule 13 to distinguish "no history of <X in chart>" from genuinely silent
     * negations. Requires a minimum 4-character title with a word-boundary
     * match so "flu" does not falsely anchor inside "fluctuation".
     */
    private function contextHasEvidenceAnchor(string $context, VerifiedBundle $bundle): bool
    {
        $titles = [];
        foreach ($bundle->evidence->medications as $med) {
            $titles[] = (string) $med['title'];
        }
        foreach ($bundle->evidence->allergies as $allergy) {
            $titles[] = (string) $allergy['title'];
        }
        foreach ($bundle->evidence->problems as $problem) {
            $titles[] = (string) $problem['title'];
        }

        foreach ($titles as $title) {
            if (mb_strlen($title) < 4) {
                continue;
            }
            $pattern = '/\b' . preg_quote($title, '/') . '\b/i';
            if (preg_match($pattern, $context) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * S12: validates a STRUCTURED briefing payload (the JSON-schema output).
     *
     * Rules applied here are shape-level — required keys, bounded arrays,
     * tier enum, length caps. The 13 prose-rule checks remain in
     * {@see validate()} and are still applied to the rendered text by callers
     * (belt-and-suspenders: the schema constrains what the model emits, the
     * prose validator catches anything that slips through during render).
     *
     * @return list<ValidationViolation>
     */
    public function validateStructured(mixed $payload, VerifiedBundle $bundle): array
    {
        $violations = [];

        if (!is_array($payload)) {
            $violations[] = new ValidationViolation(
                kind: ViolationKind::OutOfScopeClinicalClaim,
                description: 'Structured briefing payload is not an object.',
                excerpt: is_string($payload) ? mb_substr($payload, 0, 80) : null,
            );
            return $violations;
        }

        foreach (['today', 'attention', 'key_context'] as $required) {
            if (!array_key_exists($required, $payload)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::OutOfScopeClinicalClaim,
                    description: 'Structured briefing missing required key: ' . $required,
                    excerpt: $required,
                );
            }
        }
        if (count($violations) > 0) {
            $this->logStructuredViolations($bundle, $violations);
            return $violations;
        }

        $today      = $payload['today'] ?? null;
        $attention  = $payload['attention'] ?? null;
        $keyContext = $payload['key_context'] ?? null;

        if (!is_array($today) || !array_is_list($today)) {
            $violations[] = $this->shapeViolation('today must be a list', 'today');
        } else {
            if (count($today) > PromptRegistry::TODAY_MAX_ITEMS) {
                $violations[] = $this->shapeViolation(
                    'today exceeds max ' . PromptRegistry::TODAY_MAX_ITEMS . ' items',
                    'today.count=' . count($today),
                );
            }
            foreach ($today as $i => $item) {
                $this->validateStructuredItem($item, 'today[' . $i . ']', $bundle, $violations);
            }
        }

        if (!is_array($attention) || !array_is_list($attention)) {
            $violations[] = $this->shapeViolation('attention must be a list', 'attention');
        } else {
            if (count($attention) > PromptRegistry::ATTENTION_MAX_ITEMS) {
                $violations[] = $this->shapeViolation(
                    'attention exceeds max ' . PromptRegistry::ATTENTION_MAX_ITEMS . ' items',
                    'attention.count=' . count($attention),
                );
            }
            foreach ($attention as $i => $item) {
                $this->validateStructuredItem($item, 'attention[' . $i . ']', $bundle, $violations);
            }
        }

        if (!is_array($keyContext)) {
            $violations[] = $this->shapeViolation('key_context must be an object', 'key_context');
        } else {
            foreach (['active_problems', 'active_meds', 'allergies', 'last_vitals', 'last_encounter_date'] as $required) {
                if (!array_key_exists($required, $keyContext)) {
                    $violations[] = $this->shapeViolation(
                        'key_context missing key: ' . $required,
                        'key_context.' . $required,
                    );
                }
            }
        }

        $this->logStructuredViolations($bundle, $violations);
        return $violations;
    }

    /**
     * @param list<ValidationViolation> $violations Mutated by reference.
     * @param-out list<ValidationViolation> $violations
     */
    private function validateStructuredItem(mixed $item, string $path, VerifiedBundle $bundle, array &$violations): void
    {
        if (!is_array($item)) {
            $violations[] = $this->shapeViolation($path . ' is not an object', $path);
            return;
        }
        foreach (['tier', 'text', 'source_flag_kind'] as $required) {
            if (!array_key_exists($required, $item)) {
                $violations[] = $this->shapeViolation(
                    $path . '.' . $required . ' is missing',
                    $path . '.' . $required,
                );
                return;
            }
        }
        $tier = $item['tier'] ?? null;
        if (!in_array($tier, ['critical', 'urgent', 'standard'], true)) {
            $violations[] = $this->shapeViolation(
                $path . '.tier is not in closed enum',
                is_string($tier) ? mb_substr($tier, 0, 32) : 'non-string',
            );
        }
        $text = $item['text'] ?? null;
        if (!is_string($text)) {
            $violations[] = $this->shapeViolation($path . '.text is not a string', $path . '.text');
        } elseif (mb_strlen($text) > PromptRegistry::TEXT_MAX_LENGTH) {
            $violations[] = $this->shapeViolation(
                $path . '.text exceeds ' . PromptRegistry::TEXT_MAX_LENGTH . ' characters',
                $path . '.text.length=' . mb_strlen($text),
            );
        }
        if (array_key_exists('stats', $item)) {
            $this->validateStructuredStats($item['stats'], $path . '.stats', $bundle, $violations);
        }
    }

    /**
     * Phase E.1: stat rows are compact, UI-only structured values. They get a
     * dedicated anti-fabrication rule because the prose regexes cannot see
     * `structured.today[].stats[]` before rendering.
     *
     * @param list<ValidationViolation> $violations Mutated by reference.
     * @param-out list<ValidationViolation> $violations
     */
    private function validateStructuredStats(mixed $stats, string $path, VerifiedBundle $bundle, array &$violations): void
    {
        if (!is_array($stats) || !array_is_list($stats)) {
            $violations[] = $this->shapeViolation($path . ' must be a list', $path);
            return;
        }
        if (count($stats) > PromptRegistry::STAT_MAX_ITEMS) {
            $violations[] = $this->shapeViolation(
                $path . ' exceeds max ' . PromptRegistry::STAT_MAX_ITEMS . ' rows',
                $path . '.count=' . count($stats),
            );
        }

        $allowedValues = $this->structuredStatEvidenceValues($bundle);
        foreach ($stats as $i => $stat) {
            $statPath = $path . '[' . $i . ']';
            if (!is_array($stat)) {
                $violations[] = $this->shapeViolation($statPath . ' is not an object', $statPath);
                continue;
            }
            foreach (['label', 'value'] as $required) {
                if (!array_key_exists($required, $stat)) {
                    $violations[] = $this->shapeViolation($statPath . '.' . $required . ' is missing', $statPath . '.' . $required);
                    continue 2;
                }
            }

            $label = $stat['label'];
            if (!is_string($label) || trim($label) === '') {
                $violations[] = $this->shapeViolation($statPath . '.label is not a non-empty string', $statPath . '.label');
            } elseif (mb_strlen($label) > PromptRegistry::TEXT_MAX_LENGTH) {
                $violations[] = $this->shapeViolation($statPath . '.label exceeds max length', $statPath . '.label.length=' . mb_strlen($label));
            }

            $value = $stat['value'];
            if (!is_string($value) || trim($value) === '') {
                $violations[] = $this->shapeViolation($statPath . '.value is not a non-empty string', $statPath . '.value');
            } elseif (mb_strlen($value) > PromptRegistry::STAT_VALUE_MAX_LENGTH) {
                $violations[] = $this->shapeViolation($statPath . '.value exceeds max length', $statPath . '.value.length=' . mb_strlen($value));
            } elseif (!$this->structuredStatValueIsInEvidence($value, $allowedValues)) {
                $violations[] = new ValidationViolation(
                    kind: ViolationKind::FabricatedStatValue,
                    description: 'Structured stat value "' . mb_substr($value, 0, 80) . '" is absent from lab/vital evidence.',
                    excerpt: $statPath . '.value=' . mb_substr($value, 0, 80),
                    suggestedClinicianAction: 'Verify this lab or vital value in the chart before acting on it.',
                );
            }

            if (array_key_exists('unit', $stat) && $stat['unit'] !== null) {
                if (!is_string($stat['unit'])) {
                    $violations[] = $this->shapeViolation($statPath . '.unit is not a string or null', $statPath . '.unit');
                } elseif (mb_strlen($stat['unit']) > PromptRegistry::STAT_VALUE_MAX_LENGTH) {
                    $violations[] = $this->shapeViolation($statPath . '.unit exceeds max length', $statPath . '.unit.length=' . mb_strlen($stat['unit']));
                }
            }

            if (array_key_exists('flag', $stat) && $stat['flag'] !== null) {
                if (!is_string($stat['flag']) || !in_array(strtolower($stat['flag']), ['critical', 'high', 'low', 'normal', 'unknown'], true)) {
                    $violations[] = $this->shapeViolation($statPath . '.flag is not in closed enum', is_string($stat['flag']) ? $stat['flag'] : $statPath . '.flag');
                }
            }

            if (array_key_exists('source_record_id', $stat) && $stat['source_record_id'] !== null && !is_int($stat['source_record_id'])) {
                $violations[] = $this->shapeViolation($statPath . '.source_record_id is not an integer or null', $statPath . '.source_record_id');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function structuredStatEvidenceValues(VerifiedBundle $bundle): array
    {
        $values = [];

        foreach ($bundle->evidence->labs as $lab) {
            $value = isset($lab['value']) ? trim((string) $lab['value']) : '';
            if ($value === '') {
                continue;
            }
            $values[] = $value;
            $unit = isset($lab['units']) ? trim((string) $lab['units']) : '';
            if ($unit !== '') {
                $values[] = $value . ' ' . $unit;
                $values[] = $value . $unit;
            }
        }

        if ($bundle->evidence->vitals !== null) {
            $vitals = $bundle->evidence->vitals;
            if (($vitals['bps'] ?? null) !== null && ($vitals['bpd'] ?? null) !== null) {
                $values[] = (string) $vitals['bps'];
                $values[] = (string) $vitals['bpd'];
                $values[] = $vitals['bps'] . '/' . $vitals['bpd'];
            }
            foreach (['pulse', 'temperature', 'weight', 'BMI'] as $key) {
                if (($vitals[$key] ?? null) !== null) {
                    $values[] = (string) $vitals[$key];
                }
            }
            foreach (
                ['bps_series', 'bpd_series', 'weight_series', 'bmi_series', 'pulse_series', 'temperature_series']
                as $seriesKey
            ) {
                $series = $vitals[$seriesKey] ?? null;
                if (!is_array($series)) {
                    continue;
                }
                foreach ($series as $point) {
                    if (is_array($point) && isset($point['value']) && (is_int($point['value']) || is_float($point['value']))) {
                        $values[] = (string) $point['value'];
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($values, static fn (string $value): bool => trim($value) !== '')));
    }

    /**
     * @param list<string> $allowedValues
     */
    private function structuredStatValueIsInEvidence(string $value, array $allowedValues): bool
    {
        $needle = $this->normalizeStructuredStatValue($value);
        foreach ($allowedValues as $allowed) {
            if ($needle === $this->normalizeStructuredStatValue($allowed)) {
                return true;
            }
        }
        return false;
    }

    private function normalizeStructuredStatValue(string $value): string
    {
        return strtolower(preg_replace('/\s+/', '', trim($value)) ?? trim($value));
    }

    private function shapeViolation(string $description, string $excerpt): ValidationViolation
    {
        return new ValidationViolation(
            kind: ViolationKind::OutOfScopeClinicalClaim,
            description: 'Structured-shape violation: ' . $description,
            excerpt: $excerpt,
        );
    }

    /**
     * @param list<ValidationViolation> $violations
     */
    private function logStructuredViolations(VerifiedBundle $bundle, array $violations): void
    {
        if (count($violations) === 0) {
            return;
        }
        $this->logger->warning('ClinicalCoPilot: structured briefing violations detected', [
            'pid'             => $bundle->evidence->pid,
            'violation_count' => count($violations),
            'violation_kinds' => array_map(
                static fn (ValidationViolation $v): string => $v->kind->value,
                $violations,
            ),
        ]);
    }

    /**
     * S12: deterministic structured fallback. Emits the SAME JSON shape that
     * the LLM would produce on a successful generation, populated from the
     * verifier flags and the assembled evidence. Renderer (BriefingTemplate)
     * applies the same 3-section layout so the doctor sees identical
     * structure regardless of LLM success/fail.
     *
     * Rules:
     *   - Every CriticalVitalSign / PatientContextLost flag becomes a `today` item.
     *   - Every other flag becomes an `attention` item, tier inherited from
     *     {@see ClaimFlagKind::tier()}.
     *   - key_context is populated from the evidence directly.
     *
     * @return array{
     *   today: list<array{id: string, tier: string, text: string, source_flag_kind: string, source_record_id: int|null}>,
     *   attention: list<array{id: string, tier: string, text: string, source_flag_kind: string, source_record_id: int|null}>,
     *   key_context: array{
     *     active_problems: list<string>,
     *     active_meds: list<string>,
     *     allergies: list<array{name: string, severity: string}>,
     *     last_vitals: array{date: string|null, bp: string|null, trend_summary: string|null}|null,
     *     last_encounter_date: string|null
     *   }
     * }
     */
    public function buildSafeFallbackStructured(VerifiedBundle $bundle): array
    {
        $today = [];
        $attention = [];
        $todayCount = 0;
        $attentionCount = 0;

        foreach ($bundle->flags as $idx => $flag) {
            $tier = $flag->kind->tier();
            $kindShort = $this->shortFlagKind($flag->kind);
            $text = mb_substr($this->normalizeWhitespace($flag->reason), 0, PromptRegistry::TEXT_MAX_LENGTH);
            if ($text === '') {
                continue;
            }
            $item = [
                'id'               => 'fb-' . $idx,
                'tier'             => $tier,
                'text'             => $text,
                'source_flag_kind' => $kindShort,
                'source_record_id' => $flag->recordId,
            ];
            if ($tier === 'critical') {
                if ($todayCount < PromptRegistry::TODAY_MAX_ITEMS) {
                    $today[] = $item;
                    $todayCount++;
                }
            } else {
                if ($attentionCount < PromptRegistry::ATTENTION_MAX_ITEMS) {
                    $attention[] = $item;
                    $attentionCount++;
                }
            }
        }

        $keyContext = [
            'active_problems'     => $this->buildActiveProblems($bundle),
            'active_meds'         => $this->buildActiveMeds($bundle),
            'allergies'           => $this->buildAllergiesContext($bundle),
            'last_vitals'         => $this->buildLastVitals($bundle),
            'last_encounter_date' => $this->buildLastEncounterDate($bundle),
        ];

        return [
            'today'       => $today,
            'attention'   => $attention,
            'key_context' => $keyContext,
        ];
    }

    /**
     * Maps ClaimFlagKind enum cases to the schema's source_flag_kind enum.
     */
    private function shortFlagKind(ClaimFlagKind $kind): string
    {
        return match ($kind) {
            ClaimFlagKind::CriticalVitalSign      => 'CriticalVitalSign',
            ClaimFlagKind::ElevatedVitalSign      => 'ElevatedVitalSign',
            ClaimFlagKind::PastDueReminder        => 'PastDueReminder',
            ClaimFlagKind::MissingReactionDetail  => 'MissingReactionDetail',
            ClaimFlagKind::MissingTemporalData    => 'MissingTemporalData',
            ClaimFlagKind::NoteSourcedClaim       => 'NoteSourcedClaim',
            ClaimFlagKind::NoEncounterBaseline    => 'NoEncounterBaseline',
            ClaimFlagKind::StaleEvidence          => 'StaleEvidence',
            ClaimFlagKind::PatientContextLost     => 'PatientContextLost',
            ClaimFlagKind::HighRiskMedication     => 'HighRiskMedication',
            ClaimFlagKind::DrugAllergyConflict    => 'DrugAllergyConflict',
            ClaimFlagKind::CriticalHyperkalemia   => 'CriticalHyperkalemia',
            ClaimFlagKind::CriticalHypokalemia    => 'CriticalHypokalemia',
            ClaimFlagKind::CriticalHyperglycemia  => 'CriticalHyperglycemia',
            ClaimFlagKind::CriticalHypoglycemia   => 'CriticalHypoglycemia',
            ClaimFlagKind::CriticalINR            => 'CriticalINR',
            ClaimFlagKind::CriticalHyponatremia   => 'CriticalHyponatremia',
            ClaimFlagKind::CriticalHypernatremia  => 'CriticalHypernatremia',
            ClaimFlagKind::CriticalAnemia         => 'CriticalAnemia',
            ClaimFlagKind::CriticalPolycythemia   => 'CriticalPolycythemia',
        };
    }

    /**
     * @return list<string>
     */
    private function buildActiveProblems(VerifiedBundle $bundle): array
    {
        $out = [];
        foreach ($bundle->evidence->problems as $problem) {
            if (count($out) >= PromptRegistry::KEY_CONTEXT_MAX_ENTRIES) {
                break;
            }
            $title = $this->cleanProblemTitle((string) ($problem['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $out[] = mb_substr($title, 0, PromptRegistry::TEXT_MAX_LENGTH);
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function buildActiveMeds(VerifiedBundle $bundle): array
    {
        $out = [];
        foreach ($bundle->evidence->medications as $med) {
            if (count($out) >= PromptRegistry::KEY_CONTEXT_MAX_ENTRIES) {
                break;
            }
            $title = $this->normalizeText((string) ($med['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $dosage = isset($med['dosage']) && is_string($med['dosage'])
                ? $this->normalizeText($med['dosage']) : '';
            $line = $dosage !== '' ? $title . ' ' . $dosage : $title;
            $out[] = mb_substr($line, 0, PromptRegistry::TEXT_MAX_LENGTH);
        }
        return $out;
    }

    /**
     * @return list<array{name: string, severity: string}>
     */
    private function buildAllergiesContext(VerifiedBundle $bundle): array
    {
        $out = [];
        foreach ($bundle->evidence->allergies as $allergy) {
            if (count($out) >= PromptRegistry::KEY_CONTEXT_MAX_ENTRIES) {
                break;
            }
            $name = $this->normalizeText((string) ($allergy['title'] ?? ''));
            if ($name === '') {
                continue;
            }
            $severity = $this->classifyAllergySeverity($allergy);
            $out[] = [
                'name'     => mb_substr($name, 0, PromptRegistry::TEXT_MAX_LENGTH),
                'severity' => $severity,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $allergy
     * @return 'severe'|'moderate'|'mild'|'unknown'
     */
    private function classifyAllergySeverity(array $allergy): string
    {
        $reaction = '';
        if (isset($allergy['reaction_title']) && is_string($allergy['reaction_title'])) {
            $reaction = $allergy['reaction_title'];
        } elseif (isset($allergy['reaction']) && is_string($allergy['reaction'])) {
            $reaction = $allergy['reaction'];
        }
        if ($reaction === '') {
            return 'unknown';
        }
        $r = strtolower($reaction);
        if (str_contains($r, 'anaphyla') || str_contains($r, 'severe')) {
            return 'severe';
        }
        if (str_contains($r, 'moderate') || str_contains($r, 'swelling') || str_contains($r, 'angioedema')) {
            return 'moderate';
        }
        return 'mild';
    }

    /**
     * @return array{date: string|null, bp: string|null, trend_summary: string|null}|null
     */
    private function buildLastVitals(VerifiedBundle $bundle): ?array
    {
        $vitals = $bundle->evidence->vitals;
        if ($vitals === null) {
            return null;
        }
        $bps = isset($vitals['bps']) && is_numeric($vitals['bps']) ? (float) $vitals['bps'] : null;
        $bpd = isset($vitals['bpd']) && is_numeric($vitals['bpd']) ? (float) $vitals['bpd'] : null;
        $bp = null;
        if ($bps !== null && $bpd !== null && $this->isPlausibleBloodPressure($bps, $bpd)) {
            $bp = rtrim(rtrim((string) $bps, '0'), '.') . '/' . rtrim(rtrim((string) $bpd, '0'), '.');
        }
        $date = isset($vitals['date']) && is_string($vitals['date']) && $vitals['date'] !== ''
            ? substr($vitals['date'], 0, 10)
            : null;
        return [
            'date'          => $date,
            'bp'            => $bp,
            'trend_summary' => null,
        ];
    }

    private function buildLastEncounterDate(VerifiedBundle $bundle): ?string
    {
        if (count($bundle->evidence->encounters) === 0) {
            return null;
        }
        $first = $bundle->evidence->encounters[0];
        $date = isset($first['date']) && is_string($first['date']) ? substr($first['date'], 0, 10) : null;
        return $date;
    }

    private function normalizeWhitespace(string $value): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($value));
        return is_string($collapsed) ? $collapsed : trim($value);
    }

    /**
     * Builds a safe deterministic fallback rendering when the LLM output fails validation.
     * Returns plain text synthesised from verifier flags without any LLM output.
     */
    public function buildSafeFallback(VerifiedBundle $bundle): string
    {
        // S18 (UI cleanup): the leading "Pre-visit chart summary (deterministic
        // — LLM output did not pass validation)" disclaimer used to live here.
        // It produced an ugly empty-card-with-disclaimer at the top of the
        // panel. The verification badge in the trust rail (and the trace
        // metadata sent to Langfuse) already communicate fallback status to
        // ops; the doctor doesn't need to see it inline.
        $lines = [];

        if (count($bundle->evidence->reminders) > 0) {
            $lines[] = 'Clinical reminders:';
            $seenReminders = [];
            foreach ($bundle->evidence->reminders as $reminder) {
                $status = strtoupper($this->normalizeText((string) ($reminder['due_status'] ?? 'due')));
                $category = $this->normalizeText((string) ($reminder['category'] ?? 'Reminder'));
                $item = $this->normalizeText((string) ($reminder['item'] ?? ''));
                if ($item === '') {
                    continue;
                }
                $reminderKey = strtolower($status . '|' . $category . '|' . $item);
                if (isset($seenReminders[$reminderKey])) {
                    continue;
                }
                $seenReminders[$reminderKey] = true;
                $lines[] = '• [' . $status . '] ' . $category . ': ' . $item;
            }
            $lines[] = '';
        }

        if (count($bundle->evidence->problems) > 0) {
            $lines[] = 'Active problems:';
            $seenProblems = [];
            foreach ($bundle->evidence->problems as $problem) {
                $title = $this->cleanProblemTitle((string) ($problem['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $problemKey = strtolower($title);
                if (isset($seenProblems[$problemKey])) {
                    continue;
                }
                $seenProblems[$problemKey] = true;
                $diagnosis = isset($problem['diagnosis']) && is_string($problem['diagnosis']) ? $this->normalizeText($problem['diagnosis']) : '';
                $detail = $diagnosis !== '' ? ' (' . $diagnosis . ')' : '';
                // S18 (UI cleanup): "Problem:" prefix dropped — the section
                // header ("Active problems:") already labels the group.
                $lines[] = '• ' . $title . $detail;
            }
            $lines[] = '';
        }

        // S18 (UI cleanup): "Recent vitals:" section removed from the doctor's
        // briefing prose. The numbers themselves were not actionable here —
        // any concerning values (e.g. severe BP) are surfaced via the
        // VerificationLayer's CriticalVitalSign / ElevatedVitalSign claim
        // flags, which drive the "patient questions to ask" card. Vitals
        // remain in the EvidenceBundle for the verifier and trace.

        if (count($bundle->evidence->labs) > 0) {
            $lines[] = 'Recent labs:';
            $seenLabs = [];
            foreach ($bundle->evidence->labs as $lab) {
                $name = $this->normalizeText((string) ($lab['name'] ?? ''));
                $value = $this->normalizeText((string) ($lab['value'] ?? ''));
                $unitsRaw = isset($lab['units']) && is_string($lab['units']) ? $this->normalizeText($lab['units']) : '';
                if ($name === '' || $value === '') {
                    continue;
                }
                $labKey = strtolower($name . '|' . $value . '|' . $unitsRaw);
                if (isset($seenLabs[$labKey])) {
                    continue;
                }
                $seenLabs[$labKey] = true;
                $units = $unitsRaw !== '' ? ' ' . $unitsRaw : '';
                $date = isset($lab['date']) && is_string($lab['date']) && $lab['date'] !== '' ? ' (' . substr($lab['date'], 0, 10) . ')' : '';
                $lines[] = '• Lab: ' . $name . ' ' . $value . $units . $date;
            }
            $lines[] = '';
        }

        $lines[] = 'Medications and allergies:';
        $seenMeds = [];
        foreach ($bundle->evidence->medications as $med) {
            $title = $this->normalizeText((string) ($med['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $dosage = isset($med['dosage']) && is_string($med['dosage']) ? $this->normalizeText($med['dosage']) : '';
            $medKey = strtolower($title . '|' . $dosage);
            if (isset($seenMeds[$medKey])) {
                continue;
            }
            $seenMeds[$medKey] = true;
            if ($med['begdate'] === null && $med['enddate'] === null) {
                $lines[] = '• Medication: ' . $title . ' — current status unknown (no dates recorded).';
            } else {
                $lines[] = '• Medication: ' . $title;
            }
        }

        $seenAllergies = [];
        foreach ($bundle->evidence->allergies as $allergy) {
            $title = $this->normalizeText((string) ($allergy['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $allergyKey = strtolower($title);
            if (isset($seenAllergies[$allergyKey])) {
                continue;
            }
            $seenAllergies[$allergyKey] = true;
            if ($allergy['reaction'] === null && $allergy['reaction_title'] === null) {
                $lines[] = '• Allergy: ' . $title . ' — reaction not documented.';
            } else {
                $lines[] = '• Allergy: ' . $title;
            }
        }
        $lines[] = '';

        // --- Phase 1 sections (rendered only when populated) ---
        // Each block ends with a section-header line ending in `:` so the JS
        // section-deriver renders them as standalone UI cards.

        if ($bundle->evidence->socialHistory !== null) {
            $sh = $bundle->evidence->socialHistory;
            $lines[] = 'Social history:';
            if ($sh['tobacco_status'] !== null) {
                $lines[] = '• Tobacco: ' . $this->normalizeText($sh['tobacco_status']);
            }
            if ($sh['alcohol_status'] !== null) {
                $lines[] = '• Alcohol: ' . $this->normalizeText($sh['alcohol_status']);
            }
            if ($sh['drugs_status'] !== null) {
                $lines[] = '• Recreational drugs: ' . $this->normalizeText($sh['drugs_status']);
            }
            if ($sh['exercise'] !== null) {
                $lines[] = '• Exercise: ' . $this->normalizeText($sh['exercise']);
            }
            if ($sh['occupation'] !== null) {
                $lines[] = '• Occupation: ' . $this->normalizeText($sh['occupation']);
            }
            $lines[] = '';
        }

        if (count($bundle->evidence->immunizations) > 0) {
            $lines[] = 'Immunizations:';
            $seenCvx = [];
            foreach ($bundle->evidence->immunizations as $imm) {
                $cvx = $imm['cvx'] !== null ? 'CVX ' . $imm['cvx'] : 'unspecified';
                $name = $imm['name'] !== '' ? ' (' . $this->normalizeText($imm['name']) . ')' : '';
                $date = $imm['date'] !== null ? ' on ' . substr($imm['date'], 0, 10) : '';
                $key = strtolower($cvx . '|' . $name . '|' . $date);
                if (isset($seenCvx[$key])) {
                    continue;
                }
                $seenCvx[$key] = true;
                $lines[] = '• Immunization: ' . $cvx . $name . $date;
            }
            $lines[] = '';
        }

        if (count($bundle->evidence->familyHistory) > 0) {
            $lines[] = 'Family history:';
            foreach ($bundle->evidence->familyHistory as $fh) {
                $relation = $this->normalizeText($fh['relation']);
                $condition = $this->normalizeText($fh['condition']);
                if ($relation === '' || $condition === '') {
                    continue;
                }
                $lines[] = '• ' . ucfirst($relation) . ': ' . $condition;
            }
            $lines[] = '';
        }

        if (count($bundle->evidence->procedures) > 0) {
            $lines[] = 'Procedure orders:';
            foreach ($bundle->evidence->procedures as $proc) {
                $name = $this->normalizeText($proc['procedure_name']);
                if ($name === '') {
                    continue;
                }
                $ordered = $proc['ordered_date'] !== null ? ' ordered ' . substr($proc['ordered_date'], 0, 10) : '';
                $status  = $proc['result_status'] !== null ? ' [' . $proc['result_status'] . ']' : ' [no report]';
                $lines[] = '• Procedure: ' . $name . $ordered . $status;
            }
            $lines[] = '';
        }

        // S18 (UI cleanup): "Recent encounter:" section removed from the
        // doctor's briefing prose. The encounter date wasn't actionable here
        // — the verifier still consumes encounter data to gate comparison-
        // language claims (NoEncounterBaseline) and the trace metadata
        // includes encounter context for ops/Langfuse.

        // The "Suggested patient questions:" block was previously inlined here.
        // Removed (2026-05-02): the verifier emits the same questions as JSON
        // for the dedicated `cp-patient-questions-card`. Inlining them in the
        // briefing prose produced a duplicate section in the UI ("Suggested
        // Patient Questions" alongside "Patient Questions to Ask"). Single source
        // of truth is now `VerifiedBundle::suggestedPatientQuestions()` →
        // `data.suggested_patient_questions` → the dedicated card.

        return implode("\n", $lines);
    }

    private function cleanProblemTitle(string $title): string
    {
        $normalized = $this->normalizeText($title);
        if ($normalized === '') {
            return '';
        }

        $withoutCoding = preg_replace('/\s*\((?:SNOMED|ICD-10|ICD10|LOINC):[^)]+\)/i', '', $normalized);
        if (!is_string($withoutCoding)) {
            return $normalized;
        }

        $withoutSemanticSuffix = preg_replace('/\s*\((?:finding|disorder|situation|symptom|observable entity)\)$/i', '', $withoutCoding);
        if (!is_string($withoutSemanticSuffix)) {
            return $this->normalizeText($withoutCoding);
        }

        return $this->normalizeText($withoutSemanticSuffix);
    }

    private function normalizeText(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $collapsed = preg_replace('/\s+/', ' ', $value);
        return is_string($collapsed) ? trim($collapsed) : $value;
    }

    private function isPlausibleBloodPressure(float $systolic, float $diastolic): bool
    {
        return $systolic >= 60.0 && $systolic <= 260.0 && $diastolic >= 30.0 && $diastolic <= 160.0;
    }

    private function isPlausiblePulse(float $pulse): bool
    {
        return $pulse >= 20.0 && $pulse <= 220.0;
    }

    private function isPlausibleTemperatureF(float $temperature): bool
    {
        return $temperature >= 89.0 && $temperature <= 110.0;
    }

    private function isPlausibleWeight(float $weight): bool
    {
        return $weight >= 1.0 && $weight <= 1000.0;
    }

    private function isPlausibleBmi(float $bmi): bool
    {
        return $bmi >= 5.0 && $bmi <= 100.0;
    }
}
