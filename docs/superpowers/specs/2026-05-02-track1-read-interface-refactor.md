# Track 1 — Read-Side Evidence Interface Refactor (2-Phase, Feature-Flagged)

**Spec author:** Subagent B (Opus 4.7)
**Date:** 2026-05-02
**Branch base:** `feature/clinical-copilot-mvp-clean` @ `f9ffdffcd`
**Status:** Spec — not yet implemented. Awaiting orchestrator approval per FHIR_TOMORROW_HANDOFF DoD checkpoint #1.
**Locked decisions honored:** single-tenant v1; SMART Health IT first; roll-your-own FHIR client; FHIR writes 100% SQL for v1; R4 only.

---

## 1. Goal

Introduce an `EvidenceSourceInterface` that the Clinical Co-Pilot uses to obtain a patient's chart slice, so the source of those reads (legacy SQL today, FHIR R4 tomorrow) becomes a swappable, feature-flagged decision rather than a hard-coded `new EvidenceAssembler(...)` call. The refactor MUST preserve current behavior bit-for-bit on the SQL path — Phase 1 only declares the interface and retrofits the existing assembler to satisfy it; Phase 2 swaps the four direct-instantiation call sites to a factory, one commit per swap, behind the `COPILOT_EVIDENCE_SOURCE` flag (default `sql`). No FHIR adapter logic is implemented in this track — only the seam, the flag, the telemetry, the parity rig, and the lossy-fields registry that downstream tracks will populate. This is the seam Track 2 (FHIR adapter) and Track 5 (hybrid orchestrator) need to plug into without touching call sites again.

---

## 2. Two-Phase Plan (CRITICAL — NOT a one-shot refactor)

The four direct-instantiation call sites are verified at:

1. `interface/patient_file/summary/clinical_copilot_ajax.php:165` (briefing/clarify path — `CoPilotService` ctor `evidenceAssembler:` named arg)
2. `interface/patient_file/summary/clinical_copilot_ajax.php:383` (post-visit path — `PostVisitSummaryAgent` ctor `evidenceAssembler:` named arg)
3. `src/ClinicalCoPilot/Controller/CoPilotRestController.php:85` (REST path — `CoPilotService` ctor `evidenceAssembler:` named arg)
4. `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php:105` (isolated test — `TestablePostVisitSummaryAgent` ctor `evidenceAssembler:` named arg)

A one-shot refactor that changes the assembler's constructor or the consumer signatures simultaneously would touch all four sites in a single commit. That is rejected: any signature drift would surface as a test/runtime regression with no clean rollback. Two-phase is the rule.

### Phase 1 — Declare the interface, retrofit the legacy assembler, ZERO call site changes

**Scope (single commit, single PR):**

- Add `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php` with these methods (signatures match what `EvidenceAssembler` already exposes):
  - `public function assemble(int $pid): array` — returns the existing array shape verbatim (see `EvidenceAssembler::assemble()` lines 121–137 for the locked array shape contract; reproduce its `@return` shape on the interface).
  - `public function assembleForPatient(int $pid): EvidenceBundle` — returns the existing immutable bundle.
- Modify `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` so its class declaration becomes `class EvidenceAssembler implements EvidenceSourceInterface`. No constructor change. No method body change. No removed methods. Existing PHPDoc array shapes promoted up onto the interface.
- All consumers (`CoPilotService`, `PostVisitSummaryAgent`, `TestablePostVisitSummaryAgent`) keep accepting `EvidenceAssembler` concretely in their constructor — call sites do not move. Type widening to `EvidenceSourceInterface` happens in Phase 2, per call site.
- Add interface contract tests at `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceInterfaceContractTest.php` that assert: every `EvidenceSourceInterface` implementation returns the locked array shape from `assemble()` and a non-null `EvidenceBundle` from `assembleForPatient()`. The legacy `EvidenceAssembler` is the only implementation in Phase 1 — the test still runs against it.
- PHPStan level 10 must remain green; no new baseline entries.

**Acceptance:** all existing unit/isolated/integration/E2E tests pass UNCHANGED. Zero call-site diff. Branch is mergeable behind a flag that has no effect yet.

### Phase 2 — Swap each call site to the factory, one commit per swap

**Scope (four commits, one PR per commit OR one PR with four reviewable commits — orchestrator's call):**

For each of the four call sites listed above, replace the literal `new EvidenceAssembler($clock, $logger)` with a factory call:

```php
$evidenceSource = $evidenceSourceFactory->forPatient($pid);
```

Where `$evidenceSourceFactory` is an instance of `OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory`. The factory:

- Reads `COPILOT_EVIDENCE_SOURCE` (env first, OEGlobalsBag fallback for in-process overrides).
- Returns the legacy `EvidenceAssembler` when value is `sql` (default).
- Returns `FhirEvidenceSource` when value is `fhir` (Phase 1 stub: throws `\LogicException("FHIR evidence source not yet implemented (Track 2)")` — wired but inert).
- For `auto`, calls a strategy resolver that defaults to `sql` in v1; documented as the Track 5 (hybrid orchestrator) hook.

The four consumer constructors widen their parameter type from `EvidenceAssembler` to `EvidenceSourceInterface` in the SAME commit as their corresponding call site swap. PHPStan generic checks (see §8) verify covariance/contravariance.

Order of swap (lowest blast radius first):

1. **Commit 2.1:** `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php:105` — test-only, can land first because it doesn't run in production.
2. **Commit 2.2:** `src/ClinicalCoPilot/Controller/CoPilotRestController.php:85` — REST surface, lower traffic than the AJAX path on the chart.
3. **Commit 2.3:** `interface/patient_file/summary/clinical_copilot_ajax.php:165` — briefing/clarify hot path.
4. **Commit 2.4:** `interface/patient_file/summary/clinical_copilot_ajax.php:383` — post-visit hot path.

Each commit independently rollback-able by reverting just that commit. Flag stays `sql` throughout Phase 2 so behavior is unchanged on production.

---

## 3. Feature flag — `COPILOT_EVIDENCE_SOURCE`

**Values:**

| Value  | Meaning                                                                     | Default? |
| ------ | --------------------------------------------------------------------------- | -------- |
| `sql`  | Legacy `EvidenceAssembler` only.                                            | YES      |
| `fhir` | `FhirEvidenceSource` (stub in v1; real impl ships with Track 2).            | no       |
| `auto` | Strategy hook — Track 5 will populate. Falls through to `sql` in v1.        | no       |

**Resolution order** (first non-empty wins):

1. `getenv('COPILOT_EVIDENCE_SOURCE')`
2. `OEGlobalsBag::getString('copilot.evidence_source')` (per-instance override; Track 5 may use this)
3. Hard default `sql`.

**Validation:** unknown values log a warning and fall back to `sql`. The factory NEVER throws on bad config — kill-switch behavior is "always operable on legacy."

**Kill switch:** flipping the env var to `sql` (or unsetting it) and reloading PHP-FPM restores legacy behavior on the next request. No DB change, no schema migration, no deploy required for rollback.

---

## 4. Telemetry additions

**New span attribute:** `openemr.copilot.evidence_source` — value is `sql`, `fhir`, or `auto:<resolved>`. Emitted on every span that wraps an evidence assembly call (briefing, clarify, post-visit summary).

**Implementation:**

- `EvidenceSourceFactory::forPatient()` annotates the active span (Langfuse + OTel) via the existing `LangfuseObservabilityFactory`-backed observability service injected into `CoPilotService`. Factory itself stays observability-free; the consumer (`CoPilotService` / `PostVisitSummaryAgent`) reads the resolved source from a tiny accessor (`EvidenceSourceFactory::lastResolved(): string`) and tags its own span.
- Update the allowlist in `src/ClinicalCoPilot/Service/CoPilotService.php` (`isAllowedTelemetryKey()`) to permit `evidence_source`. Only the literal string flag value is allowed — never field-level chart data, never patient attributes.
- PHI-clean check: the attribute value is constrained to the closed set `{sql, fhir, auto:sql, auto:fhir}`. A test in `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTelemetryTest.php` enumerates this constraint.

**Langfuse dashboard:** add a saved view filtered by `evidence_source = fhir` so we can see the SMART Health IT path traffic in isolation once Track 2 lands.

---

## 5. Parity test rig design

### 5.1 Dual-adapter parity (the real signal)

**Setup:** run both `EvidenceAssembler` (SQL) and `FhirEvidenceSource` (when Track 2 lands) against the SAME OpenEMR development-easy instance, on the SAME patient, in the SAME PHP-FPM process. The FHIR adapter calls OpenEMR's own FHIR R4 endpoints over HTTP localhost (`/apis/default/fhir/*`) — guaranteeing the FHIR resources are derived from the same DB rows the SQL path read.

**Assertion:** field-level hash compare. For each evidence field path (e.g. `medications[*].title`, `allergies[*].severity`, `problems[*].diagnosis`), produce a stable canonical hash from each adapter's output. Any divergence is either:

- A FHIR mapping bug → fix it, OR
- A KNOWN_FHIR_LOSSY_FIELDS entry (see §6) → registry lookup must succeed; if not present, **the test FAILS**.

**Why dual-adapter on the same instance and not HAPI:** OpenEMR-on-OpenEMR closes the loop on whether OpenEMR's own SQL→FHIR mapping is faithful. HAPI proves nothing about that — HAPI receives whatever the FHIR client uploads; mapping fidelity is invisible.

**Location:** `tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` (new directory). Marked `@group fhir-parity` so it can be excluded from the default isolated lane and run on a dedicated CI job that has the OpenEMR FHIR endpoints available.

### 5.2 HAPI sandbox — smoke test only

**Purpose:** confirm our FHIR client can talk to *any* well-known third-party FHIR server. That's it.

**Why HAPI parity is NOT a cross-vendor signal:**

- HAPI accepts whatever resources we POST/store. If our SQL→FHIR mapping is lossy, HAPI happily stores the lossy resource and returns it identically. Bundle hash matches; the patient still loses data.
- HAPI does not exercise vendor-specific quirks (Epic's `_revinclude` shape, Cerner's pagination semantics, Meditech's subset of US Core). Cross-vendor parity is impossible to fake from a single reference server.
- HAPI's reference implementation is *more* lenient than real EHRs. A request that passes HAPI may 400 against Epic.

**Scope:** one test, `HapiSmokeTest::testCanReadPatientResource()`, asserts a Patient READ succeeds and returns a parseable `FHIRPatient`. Connectivity only. Document this loudly in the test docblock so nobody mistakes it for parity.

### 5.3 Test fixtures — ≥5 OpenEMR patients spanning common chart shapes

Five baseline fixtures, named and described:

| Fixture name            | Chart shape                                                                                        |
| ----------------------- | -------------------------------------------------------------------------------------------------- |
| `empty_chart`           | New patient, no encounters, no problems, no labs. Tests the "minimal bundle" path.                 |
| `simple_acute`          | One encounter, one acute problem (URI), one med (amoxicillin), no labs. Tests narrow normal path.  |
| `multi_comorbid`        | 75-year-old with HTN, T2DM, CKD-3, CHF. ≥10 meds, ≥5 active problems, A1c + BMP labs, BP vitals.   |
| `severe_allergies`      | Multiple allergies spanning all 8 OpenEMR severity values (this is the lossy-collapse witness).    |
| `reminders_heavy`       | Patient who triggers ≥6 clinical reminders (tobacco, BP, A1c, mammo, colon, flu vac).              |

Fixtures live as SQL inserts in `tests/Tests/Integration/ClinicalCoPilot/Evidence/fixtures/` keyed by stable pids in a reserved range (e.g. 9000–9099). Each fixture has a one-page `README.md` documenting expected counts per evidence type, so a regression in counts is human-readable in test output.

---

## 6. KNOWN_FHIR_LOSSY_FIELDS registry

### 6.1 Format choice — PHP file with typed const array

**Pick:** PHP file, typed const array of `LossyField` value objects.

**Justification (1-2 sentences):** PHPStan level 10 can verify the array's shape statically and the parity rig can `use` the constant directly with full IDE/static support — no JSON parser, no extra trip through a hand-rolled loader. A JSON file is more "data-y" but adds a parser, an error path, and zero static-analysis coverage; the registry is small enough that a PHP const is the simplest thing that works.

### 6.2 Schema

`src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php`:

```php
final class KnownLossyFields
{
    /** @var list<LossyField> */
    public const ENTRIES = [
        // populated below
    ];
}

final readonly class LossyField
{
    public function __construct(
        public string $fieldPath,        // e.g. "allergies[*].severity"
        public string $openEmrShape,     // e.g. "8 enum values: mild|mild_to_moderate|moderate|moderate_to_severe|severe|life_threatening_severity|fatal|unassigned"
        public string $fhirShape,        // e.g. "FHIR AllergyIntolerance.criticality: 3 values low|high|unable-to-assess"
        public string $reasonLossy,      // 1-line human explanation
        public string $mitigationRef,    // path to spec/code that documents the mitigation, or "ACCEPTED v1: surface raw severity in chart-context blob alongside FHIR"
    ) {}
}
```

### 6.3 CI rule — parity test FAILS on un-registered lossy fields

The dual-adapter parity test (§5.1) runs after every registered field is checked. If a hash mismatch is found AND the field path is not in `KnownLossyFields::ENTRIES`, the test fails with:

```
PARITY_REGRESSION: field "<path>" diverges between SQL and FHIR adapters but is not in KnownLossyFields::ENTRIES.
Either fix the mapping, or add an explicit registry entry acknowledging the loss with a mitigation plan.
```

This forces every new lossy mapping to be a deliberate, reviewed decision — not silently absorbed. The registry IS the documentation for the capability matrix's "what we don't promise" column.

### 6.4 Initial entries (seed for v1)

1. **`allergies[*].severity` — the canonical case.**
   - OpenEMR shape: 8 values (`mild`, `mild_to_moderate`, `moderate`, `moderate_to_severe`, `severe`, `life_threatening_severity`, `fatal`, `unassigned`).
   - FHIR shape: 3 values (`low`, `high`, `unable-to-assess`) — see `src/Services/FHIR/FhirAllergyIntoleranceService.php:138-152`.
   - Reason lossy: FHIR R4 `AllergyIntolerance.criticality` does not encode severity gradations; six clinical severities collapse to two risk buckets.
   - Mitigation ref: `ACCEPTED v1: Co-Pilot reads the raw `lists.severity_al` column on the SQL adapter; FHIR adapter additionally surfaces the OpenEMR-native severity in an `_extension` slot when present so verification layer can detect mismatch. v2: lobby for FHIR R5 severity coding.`

2. **`reminders[*]` — entire evidence type.**
   - OpenEMR shape: array of `{category, item, due_status}` from `test_rules_clinic()` (see `library/clinical_rules.php`, ~3500 lines, no FHIR equivalent).
   - FHIR shape: not present in any FHIR R4 resource exposed by OpenEMR.
   - Reason lossy: clinical reminders are computed by a procedural OpenEMR rules engine; there is no FHIR resource that mirrors this output.
   - Mitigation ref: `Track 5 (hybrid orchestrator) merges SQL-sourced reminders with FHIR-sourced everything-else; FhirEvidenceSource never owns reminders. Documented as "OpenEMR-only" in COPILOT_FHIR_CAPABILITY_MATRIX.md (Subagent A output).`

3. **`encounters[*].provider_id`.**
   - OpenEMR shape: `int` user id from `users.id`.
   - FHIR shape: `Encounter.participant.individual.reference` is a Practitioner UUID.
   - Reason lossy: integer FK vs uuid reference — not lossy in clinical content, but lossy as a join key (downstream code that joined on `provider_id` cannot use the FHIR shape directly).
   - Mitigation ref: `Track 2 implementation: hybrid response includes both forms; verification layer pins on the int form for joins.`

4. **`notes[*].body` — SOAP composite.**
   - OpenEMR shape: 400-char concatenation of `subjective | objective | assessment | plan` (see `EvidenceAssembler::fetchRecentNotes()`).
   - FHIR shape: `DocumentReference` resources with separate sections; no SOAP-composite endpoint.
   - Reason lossy: the briefing-window 400-char composite is an OpenEMR-Co-Pilot-specific shape; FHIR returns full sections, not the truncated composite.
   - Mitigation ref: `FhirEvidenceSource will compose the 400-char string client-side from DocumentReference content. Test parity at the composite level, not byte-for-byte vs full sections.`

5. **`vitals.BMI` — derived field.**
   - OpenEMR shape: `form_vitals.BMI` column (may be NULL or stored value).
   - FHIR shape: `Observation` with LOINC `39156-5`; FHIR may compute BMI on the fly or return null where OpenEMR stored a value.
   - Reason lossy: OpenEMR stores explicit BMI; FHIR may or may not return one depending on whether the upstream Observation was recorded.
   - Mitigation ref: `Treat null vs value divergence in BMI as a known accepted variance; verification layer prefers explicit value when both are present.`

---

## 7. Files affected (concrete paths)

### 7.1 New files

- `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php` — interface declaration. Phase 1.
- `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php` — flag resolver + adapter selection. Phase 1 (factory exists; only `sql` branch is live).
- `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php` — stub class implementing `EvidenceSourceInterface`. All methods throw `\LogicException("FHIR evidence source not yet implemented (Track 2)")` in v1. Phase 1.
- `src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php` — registry constant + `LossyField` value object. Phase 1.
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceInterfaceContractTest.php` — interface contract test. Phase 1.
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTest.php` — flag resolution + telemetry. Phase 1.
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTelemetryTest.php` — PHI-clean attribute enumeration. Phase 1.
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` — dual-adapter parity rig. Phase 1 (skips the FHIR side until Track 2; runs the registry/shape contract on the SQL side).
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/HapiSmokeTest.php` — single connectivity test. Phase 1.
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/fixtures/*.sql` + `README.md` — five baseline fixtures. Phase 1.

### 7.2 Modified files

- `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` — add `implements EvidenceSourceInterface`. No body change. Phase 1.
- `src/ClinicalCoPilot/Service/CoPilotService.php` — telemetry allowlist (`isAllowedTelemetryKey`) gains `evidence_source`. Phase 1. Constructor parameter type widens from `EvidenceAssembler` to `EvidenceSourceInterface` in Phase 2.3 / 2.4.
- `src/ClinicalCoPilot/PostVisit/PostVisitSummaryAgent.php` — constructor parameter type widens from `EvidenceAssembler` to `EvidenceSourceInterface` in Phase 2.4.
- `src/ClinicalCoPilot/Controller/CoPilotRestController.php` — call site swap. Phase 2.2.
- `interface/patient_file/summary/clinical_copilot_ajax.php` — two call site swaps. Phase 2.3 + 2.4.
- `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php` — call site swap. Phase 2.1.

---

## 8. Risks and rollback

### 8.1 Phase 1 risks

- **Interface declaration drift (covariance/contravariance).** The `assemble()` array shape is large and PHPDoc-typed, not nominally typed. If the interface declares a tighter or looser shape than `EvidenceAssembler` actually returns, PHPStan level 10 catches it — but only if the `@return` shape is reproduced verbatim from `EvidenceAssembler::assemble()` lines 108–119 onto the interface.
  - **Mitigation:** copy the array shape PHPDoc verbatim into the interface; add a PHPStan-level test (`tests/PHPStan/Rules/EvidenceSourceShapeContractTest.php` or extend an existing rule) that asserts `EvidenceAssembler::assemble()` and `EvidenceSourceInterface::assemble()` declare the same `@return` shape. Run `composer phpstan` on full codebase, not subset.
- **Test base class changes.** `TestablePostVisitSummaryAgent` (the test double in `PostVisitSummaryAgentTest`) accepts an `EvidenceAssembler` as a named arg. Phase 1 leaves it unchanged; Phase 2.1 widens it.
  - **Mitigation:** Phase 2.1 is the smallest, lowest-risk swap and lands first.

### 8.2 Phase 2 risks

- **A call site mutates assembler state expected to persist.** Inspected — none of the four call sites mutate the assembler post-construction. All four pattern is `new EvidenceAssembler($clock, $logger)` immediately passed into a consumer constructor; the assembler is then internally called once via `assembleForPatient()` per request. No setters, no shared state, no caching across requests.
  - **Enumerated mutations:** none. Listed exhaustively here so reviewers don't have to re-verify.
- **Different `$logger`/`$clock` instances per call site.** Each site constructs its own clock and logger (see e.g. `clinical_copilot_ajax.php:165` vs `:383`). The factory must accept `ClockInterface` and `LoggerInterface` per call (constructed fresh per request) rather than caching a singleton.
  - **Mitigation:** `EvidenceSourceFactory` ctor takes `ClockInterface` and `LoggerInterface`; factory is request-scoped, not application-scoped. Document explicitly in factory PHPDoc.
- **Hidden `$GLOBALS['srcdir']` dependency in `fetchClinicalReminders()`.** The legacy assembler relies on `$GLOBALS['srcdir']` for `clinical_rules.php` resolution. The interface contract preserves this — `FhirEvidenceSource` does NOT serve reminders (per registry entry §6.4 #2); reminders always flow from SQL even when `evidence_source=fhir`.
  - **Mitigation:** the hybrid orchestrator (Track 5) is responsible for the SQL-reminders + FHIR-everything-else merge. Track 1 only ensures the interface accommodates this — it does NOT ship the merge.

### 8.3 Rollback

- **Per-commit:** revert the offending Phase 2 commit. The four swaps are independent — reverting one does not break the others.
- **Per-flag:** set `COPILOT_EVIDENCE_SOURCE=sql` (or unset). Reload PHP-FPM. Default is already `sql`; this is the no-op rollback.
- **Per-track:** revert the entire Phase 1 PR. The interface, factory, stub, and registry all disappear; legacy `EvidenceAssembler` is untouched (it only gained an `implements` clause that cleanly disappears with the revert).

---

## 9. Definition of Done (verbatim from FHIR_TOMORROW_HANDOFF.md)

Every track is done when ALL of:

1. Code merged to master, behind off-by-default feature flag
2. Unit + integration + parity tests green; coverage delta ≥ 0
3. Field-level parity tests where the track touches read/write paths (with `KNOWN_FHIR_LOSSY_FIELDS` registry entries for any lossy mapping)
4. Telemetry — Langfuse spans + OTel traces emitting for new code paths
5. Documentation — `ARCHITECTURE.md` + `COVERAGE_MATRIX.md` updated
6. Smoke-tested on Railway with screenshot or video evidence
7. Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`
8. Code review (1 approval; 2 for safety-critical files: `VerificationLayer`, `PostVisitChartWriter`, `EvidenceSourceInterface`)
9. Rollback validated by flipping the feature flag off
10. Risk-register entry closed or carried with explicit status

---

## 10. Out of scope (explicit)

Track 1 does NOT include any of the following — they are dependencies of or consumers of Track 1 and ship in their own tracks:

- **SMART-on-FHIR client / launch flow / token refresh** — Track 3. Without Track 3 there are no auth tokens, so `FhirEvidenceSource` cannot make real network calls. The Phase 1 stub is intentionally inert.
- **Real `FhirEvidenceSource` implementation** — Track 2. Track 1 ships the stub class only. Track 2 fills in the methods and turns `evidence_source=fhir` into a working code path.
- **Token budget guard / chart-block size cap** — Track 7 #1. **Hard prerequisite for Track 1**, per FHIR_TOMORROW_HANDOFF dependency graph: token budget MUST land before Track 1 merges, because the new evidence types Track 6 will add (Phase 1 evidence types) are coupled to the budget guard.
- **Hybrid orchestrator / SQL+FHIR merge** — Track 5. Track 1 surfaces the seam; Track 5 chooses which adapter for which evidence type.
- **All FHIR write paths** — explicitly out of v1 (locked decision). Stays 100% SQL.
- **Multi-tenant isolation** — explicitly out of v1 (locked decision). Single-tenant only. The factory takes no tenant parameter; do not add one in v1.
- **R5 forward-compat** — explicitly out of v1 (locked decision). R4 only. Do not add version negotiation.

---

## Appendix A — Verified call site index

For implementer convenience, the four sites in current line-number form (verified against `f9ffdffcd`):

```
interface/patient_file/summary/clinical_copilot_ajax.php
  L165: evidenceAssembler: new EvidenceAssembler($clock, $logger),  // briefing/clarify CoPilotService ctor
  L383: evidenceAssembler: new EvidenceAssembler($clock, $logger),  // post-visit PostVisitSummaryAgent ctor

src/ClinicalCoPilot/Controller/CoPilotRestController.php
  L85:  evidenceAssembler: new EvidenceAssembler($clock, $logger),  // REST CoPilotService ctor

tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php
  L105: evidenceAssembler: new EvidenceAssembler($clock, new NullLogger()),  // TestablePostVisitSummaryAgent ctor
```

If a future commit shifts these line numbers, the implementer should re-verify with `git grep -n 'new EvidenceAssembler('` before starting Phase 2.

## Appendix B — Sanity-check items for the orchestrator

These are decisions Subagent B made within the locked-decision envelope; the orchestrator should sanity-check them before dispatching the implementation prompt:

1. **Registry as PHP const, not JSON.** Justified in §6.1. If the orchestrator prefers JSON for cross-language reuse, this is reversible — change format in §6 and §7, no other section impact.
2. **Phase 2 swap order (test → REST → AJAX briefing → AJAX post-visit).** Lowest-blast-radius first. If the orchestrator wants to flip AJAX last (production hot path), order can swap with no other section impact.
3. **`auto` flag value falls through to `sql` in v1.** Documented as a Track 5 hook. If orchestrator wants `auto` removed from v1 entirely (only `sql` and `fhir`), that's a clean simplification.
4. **HAPI smoke test still ships in Track 1.** It's connectivity, not parity. If the orchestrator wants to defer HAPI entirely until Track 3 (which actually needs the FHIR client), that's fine — move the test file to Track 3's spec.
5. **5 fixture patients.** The handoff says "≥5". This spec ships exactly 5 named fixtures; orchestrator may choose to ship fewer or more.
6. **Reminders are NOT in `FhirEvidenceSource`.** Registry entry §6.4 #2 acknowledges this. The hybrid merge that combines SQL-reminders with FHIR-other is Track 5's problem, not Track 1's. Sanity-check this is the right boundary.
