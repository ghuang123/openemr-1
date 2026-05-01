# FHIR Hybrid Plan — Handoff for Tomorrow's Agent

**Status as of:** 2026-05-01 EOB
**Last commit on branch `feature/clinical-copilot-mvp-clean`:** `e1db1732c`
**Deployed to:** Railway (`openemr-app-production.up.railway.app`)

---

## Tonight's accomplishment (the closed loop ships)

- Voice transcript persistence + post-visit summary agent + doctor review UI + chart write through OpenEMR services + encrypted audit log via real upstream `CryptoGen` + Langfuse Sessions wiring + edit-delta scoring + 110 PHPUnit tests / 213 assertions all green
- 38 commits on the branch
- 4 new DB tables on Railway: `copilot_session`, `copilot_transcript_event`, `copilot_proposal_review`, `copilot_chart_audit`
- Doctor sees: panel works, post-visit review section appears after recording, accept/edit/reject flows, "Saved to chart" status

---

## What's NOT done (for tomorrow's planning)

The FHIR hybrid architecture. Below is what we've researched and what tomorrow's agent should do.

---

## The strategic question, in plain English

**Today:** Co-Pilot reads chart data via direct SQL (fast, internal-only). Writes via OpenEMR's internal service classes (also internal-only). This is great for the local OpenEMR install but useless for selling to clinics running Epic, Cerner, or any other EHR.

**The goal:** make the Co-Pilot **launchable from any FHIR-capable EHR** as a SMART-on-FHIR app — read the patient's chart via FHIR endpoints, generate a briefing, eventually write back via FHIR.

**The honest reality discovered today (Opus critique findings):**

1. **OpenEMR upstream already has comprehensive FHIR R4 READ endpoints** at `/apis/default/fhir/*`. We just don't use them — `EvidenceAssembler` self-documents as a "Decision 3 deviation" from FHIR-first design.

2. **OpenEMR upstream has FHIR WRITE endpoints for ONLY 6 resources:** Patient, Practitioner, Organization, MedicationDispense, QuestionnaireResponseForm, Person. **The 4 resources our Co-Pilot writes (Condition, AllergyIntolerance, MedicationRequest, Observation) have empty stub `insertOpenEMRRecord()` methods** in `src/Services/FHIR/Traits/FhirServiceBaseEmptyTrait.php` lines 42-50. Verified.

3. **My earlier plan claim "internal services stay as engine, FHIR routes call them later"** was naive. The FHIR write routes don't exist AND would require building all the `parseFhirResource` + `insertOpenEMRRecord` plumbing per resource. **6-8 weeks of new work, not a "later — small lift."**

4. **Lossy FHIR mappings already exist.** `FhirAllergyIntoleranceService.php:138-152` collapses 8 OpenEMR severity values to 3 FHIR criticality values. Bundle-hash parity tests would pass; clinical recommendations would silently drift.

5. **Clinical reminders (the rules engine output) have NO FHIR mapping.** OpenEMR's `test_rules_clinic()` (~3500 lines, drives the patient-question section) has no FHIR equivalent. Briefing quality degrades materially on the FHIR path.

6. **Tests directly instantiate `EvidenceAssembler` in 3+ places** — `clinical_copilot_ajax.php:165, 383`, `CoPilotRestController.php:85`, `PostVisitSummaryAgentTest.php:105`. The "1-week pure refactor" claim was wrong; refactor must be 2-phase under feature flag.

---

## Honest 90-day deliverable (what to actually promise)

> **Co-Pilot reads can come from FHIR for 4 resources (Patient, Condition, AllergyIntolerance, Observation) against 1 external sandbox; writes still SQL; clinical reminders still OpenEMR-only.**

NOT "hybrid for everything." NOT "cross-EHR write-back." Be honest in sales conversations.

---

## The 5 risks tomorrow's agent should track

| # | Risk | Mitigation |
|---|---|---|
| 1 | "Internal services as canonical write engine" is fictional for our 4 resources | Drop FHIR-write claim from v1 roadmap; explicit capability matrix saying so |
| 2 | OpenEMR FHIR mappers lossy; parity tests pass while output silently drifts | Field-level parity with explicit `KNOWN_FHIR_LOSSY_FIELDS` registry; CI fails on new lossy fields |
| 3 | Cache hit rate collapses to ~0% in dual-source mode (different bundle shapes hash differently) | Canonicalize bundle shape BEFORE hashing; deploy-day cache flush procedure |
| 4 | SMART client integration is 4-6 weeks not 2-3; needs Epic App Orchard paperwork | Start app registration paperwork on day 1 in parallel with code |
| 5 | Track 1 refactor breaks 3+ direct-instantiation call sites; legacy `interface/` has no DI container | Two-phase refactor under feature flag; legacy class implements interface BEFORE constructor change |

---

## The 8-track plan (revised after Opus critique)

```
Track 8 (test infra)  ──────────────┐
                                    │
Track 7 #1 (token budget guard) ────┤
                                    ▼
Track 1 (read interface refactor — 2 phases under feature flag)
                                    │
                  ┌─────────────────┼──────────────────┐
                  ▼                 ▼                  ▼
            Track 6              Track 3            Track 7 #2-#7
        (Phase 1 evidence    (SMART client —    (verifier refactor,
         types: immun.+      4-6 weeks, NOT     PHI consent gate,
         surgical+gaps)      2-3; needs Epic    schema bump, etc)
                             paperwork day 1)
                                    │
                                    ▼
                              Track 2 (FHIR adapter — 4 resources only:
                                       Patient, Condition,
                                       AllergyIntolerance, Observation.
                                       Defer DocumentReference,
                                       MedicationRequest, Encounter to v1.1)
                                    │
                                    ▼
                              Track 5 (hybrid orchestrator)
                                    │
                                    ▼
                       External-EHR readiness gate
                       (1 sandbox, 4 resources, end-to-end)

Track 4 (writes): STAY 100% SQL FOR V1. Don't touch FHIR write path.
                  Document as v2 item with separate dedicated owner.
```

**Critical path:** Track 8 → Track 1 → Track 3 → Track 2 → Track 5 → readiness gate.
**Realistic timeline:** 14-19 weeks, NOT 12.

---

## Definition of Done — applies to every track

A track is done when ALL of:

1. Code merged to master, behind off-by-default feature flag
2. Unit + integration + parity tests green; coverage delta ≥ 0
3. Field-level parity tests where the track touches read/write paths
4. Telemetry (Langfuse spans + OTel traces) emitting for new code paths
5. Documentation updated (`ARCHITECTURE.md`, `COVERAGE_MATRIX.md`)
6. Smoke-tested on Railway with screenshot/video evidence
7. Performance benchmark recorded (p50 + p95 latency before/after)
8. Code review (1 approval; 2 for safety-critical files: `VerificationLayer`, `PostVisitChartWriter`)
9. Rollback validated by flipping the feature flag off
10. Risk-register entry closed or carried with explicit status

---

## Top 5 things missing from the plan that MUST be added

1. **Explicit "writes stay SQL for v1" line** in the v1 plan, plus a public capability matrix that says so
2. **External EHR readiness acceptance gate** — Patient + Conditions + AllergyIntolerance + Observations working end-to-end against ONE external sandbox (Epic OR SMART Health IT) before declaring Track 2 done
3. **Canonicalization layer + bundle-hash migration plan** with deploy-day cache flush procedure
4. **FHIR adapter observability spec** — define span names, attributes, error events BEFORE Track 2 starts
5. **Multi-tenancy decision** — single-tenant v1 (documented limit) OR multi-tenant from day 1 with per-site FHIR endpoint config and token store

---

## What the agent should do tomorrow morning

### First (no code, ~30 min)

1. Read this doc + `docs/superpowers/specs/2026-05-01-tomorrow-planning-input.md` (5 background research outputs)
2. Read `docs/TaskQueue.md` for the broader closed-loop status
3. Read the FHIR research finding section in `ARCHITECTURE.md` (commit `e6e251ce6`) — wait, NOT YET ADDED — this is a doc gap to fix tomorrow

### Then dispatch in parallel (Opus 4.7 for the substantive work)

**Subagent A — Capability Matrix v1 + Risk Register**
Outputs:
- `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` listing every clinical surface (read + write) with: SQL today / FHIR R4 endpoint exists / Co-Pilot uses it / v1 deliverable / v2 deferred
- `docs/COPILOT_FHIR_RISK_REGISTER.md` with the 5 risks above + 5+ more identified, with mitigations and owners

**Subagent B — Track 1 detailed spec (the read refactor)**
Outputs `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` covering:
- Two-phase refactor design (legacy `EvidenceAssembler` implements `EvidenceSourceInterface` first, no constructor change; THEN switch call sites)
- Feature flag plumbing (`COPILOT_EVIDENCE_SOURCE=sql|fhir|auto`)
- Telemetry additions (`openemr.copilot.evidence_source` span attribute, categorical)
- Parity test rig design (dual-adapter against same OpenEMR instance)
- Definition of Done per the template above

**Subagent C — Track 3 detailed spec (SMART client)**
Outputs `docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md` covering:
- The fact that OpenEMR is a SMART Authorization Server, NOT a client
- We must build the client side from scratch
- Realistic 4-6 weeks including Epic App Orchard paperwork (start day 1)
- Token refresh + 401 retry resilience
- SMART Health IT sandbox as primary test target
- Definition of Done per the template above

**Subagent D — Track 7 #1 detailed spec (token budget guard)**
Outputs `docs/superpowers/specs/2026-05-02-track7-token-budget.md` covering:
- Hard cap on chart block size (e.g., 8000 tokens)
- Per-evidence-type token allocator with deterministic compression strategies
- Tested against a synthetic 75-year-old multi-comorbid patient
- This is a HARD prerequisite for any new evidence types (Phase 1)
- Definition of Done per the template above

### After all 4 specs return

Agent commits the specs, updates `docs/TaskQueue.md` deferred section to reflect the new track structure, and posts a final summary identifying the next actionable Track 1 implementation prompt for execution.

**Do NOT implement code in any of these specs.** Tomorrow morning is purely planning + spec writing.

---

## What we have agreed on (cross-reference for the agent)

- **B + i** — wait for FHIR research before evidence-type implementation; gitignore restored upstream files (latter still pending)
- **Phase 1 evidence types** (immunizations + surgical history + care_gaps) — DEFERRED until Track 1 + Track 7 #1 ship
- **Phase 2/3 evidence types** (social, family, mental health, ADLs) — DEFERRED indefinitely; need 42 CFR Part 2 consent gate, third-party PHI redaction, Proposal.category schema bump
- **HMAC TTL** — bumped 5min→15min (commit `dc0a2ee4a`), env-configurable via `COPILOT_SESSION_TTL_SECONDS`
- **Real CryptoGen** — swapped from W6 minimal stub to upstream's full version (commit `dc0a2ee4a`)
- **Langfuse Sessions** — wired via `langfuse.session.id` attribute (commit `d3f7f73da`)

---

## What we still don't have answers on

1. **Multi-tenancy:** single-tenant v1 or multi-tenant from day 1?
2. **First external EHR sandbox to target:** Epic, SMART Health IT, or Athena? (Epic requires App Orchard paperwork; SMART Health IT is a free reference sandbox.)
3. **FHIR client library choice:** roll-your-own with Guzzle + existing `OpenEMR\FHIR\R4` model classes, or import a third-party library?
4. **Session storage on Railway:** ephemeral (`/tmp` files, lose on redeploy) or persistent (Redis service)?

The agent should note these as open questions in the capability matrix.

---

## Files referenced (verify these still exist tomorrow)

- `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` (header self-documents Decision 3 deviation)
- `src/ClinicalCoPilot/PostVisit/PostVisitChartWriter.php` (4 chart-write targets)
- `src/Services/FHIR/Traits/FhirServiceBaseEmptyTrait.php` (the empty-stub plumbing for the 9 unsupported resources)
- `src/Services/FHIR/FhirPatientService.php:905-922` (the ONE working write delegation pattern; reference for how it should look)
- `apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php` (876-line route map; only 6 POST/PUT routes total)
- `src/RestControllers/SMART/SMARTAuthorizationController.php` (OpenEMR is SMART AS, not client)
- `interface/patient_file/summary/clinical_copilot_ajax.php:165, 383` (direct EvidenceAssembler instantiation, no DI)
- `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php:105` (test fixture coupling)
- `src/Services/FHIR/FhirAllergyIntoleranceService.php:138-152` (lossy severity mapping)
- `library/clinical_rules.php` (~3500 lines, the rules engine that powers reminders — no FHIR mapping)

---

## END OF HANDOFF

If you're reading this, you're tomorrow's agent. Start with the "First" section above. Don't implement code. Write specs. Be honest about the FHIR write gap.
