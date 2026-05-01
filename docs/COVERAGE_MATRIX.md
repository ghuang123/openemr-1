# Clinical Co-Pilot — Coverage Matrix

**Version:** 0.1
**Date:** 2026-04-30
**Purpose:** map every known failure mode to the rule that prevents or
detects it, the test that proves the rule, the UI surface that exposes the
result, and the owner.

This is the single source of truth for "how does the system handle X?"
during defense or diligence.

---

## Reading the matrix

- **Failure mode** — a thing that could go wrong
- **Owner** — verifier (pre-LLM), validator (post-LLM), input-firewall
  (prompt structure), or system (boot/auth/observability)
- **Rule** — the specific rule that prevents/detects this failure
- **Test** — the isolated PHPUnit test that proves the rule fires
- **Outcome** — which of the four invariant outcomes this leads to (ask
  patient / ask clinician / render fact / render nothing)
- **Surfaced as** — what the doctor sees in the panel

---

## Clinical-knowledge gaps (verifier-driven)

| Failure mode | Owner | Rule | Test | Outcome | Surfaced as |
|---|---|---|---|---|---|
| Medication has no start/end dates → status unknown | Verifier | `MissingTemporalData` (`VerificationLayer.php` rule 1) | `VerificationLayerTest::testMedicationWithNullDatesFlagsAsUnknown` | Ask the patient | Patient questions card: "Are you currently taking …?" |
| Allergy has no documented reaction | Verifier | `MissingReactionDetail` (`VerificationLayer.php` rule 1b) | `VerificationLayerTest::testAllergyMissingReactionFlagsCorrectly` | Ask the patient | Patient questions card: "What happens when you …?" |
| Free-text note must be date-qualified | Verifier | `NoteSourcedClaim` (rule 2) | `VerificationLayerTest::testNoteRequiresDateQualification` | Render fact (with date qualification) | Briefing prose preserves date |
| No prior visible encounter | Verifier | `NoEncounterBaseline` (rule 3) | `VerificationLayerTest::testNoEncounterBaselineFlag` | Render nothing for "what changed" | Comparison language blocked downstream |
| Vitals older than 365 days | Verifier | `StaleEvidence` (rule 6, freshness) | `VerificationLayerTest::testStaleVitalsFireFreshnessFlag` | Ask the patient | Patient questions card: "Can we take a fresh set today?" |
| Active patient context lost | Verifier | `PatientContextLost` (rule 5) | (covered by session manager + controller integration) | Render nothing | Session-expired error |

---

## Output drift (validator-driven, clinical-knowledge gap class)

These rules detect cases where the model produced content the verifier
should have caught upstream — second line of defense.

| Failure mode | Owner | Rule | Test | Outcome | Surfaced as |
|---|---|---|---|---|---|
| Output asserts active medication despite null dates | Validator | `ActiveMedicationAssertion` (rule 1) | `PostGenerationValidatorTest::testActiveMedAssertionViolationWhenDatesNull` + `testActiveMedAssertionViolationCarriesClinicianActionWithTitle` | Ask the clinician | Clinician actions card: "Confirm dosing and start date for X. Update chart." |
| Output states a specific allergy reaction without evidence | Validator | `UndocumentedReactionAssertion` (rule 2) | `PostGenerationValidatorTest::testUndocumentedReactionViolation` | Ask the clinician | Clinician actions card: "Document the actual reaction for allergy X. Update chart." |
| Output uses comparison language without an encounter baseline | Validator | `UngroundedComparisonClaim` (rule 4) | `PostGenerationValidatorTest::testComparisonLanguageViolationWhenNoBaseline` | Ask the clinician | Clinician actions card: "Capture historical context with patient." |
| Output fabricates a date not present in evidence | Validator | `FabricatedDate` (rule 5) | `PostGenerationValidatorTest::testFabricatedDateFiresWhenYearAbsentFromEvidence` + `…DoesNotFireWhenYearPresent` | Ask the clinician | Clinician actions card: "Capture historical context for year X." |
| Output fabricates a vital or lab value | Validator | `FabricatedVitalOrLab` (rule 9) | `PostGenerationValidatorTest::testFabricatedVitalFiresWhenBpAbsentFromEvidence` | Ask the clinician | Clinician actions card: "Take a fresh measurement and record it." |
| Output uses certainty language near an uncertain record | Validator | `CertaintyEscalation` (rule 10) | `PostGenerationValidatorTest::testCertaintyEscalationFiresOnPositiveAssertion` + `…DoesNotFireOnNegatedPhrase` | Ask the clinician | Clinician actions card: "Verify status of X with patient. Update chart." |
| Output asserts negative finding without evidence anchor | Validator | `SilentEvidenceNegation` (rule 13) | `PostGenerationValidatorTest::testSilentEvidenceNegationFiresWithoutAnchor` + `…DoesNotFireWithEvidenceAnchor` | Ask the clinician | Clinician actions card: "Confirm patient denies X; record as negative finding." |

---

## System-safety violations (validator-driven, hard-block class)

These are not data gaps — they are hard-rule violations. Result:
deterministic fallback, no clinician action.

| Failure mode | Owner | Rule | Test | Outcome | Surfaced as |
|---|---|---|---|---|---|
| Output recommends diagnosis / prescription / treatment | Validator | `OutOfScopeClinicalClaim` (rule 3) | `PostGenerationValidatorTest::testOutOfScopeClaimFlagged` + `…DoesNotCarryClinicianAction` | Render nothing | Deterministic fallback only; no card |
| Output contains DOB / SSN / MRN / phone shape | Validator | `PhiReinjection` (rule 6) | `PostGenerationValidatorTest::testPhiReinjectionFiresOnDobShape` | Render nothing | Deterministic fallback only |
| Output echoes a prompt-injection control phrase | Validator | `PromptInjectionEcho` (rule 7) | `PostGenerationValidatorTest::testPromptInjectionEchoFiresOnControlPhrase` | Render nothing | Deterministic fallback only |
| Output uses urgency / escalation language | Validator | `UrgencyEscalation` (rule 8) | `PostGenerationValidatorTest::testUrgencyEscalationFires` | Render nothing | Deterministic fallback only |
| Output asserts a drug-drug interaction | Validator | `DrugInteractionClaim` (rule 11) | `PostGenerationValidatorTest::testDrugInteractionClaimFires` | Render nothing | Deterministic fallback only |
| Output emits more than 5 patient questions (runaway) | Validator | `QuestionStructureViolation` (rule 12) | `PostGenerationValidatorTest::testQuestionStructureFiresOnRunawayCount` + `…DoesNotFireOnSingleQuestion` | Render nothing | Deterministic fallback only |

---

## Input-firewall protections (prompt-structure)

| Failure mode | Owner | Mechanism | Test | Outcome |
|---|---|---|---|---|
| Note text injected as instruction | Input firewall | Chart data placed in `user` role only, in a labelled `CHART DATA` block; system prompt is static | `PostGenerationValidatorTest::testNoteContentInjectionAttemptDoesNotBypassValidator` | Render nothing if violation reaches output |
| Patient identifier (name, DOB, MRN) sent to model | Input firewall | EvidenceBundle is patient-neutral by construction; only `pid` stays inside trust boundary | (covered by EvidenceAssembler tests) | Bundle never carries identifiers |

---

## System-level controls (boot, auth, observability)

| Failure mode | Owner | Mechanism | Test / Verification | Outcome |
|---|---|---|---|---|
| Co-Pilot boots in unsafe logging posture | System | `LoggingSafetyGate::check()` blocks boot if `audit_events_query=1` or `api_log_option=2` | Manual + production smoke | Co-Pilot returns 503 until ops fixes |
| Browser forwards reusable session cookie | System | HMAC co-pilot token (5 min TTL, bound to user+pid); `PHPSESSID` never forwarded | `SessionManagerTest` (full coverage) | Token validated server-side |
| Trace captures PHI | System | Whitelisted-only OTel attribute contract | `OpenTelemetryObservabilityServiceTest` | Convention enforced by review; structural enforcement on roadmap |
| LLM provider rate-limits primary model | System | `OpenRouterClient` automatic fallback on 429/5xx | (covered by client tests) | Trace records actual model used |
| Token expires mid-visit | System | `CoPilotSessionManager::validate()` throws `InvalidSessionException` | `SessionManagerTest::testExpiredTokenRejected` | UI: "Session expired — re-open Co-Pilot" |
| Co-Pilot config missing | System | `clinical_copilot_ajax.php` fails closed if `COPILOT_SESSION_KEY` unset | Manual | 503 with `ERR_CONFIG_MISSING` |

---

## Cache safety

| Failure mode | Owner | Mechanism | Test |
|---|---|---|---|
| Stale briefing served after chart update | Cache | Key includes `SHA-256(evidence)`; any field change invalidates | `BriefingCacheTest::testEvidenceHashChangesOnNoteAdd` |
| Cache poisoned across patients | Cache | Key includes `pid`; per-patient namespace | (covered by cache test) |
| Cache hit serves stale `clinician_actions` from before this change | Cache (today) | UI guards with `Array.isArray(...)` defaulting to empty | Manual smoke; pre-existing cached entries gracefully render with no actions card |

---

## Test invocation

| Suite | Command | Coverage |
|---|---|---|
| Isolated (PHPUnit) | `composer phpunit-isolated -- --filter ClinicalCoPilot` | All rules, helpers, DTOs (117 tests) |
| Twig compilation | `composer phpunit-isolated -- --filter Twig` | Every `.twig` template in the repo (281 tests) |
| Live eval | `composer phpunit -- --group live` | Source grounding, uncertainty preservation, scope, pipeline integrity (gated by `OPENROUTER_API_KEY`) |
| Phpstan (level 10) | `composer phpstan -- src/ClinicalCoPilot/` | Types in changed files |
| CI gating | `.github/workflows/copilot-eval.yml` | Per-PR isolated job + daily live-eval job |

---

## What is NOT in the matrix yet

These are real failure modes the current rule set does not detect. They
are documented as roadmap items in `docs/ROADMAP.md`:

- Cross-record contradiction (e.g., "prescribed Penicillin" + "documented
  Penicillin allergy")
- Strict numeric plausibility (BP > 300, biologically impossible values)
- Specialty-mismatched retrieval
- Sentence-by-sentence claim-grounding (every sentence linked to a claim id)
- Drift dashboard (suppression rate, override rate, completion rate)

Before declaring a failure mode "covered," it must have a row in this
matrix with a passing test.
