# FHIR Hybrid Plan — Autonomous Handoff for Tomorrow's Agent

**You are tomorrow's agent.** Read this entire document before doing anything. Do not stop to ask the user clarifying questions about scope, sandbox choice, or library preference — those are decided below. Only check in with the user at the four named DoD checkpoints.

**Status as of:** 2026-05-01 EOB
**Last commit on branch `feature/clinical-copilot-mvp-clean`:** check `git log -1`
**Deployed to:** Railway (`openemr-app-production.up.railway.app`)
**Tonight's last work:** closed loop shipped, reminder humanization fix in progress.

---

## Hard-locked decisions you MUST NOT relitigate

These were debated and decided before you started. Treat as constants.

| Question | Locked answer | Reason |
|---|---|---|
| **Multi-tenancy?** | **Single-tenant v1.** Document the limit. | Multi-tenant adds work across tracks for v1 with no sales benefit. Defer to v2. |
| **First external EHR sandbox?** | **SMART Health IT** (`https://launch.smarthealthit.org`). | Free, no paperwork, FHIR R4, US Core compliant. Epic App Orchard requires registration paperwork — start that as a paper track in parallel but do NOT block engineering on it. |
| **FHIR client library?** | **Roll-your-own** with Guzzle + existing `OpenEMR\FHIR\R4` model classes. | No PHP FHIR client library has a healthy long-term maintenance trajectory. Existing OpenEMR FHIR model classes already cover the resources. Guzzle is in vendor. |
| **Session storage on Railway?** | **Defer Redis to a separate P1 task** (already in `TaskQueue.md`). Run on ephemeral `/tmp` for now. | Out of FHIR plan scope. Surfaces as a separate redeploy-session-loss bug. |
| **FHIR write paths?** | **Stay 100% SQL for v1.** Document in capability matrix. | OpenEMR upstream's `FhirServiceBaseEmptyTrait` empty-stubs the write methods for our 4 chart-write resources. Building those is substantial upstream contribution work. Out of v1 scope. |
| **Bundle transactions?** | **Out of scope for v1.** | Not in OpenEMR upstream. Won't ship. |
| **R4 vs R5?** | **R4 only.** | R5 not required by ONC. R4 is the certification bar. Don't future-proof. |

If a sub-decision arises that isn't covered above, **default to the simplest, most reversible option.** Document the choice in your output spec. Do not page the user.

---

## Reality grounded in the codebase (verified)

Do NOT trust earlier hand-wavy claims. Verified facts:

1. **OpenEMR has comprehensive FHIR R4 READ endpoints** at `/apis/default/fhir/*` (876-line route map at `apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php`). Reads cover Patient, Condition, AllergyIntolerance, Observation, Encounter, MedicationRequest, Immunization, DocumentReference, etc.

2. **FHIR WRITE endpoints exist for ONLY 6 resources:** Patient, Practitioner, Organization, MedicationDispense, QuestionnaireResponseForm, Person. Our 4 chart-write resources (Condition, AllergyIntolerance, MedicationRequest, Observation) have **empty stub** `insertOpenEMRRecord()` methods in `src/Services/FHIR/Traits/FhirServiceBaseEmptyTrait.php` lines 42-50. Verified.

3. **Lossy FHIR mappings exist.** `FhirAllergyIntoleranceService.php:138-152` collapses 8 OpenEMR severity values → 3 FHIR criticality values. Bundle-hash parity tests would pass while clinical recommendations silently drift.

4. **Clinical reminders have NO FHIR mapping.** `library/clinical_rules.php` (~3500 lines, drives the patient-question section) has no equivalent FHIR resource. Briefing quality on the FHIR path **will degrade** without a separate `RemindersSourceInterface`.

5. **Direct-instantiation call sites for `EvidenceAssembler`:** verified at `interface/patient_file/summary/clinical_copilot_ajax.php:165, 383`, `src/ClinicalCoPilot/Controller/CoPilotRestController.php:85`, `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php:105`. Refactor must be 2-phase under feature flag — NOT a one-shot.

6. **OpenEMR is a SMART Authorization Server, not a client.** `src/RestControllers/SMART/SMARTAuthorizationController.php` confirms. We must build the client side from scratch.

---

## The honest v1 deliverable

> **Co-Pilot reads can come from FHIR for 4 resources (Patient, Condition, AllergyIntolerance, Observation) against the SMART Health IT sandbox; writes still SQL; clinical reminders still OpenEMR-only.**

That's it. NOT "hybrid for everything." NOT "cross-EHR write-back." NOT 7 resources. NOT R5.

This is the scope. Ship this when DoD is met for every track in the dependency graph below — not on a calendar date.

If the user asks "can it work with my Epic?" — the honest answer is: "Read-only via SMART-on-FHIR launch, for 4 USCDI core resources, in v1. Write-back via FHIR is v2."

---

## Dependency graph — what must be true before what

The graph is what matters, not durations. Each track ships when its prerequisites are true AND its DoD criteria pass — not when a calendar says so.

```
Track 8 (test infra)  ──────────────┐
                                    │
Track 7 #1 (token budget guard) ────┤
                                    ▼
Track 1 (read interface refactor — 2-phase under feature flag)
                                    │
                  ┌─────────────────┼──────────────────┐
                  ▼                 ▼                  ▼
            Track 6              Track 3            Track 7 #2-#7
        (Phase 1 evidence    (SMART client —    (verifier refactor,
         types)              build from         consent gates,
                             scratch; OpenEMR   schema bump)
                             is SMART AS, not
                             client)
                                    │
                                    ▼
                              Track 2 (FHIR adapter — 4 resources only)
                                    │
                                    ▼
                              Track 5 (hybrid orchestrator)
                                    │
                                    ▼
                       External-EHR readiness gate

Track 4 (writes): STAY 100% SQL FOR V1.
```

**Sequencing rules (enforce these, not deadlines):**

- Track 8 + Track 7 #1 must be true before Track 1.
- Track 1 must be true before Track 6, Track 3, Track 7 #2-#7.
- Track 3 must be true before Track 2 (Track 2 needs auth tokens; without SMART launch, Track 2 is dead work).
- Track 2 must be true before Track 5.
- Track 5 + external-EHR readiness gate must both be true before declaring v1 read-side done.
- Track 4 (FHIR writes) is explicitly out of v1 — don't even start it.

---

## What you do this morning — autonomously

### Step 0 — Read context, no checkin needed

1. This file
2. `docs/TaskQueue.md` deferred section
3. `docs/superpowers/specs/2026-05-01-tomorrow-planning-input.md`
4. `ARCHITECTURE.md` (recent updates committed `e6e251ce6`)

### Step 1 — Dispatch 4 spec subagents in PARALLEL (do NOT serialize them)

Use **Opus 4.7** model for all four. Each writes a spec doc to `docs/superpowers/specs/2026-05-02-*.md`. Do not implement code — only specs.

**Subagent A — Capability matrix + risk register:**
- Output 1: `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — table of every clinical surface (read + write), columns: SQL today / FHIR R4 endpoint exists / Co-Pilot uses it / v1 deliverable / v2 deferred. End with a one-paragraph "what we promise" + "what we don't."
- Output 2: `docs/COPILOT_FHIR_RISK_REGISTER.md` — 5+ risks with mitigation, owner placeholders, status (open/mitigated/accepted).

**Subagent B — Track 1 (read interface refactor) detailed spec:**
- Output: `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md`
- Two-phase design: legacy `EvidenceAssembler` IMPLEMENTS `EvidenceSourceInterface` first (no constructor change); then a separate phase swaps call sites. Feature flag `COPILOT_EVIDENCE_SOURCE=sql|fhir|auto`.
- Telemetry additions (`openemr.copilot.evidence_source` span attribute).
- Parity test rig design (dual-adapter against same OpenEMR instance, NOT HAPI — HAPI is a smoke test, not parity).
- Field-level parity with `KNOWN_FHIR_LOSSY_FIELDS` registry (CI fails if a new lossy field added without registry entry).
- DoD per the template below.

**Subagent C — Track 3 (SMART client) detailed spec:**
- Output: `docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md`
- Acknowledge OpenEMR is a SMART AS, not client. Build client from scratch.
- Epic App Orchard registration is paperwork that runs in parallel as a separate paper track. Engineering does NOT block on it — engineering uses SMART Health IT sandbox.
- Token refresh + 401 retry + silent re-auth + user-modal fallback design.
- DoD per template.

**Subagent D — Track 7 #1 (token budget guard) detailed spec:**
- Output: `docs/superpowers/specs/2026-05-02-track7-token-budget.md`
- Hard cap on chart block (8000 tokens default, env-configurable).
- Per-evidence-type allocator with deterministic compression (e.g., immunizations: latest-of-each-CVX + summarize old; family hx: structured columns only, never longtext).
- Test fixture: 75-year-old multi-comorbid synthetic patient.
- HARD prerequisite for Phase 1 evidence types — block their merge until this lands.
- DoD per template.

### Step 2 — While subagents run, you commit small wins

These don't need user input — just do them:

1. **Apply the existing reminder humanization fix** (shipped tonight as commit `<check git log>`) to `ARCHITECTURE.md` under the "Evidence pipeline" section as a footnote about defensive label fallback. Single-line addition.
2. **Add a section to `ARCHITECTURE.md`** titled "FHIR strategy (v1 read-only, v2 write-back)" that summarizes the v1 deliverable above. Keep it short — single section, no calendar promises.

Commit message: `docs(architecture): document v1 FHIR strategy + reminder fallback note`

### Step 3 — Validate spec subagent outputs

When all 4 spec agents return:
1. `git log --oneline -10` confirms 4 new spec docs committed
2. Read each spec yourself; sanity-check: does it follow the DoD template? Does it acknowledge the locked decisions above?
3. If a spec violates a locked decision (e.g., proposes multi-tenant from day 1), reject and re-dispatch with explicit constraint reminder.

### Step 4 — Write a Track 1 implementation prompt

Take Subagent B's Track 1 spec. Distill it into a single self-contained implementation prompt for a fresh Sonnet 4.6 (or Opus 4.7) coding subagent. Format matches the W2/W3a/W3b/W4 prompts you'll find in conversation history (search for "W2 Voice Persistence" template style).

The prompt is the artifact. Save to `docs/superpowers/plans/2026-05-02-track1-implementation-prompt.md`.

### Step 5 — CHECK IN WITH USER #1 (Definition of Done #1)

Surface to user:
> "Track 1 implementation prompt is ready at `docs/superpowers/plans/2026-05-02-track1-implementation-prompt.md`. Definition of Done for the Track 1 implementation: [paste DoD here]. Approve to dispatch implementation subagent, OR push back on the DoD."

Wait. Do not implement until user responds.

---

## Definition of Done — applied to every track

Every track is done when ALL of:

1. ✅ Code merged to master, behind off-by-default feature flag
2. ✅ Unit + integration + parity tests green; coverage delta ≥ 0
3. ✅ Field-level parity tests where the track touches read/write paths (with `KNOWN_FHIR_LOSSY_FIELDS` registry entries for any lossy mapping)
4. ✅ Telemetry — Langfuse spans + OTel traces emitting for new code paths
5. ✅ Documentation — `ARCHITECTURE.md` + `COVERAGE_MATRIX.md` updated
6. ✅ Smoke-tested on Railway with screenshot or video evidence
7. ✅ Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`
8. ✅ Code review (1 approval; 2 for safety-critical files: `VerificationLayer`, `PostVisitChartWriter`, `EvidenceSourceInterface`)
9. ✅ Rollback validated by flipping the feature flag off
10. ✅ Risk-register entry closed or carried with explicit status

**You only ask the user about Definition of Done at the 4 checkpoints listed below. Everything else, decide and proceed.**

---

## The 4 checkpoints where you DO check in with the user

1. **After Step 4** — user approves the Track 1 implementation prompt + its DoD before dispatch. **The first coding starts only with explicit approval.**
2. **After Track 1 implementation lands** — user approves DoD met before Track 1 is closed.
3. **After Tracks 2 + 3 + 5 land (FHIR adapter + SMART client + orchestrator)** — user approves the external-EHR readiness gate criteria before declaring v1 read-side done.
4. **Before any v2 scope expansion** — user approves before you start FHIR write-back work or evidence-type Phase 2.

**Anywhere else, decide and proceed.** Document your decisions in commit messages and relevant specs.

---

## What NOT to do (autonomy guardrails)

- ❌ Do not page the user about library choice, sandbox choice, multi-tenancy, R4 vs R5, write-vs-read scope. **Locked above.**
- ❌ Do not implement code in Step 1-3. Spec writing only.
- ❌ Do not skip the parity test rig. Every adapter that touches the read path needs dual-adapter parity.
- ❌ Do not trust HAPI sandbox parity as cross-vendor signal — it's a smoke test only.
- ❌ Do not ship Phase 1 evidence types before Track 7 #1 (token budget) lands — they are coupled.
- ❌ Do not promise FHIR writes in v1 sales conversations. The capability matrix is your truth source.
- ❌ Do not let Track 2 (FHIR adapter) ship before Track 3 (SMART client) — Track 2 needs auth tokens to function.
- ❌ Do not let two parallel tracks both edit `VerificationLayer.php` or `EvidenceAssembler.php`. Sequence them.

---

## Cross-references for context (read these to ground yourself, do not edit them)

- `docs/superpowers/specs/2026-05-01-tomorrow-planning-input.md` — 5 background research outputs (LLM-judge, schema drift, latency, audit, alerts)
- `docs/LANGFUSE_GUIDE.md` — current observability inventory
- `docs/COPILOT_PROPOSAL_SCHEMA.md` — closed-loop schema (will need v2.0.0 bump for new evidence types in Phase 2)
- `docs/TaskQueue.md` — deferred items
- `docs/RAILWAY_DEPLOY_TONIGHT.md` — what shipped tonight
- Tonight's commits: search `git log --oneline 0a59eecbf..HEAD`

---

## END OF HANDOFF

You have everything. Do not wait for clarification. Make decisions, document them, surface only at the 4 named checkpoints. Be efficient. Be honest. The user trusts you.
