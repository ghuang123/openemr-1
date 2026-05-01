# Track 1 — Implementation Prompt (Read-Side Evidence Interface Refactor)

> **Audience:** A fresh coding subagent (Sonnet 4.6 or Opus 4.7) dispatched by the orchestrator. This document IS the prompt — copy its contents into the subagent dispatch verbatim.
>
> **Status:** Awaiting user approval at FHIR_TOMORROW_HANDOFF Checkpoint #1 before dispatch.
>
> **Source spec:** `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` (orchestrator distilled this spec into the prompt below; the subagent does NOT need to re-read the source spec — everything required is here).
>
> **Source handoff:** `docs/FHIR_TOMORROW_HANDOFF.md` (locked decisions reproduced inline below).

---

## SUBAGENT PROMPT — copy from here ↓

You are implementing Track 1 of the Clinical Co-Pilot FHIR hybrid plan: a 2-phase, feature-flagged refactor that introduces an `EvidenceSourceInterface` so Co-Pilot's read-side evidence assembly becomes pluggable. You are NOT implementing the FHIR adapter (Track 2), the SMART client (Track 3), or the hybrid orchestrator (Track 5). This is the seam they will plug into.

You operate on branch `feature/clinical-copilot-mvp-clean`. Starting commit: orchestrator confirms via `git log -1 --oneline` before dispatch. Do NOT operate on `master`.

### REQUIRED READING (in order; do not skip)

1. `docs/FHIR_TOMORROW_HANDOFF.md` — locked decisions, dependency graph, DoD template.
2. `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` — the source spec. The prompt below is its distilled execution form, but the spec is your reference for any sub-question (e.g., why dual-adapter parity vs HAPI; why a registry and not silent absorption).
3. `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — what v1 promises and what it does not.
4. `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` — read fully. The interface you declare must reflect this class's existing public methods exactly.
5. `interface/patient_file/summary/clinical_copilot_ajax.php` lines 160–180 and 380–395 — the two AJAX call sites.
6. `src/ClinicalCoPilot/Controller/CoPilotRestController.php` line ~85 — the REST call site.
7. `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php` line ~105 — the test call site.
8. `src/Services/FHIR/FhirAllergyIntoleranceService.php` lines 138–152 — the canonical lossy mapping (8 severity values → 3 criticality values), seed registry entry.
9. `CLAUDE.md` — coding standards. Strict types. PSR-3 logging context. PHPStan level 10. No `mixed` unless narrowed. `final readonly` for value objects.

### LOCKED DECISIONS (do NOT relitigate)

- **Single-tenant v1.** The factory takes no tenant parameter. Do not add one.
- **R4 only.** Do not add version negotiation.
- **Roll-your-own FHIR client** (Guzzle + `OpenEMR\FHIR\R4` model classes). No external SMART client library imports.
- **Writes stay 100% SQL for v1.** Track 1 is read-side only. `PostVisitChartWriter` is untouched.
- **Reminders stay SQL-only forever.** `FhirEvidenceSource` does NOT serve reminders. Track 5 (hybrid orchestrator) merges SQL-reminders with FHIR-other; that boundary is defined here in Track 1 only as a registry entry (see Step 1.4).
- **Sessions on `/tmp` for now.** Redis deferred to a separate P1 task. Track 1 does not depend on Redis.
- **No bundle transactions.**
- **SMART client is Track 3.** Do not build SMART launch / token storage in Track 1. The `FhirEvidenceSource` you ship is a stub that throws `\LogicException("FHIR evidence source not yet implemented (Track 2)")`.

### ORCHESTRATOR SIMPLIFICATIONS (relative to source spec)

The orchestrator made two simplifications when distilling this prompt. Follow the prompt, not the source spec, where they differ:

1. **Feature flag values: only `sql` (default) and `fhir`.** Drop `auto` from v1. The source spec proposed `auto` as a Track 5 hook; the orchestrator removed it because v1 has no consumer for `auto` and it reduces premature complexity. Track 5 will add `auto` when it actually needs strategy resolution.
2. **HAPI smoke test deferred to Track 3.** Track 1 ships only the SQL adapter wired through the interface; there is no real FHIR client yet for HAPI to smoke. Track 3 owns the smoke test when the SMART/FHIR client lands.

If a future PR review asks for `auto` or HAPI smoke in Track 1, point to this paragraph.

### FILES (concrete paths, both phases)

**New files (Phase 1):**

- `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php`
- `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php`
- `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php` (stub — throws `\LogicException` on every method)
- `src/ClinicalCoPilot/Evidence/Lossy/LossyField.php` (value object)
- `src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php` (typed const array)
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceInterfaceContractTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTelemetryTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Lossy/KnownLossyFieldsTest.php`
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` — Phase 1 ships the SQL-side scaffolding only; the FHIR side is `markTestSkipped("FHIR adapter ships in Track 2")` until Track 2 lands.
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/fixtures/*.sql` (5 named fixtures; see Step 1.6)
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/fixtures/README.md`

**Modified files (Phase 1):**

- `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` — add `implements EvidenceSourceInterface` to class declaration. NO body change. NO constructor change.
- `src/ClinicalCoPilot/Service/CoPilotService.php` — add `'openemr.copilot.evidence_source'` to the allowlist in `isAllowedTelemetryKey()`.

**Modified files (Phase 2 — one commit per file/site):**

- 2.1: `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php` (test-only — lowest blast radius first)
- 2.2: `src/ClinicalCoPilot/Controller/CoPilotRestController.php`
- 2.3: `interface/patient_file/summary/clinical_copilot_ajax.php` (line ~165 — briefing/clarify hot path)
- 2.4: `interface/patient_file/summary/clinical_copilot_ajax.php` (line ~383 — post-visit hot path)
- Each Phase 2 commit also widens the consumer constructor parameter type from `EvidenceAssembler` to `EvidenceSourceInterface` in the SAME commit as its corresponding call site swap. Specifically:
  - 2.1 widens `TestablePostVisitSummaryAgent` ctor in the test file.
  - 2.2 widens `CoPilotService` ctor (REST consumer).
  - 2.3 widens `CoPilotService` ctor (AJAX consumer; same class as 2.2, so type widening lands in 2.2 — site swap is the only change in 2.3).
  - 2.4 widens `PostVisitSummaryAgent` ctor (AJAX consumer).
- Note: `CoPilotService::__construct` parameter widening lands in 2.2 (first non-test consumer). 2.3 is a pure call-site swap because the type was already widened.

---

## PHASE 1 — declare the interface, retrofit the legacy assembler, ZERO call site changes

This phase is one commit. Tests pass UNCHANGED on the SQL path. Behavior is bit-for-bit identical because no call site moved.

### Step 1.1 — Define `EvidenceSourceInterface`

Create `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

interface EvidenceSourceInterface
{
    /**
     * Assemble a chart-evidence array for the patient.
     *
     * @return array<string, mixed>  Locked array shape — see EvidenceAssembler::assemble() PHPDoc for the canonical shape.
     */
    public function assemble(int $pid): array;

    /**
     * Assemble a typed evidence bundle for the patient.
     */
    public function assembleForPatient(int $pid): EvidenceBundle;
}
```

**CRITICAL:** Copy the `@return` array shape from `EvidenceAssembler::assemble()`'s existing PHPDoc onto the interface verbatim. PHPStan level 10 will reject the implementation otherwise. If the array shape PHPDoc on `EvidenceAssembler::assemble()` is incomplete, document the existing return shape inline FIRST in a precursor commit, then declare the interface.

### Step 1.2 — Retrofit `EvidenceAssembler`

Modify `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php`:

- Change the class declaration to `class EvidenceAssembler implements EvidenceSourceInterface`.
- NO constructor signature change.
- NO method body change.
- NO removed methods.
- File header: preserve existing authors/copyrights, add a one-line entry crediting Track 1 work if you change the docblock.

Run `composer phpstan` on the full codebase. There must be no new baseline entries. If PHPStan complains, the source of the issue is either (a) the interface array shape doesn't match the implementation's actual return shape, or (b) generic variance — fix at the source by aligning the shapes, never by adding `@var` casts or `@phpstan-ignore`.

### Step 1.3 — Add `EvidenceSourceFactory`

Create `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves which EvidenceSourceInterface implementation to use for a given request,
 * based on the COPILOT_EVIDENCE_SOURCE feature flag.
 *
 * Request-scoped, NOT application-scoped: the legacy assembler is constructed
 * fresh on each forPatient() call so per-request clock/logger semantics match
 * the existing direct-instantiation behavior at call sites.
 */
final class EvidenceSourceFactory
{
    private const FLAG_ENV = 'COPILOT_EVIDENCE_SOURCE';
    private const FLAG_DEFAULT = 'sql';
    private const VALID_VALUES = ['sql', 'fhir'];

    private ?string $lastResolved = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function forPatient(int $pid): EvidenceSourceInterface
    {
        $resolved = $this->resolveFlag();
        $this->lastResolved = $resolved;

        return match ($resolved) {
            'sql'  => new EvidenceAssembler($this->clock, $this->logger),
            'fhir' => new FhirEvidenceSource(),
        };
    }

    public function lastResolved(): string
    {
        return $this->lastResolved ?? self::FLAG_DEFAULT;
    }

    private function resolveFlag(): string
    {
        $env = getenv(self::FLAG_ENV);
        if ($env !== false && $env !== '') {
            if (in_array($env, self::VALID_VALUES, true)) {
                return $env;
            }
            $this->logger->warning('Unknown COPILOT_EVIDENCE_SOURCE value; falling back to sql', [
                'received' => $env,
                'valid_values' => self::VALID_VALUES,
            ]);
        }
        return self::FLAG_DEFAULT;
    }
}
```

Verify `EvidenceAssembler`'s existing constructor signature is `(ClockInterface $clock, LoggerInterface $logger)` before writing the factory. If it differs, adjust the factory accordingly — the factory MUST construct the legacy assembler exactly as the existing call sites do, no parameter substitutions.

### Step 1.4 — Add `FhirEvidenceSource` stub

Create `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

/**
 * v1 stub. Track 2 fills these methods in.
 *
 * Reminders (clinical_rules.php) are NEVER served from the FHIR source.
 * Track 5 (hybrid orchestrator) is responsible for merging SQL-reminders
 * with FHIR-other when COPILOT_EVIDENCE_SOURCE=fhir.
 */
final class FhirEvidenceSource implements EvidenceSourceInterface
{
    public function assemble(int $pid): array
    {
        throw new \LogicException('FHIR evidence source not yet implemented (Track 2)');
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        throw new \LogicException('FHIR evidence source not yet implemented (Track 2)');
    }
}
```

### Step 1.5 — Add `LossyField` value object + `KnownLossyFields` registry

Create `src/ClinicalCoPilot/Evidence/Lossy/LossyField.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Lossy;

final readonly class LossyField
{
    public function __construct(
        public string $fieldPath,
        public string $openEmrShape,
        public string $fhirShape,
        public string $reasonLossy,
        public string $mitigationRef,
    ) {}
}
```

Create `src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Lossy;

final class KnownLossyFields
{
    /** @var list<LossyField>|null */
    private static ?array $entries = null;

    /** @return list<LossyField> */
    public static function entries(): array
    {
        return self::$entries ??= [
            new LossyField(
                fieldPath: 'allergies[*].severity',
                openEmrShape: '8 enum values: mild, mild_to_moderate, moderate, moderate_to_severe, severe, life_threatening_severity, fatal, unassigned',
                fhirShape: 'AllergyIntolerance.criticality: 3 values low, high, unable-to-assess',
                reasonLossy: 'FHIR R4 AllergyIntolerance.criticality does not encode severity gradations; six clinical severities collapse to two risk buckets.',
                mitigationRef: 'Track 2 FHIR adapter: surface raw OpenEMR severity in an extension slot alongside the FHIR criticality so the verifier can detect mismatch.',
            ),
            new LossyField(
                fieldPath: 'reminders[*]',
                openEmrShape: 'array of {category, item, due_status} from clinical_rules.php',
                fhirShape: 'no FHIR R4 representation',
                reasonLossy: 'Clinical reminders are computed by the procedural OpenEMR rules engine; no FHIR resource mirrors this output.',
                mitigationRef: 'Reminders stay SQL-only forever. FhirEvidenceSource never owns reminders. Track 5 hybrid orchestrator merges SQL-reminders with FHIR-other.',
            ),
            new LossyField(
                fieldPath: 'encounters[*].provider_id',
                openEmrShape: 'int users.id',
                fhirShape: 'Encounter.participant.individual.reference is a Practitioner UUID',
                reasonLossy: 'integer FK vs uuid reference: not lossy in clinical content but lossy as a join key.',
                mitigationRef: 'Track 2 hybrid response includes both forms; verification layer pins on the int form for joins.',
            ),
            new LossyField(
                fieldPath: 'notes[*].body',
                openEmrShape: '400-char concatenation of subjective | objective | assessment | plan from form_soap',
                fhirShape: 'DocumentReference resources with separate sections',
                reasonLossy: 'The briefing 400-char composite is OpenEMR-Co-Pilot-specific; FHIR returns full sections.',
                mitigationRef: 'FhirEvidenceSource composes the 400-char string client-side from DocumentReference content; parity test compares at composite level.',
            ),
            new LossyField(
                fieldPath: 'vitals.BMI',
                openEmrShape: 'form_vitals.BMI column (may be NULL or stored value)',
                fhirShape: 'Observation LOINC 39156-5; may compute on the fly or return null',
                reasonLossy: 'OpenEMR stores explicit BMI; FHIR may or may not return one depending on upstream Observation.',
                mitigationRef: 'Treat null vs value divergence as accepted variance; verification layer prefers explicit value when both present.',
            ),
        ];
    }
}
```

(Entries are returned via a static method rather than a `const` because PHP class constants cannot hold `new` expressions until 8.1, and embedding them in a `const` requires PHP 8.4+ `new in initializers`. The method is memoized; call sites get the same array instance.)

### Step 1.6 — Five named fixture patients

Create `tests/Tests/Integration/ClinicalCoPilot/Evidence/fixtures/`:

- `empty_chart.sql` — pid 9001. New patient, no encounters, no problems, no labs.
- `simple_acute.sql` — pid 9002. One encounter, one acute problem (URI), one med (amoxicillin), no labs.
- `multi_comorbid.sql` — pid 9003. 75-year-old with HTN, T2DM, CKD-3, CHF. ≥10 meds, ≥5 active problems, A1c + BMP labs, BP vitals.
- `severe_allergies.sql` — pid 9004. Multiple allergies spanning all 8 OpenEMR severity values. The lossy-collapse witness.
- `reminders_heavy.sql` — pid 9005. Triggers ≥6 clinical reminders (tobacco, BP, A1c, mammo, colon, flu vac).
- `README.md` — one-page table documenting expected counts per evidence type per fixture, so a regression in counts is human-readable in test output.

If `multi_comorbid.sql` from Track 7 #1's spec already covers the 75-year-old case (Track 7 #1 ships its own profile JSON-driven fixture), reuse that fixture's data shape via `\copy` or `INSERT` references rather than duplicating SQL. Coordinate with Track 7 #1 if both ship in the same window.

### Step 1.7 — Tests

#### `EvidenceSourceInterfaceContractTest.php`
- For every `EvidenceSourceInterface` implementation registered in `EvidenceSourceFactory`, assert `assemble()` returns the locked array shape (use `array_keys` enumeration and PHPStan-level shape check). In Phase 1 the only live implementation is `EvidenceAssembler`; the test still runs against it.
- Assert `assembleForPatient()` returns a non-null `EvidenceBundle` for a known fixture pid.

#### `EvidenceSourceFactoryTest.php`
- Default flag returns `EvidenceAssembler`.
- `COPILOT_EVIDENCE_SOURCE=sql` returns `EvidenceAssembler`.
- `COPILOT_EVIDENCE_SOURCE=fhir` returns `FhirEvidenceSource` (stub).
- Unknown value (`COPILOT_EVIDENCE_SOURCE=garbage`) logs a warning and falls back to `sql`. Use a `BufferLogger`-style PSR-3 fake to assert the warning was logged with `received` and `valid_values` context.
- `lastResolved()` reflects the resolved value of the most recent `forPatient()` call.

#### `EvidenceSourceFactoryTelemetryTest.php`
- Enumerate that `lastResolved()` only ever returns a value from the closed set `{sql, fhir}`. Property-style: for 100 random env values, the resolved string is always one of the two valid values.
- This is the PHI-clean enumeration test referenced in the Track 1 spec.

#### `KnownLossyFieldsTest.php`
- Assert the entries list is non-empty.
- Assert each entry has all five fields populated (no empty strings).
- Assert the `allergies[*].severity` entry exists (canary for the canonical lossy mapping).

#### `DualAdapterParityTest.php` (integration)
- Skeleton with `markTestSkipped("FHIR adapter ships in Track 2")` for the FHIR side.
- Run the SQL adapter against each of the 5 fixtures, assert the bundle is well-formed (non-null, has all expected slices).
- Reserve the parity-compare path for Track 2 to fill in.

### Step 1.8 — Telemetry allowlist update

In `src/ClinicalCoPilot/Service/CoPilotService.php`, locate `isAllowedTelemetryKey()` (around line 1062 per TaskQueue.md). Add `'openemr.copilot.evidence_source'` to the allowed-prefix logic. The existing prefix `openemr.copilot.` already covers it — verify with the existing PHI canary test (`tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php`) and add an explicit positive test entry for `'openemr.copilot.evidence_source'`.

In Phase 1, the factory's `lastResolved()` accessor is wired but no production code path tags the span yet — that happens in Phase 2.2 (REST consumer is the first to consume the factory).

### Step 1.9 — Verification (run from repo root via Docker)

```bash
# Inside docker/development-easy/ — if not, prepend the path
docker compose exec openemr /root/devtools unit-test
docker compose exec openemr /root/devtools api-test
composer phpstan          # full codebase, level 10, zero new baseline entries
composer phpcs
```

All four must pass green. Coverage delta must be ≥ 0 (Phase 1 adds tests only; existing tests are untouched).

### Step 1.10 — Phase 1 commit

```
feat(copilot/evidence): add EvidenceSourceInterface + factory + FHIR stub + lossy registry (Phase 1)

Track 1 Phase 1 — declare the interface, retrofit EvidenceAssembler to
implement it, ship FHIR stub + factory + KNOWN_FHIR_LOSSY_FIELDS
registry, scaffold the parity rig + 5 named fixtures. Zero call-site
changes; existing tests pass unchanged. Feature flag
COPILOT_EVIDENCE_SOURCE=sql|fhir (default sql) is wired but no
production path consumes it yet — that's Phase 2.

Refs: docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md
Assisted-by: Claude Code
```

---

## PHASE 2 — swap each call site to the factory, one commit per swap

Each Phase 2 commit is independently revertable. The flag stays `sql` throughout — no production behavior change. Verification after each commit: full test suite green.

### Phase 2.1 — Test call site (lowest blast radius first)

**File:** `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php` line ~105.

- Widen `TestablePostVisitSummaryAgent` ctor parameter from `EvidenceAssembler` to `EvidenceSourceInterface`.
- At the test call site, replace `new EvidenceAssembler($clock, new NullLogger())` with construction via `EvidenceSourceFactory::forPatient($pid)` (test instantiates a factory with the same clock + null logger).
- Run `docker compose exec openemr /root/devtools unit-test` — green.

Commit:
```
refactor(copilot/evidence): swap test call site to EvidenceSourceFactory (Phase 2.1)

Lowest-blast-radius call site swapped first per Track 1 spec sequencing.
TestablePostVisitSummaryAgent now accepts EvidenceSourceInterface.

Assisted-by: Claude Code
```

### Phase 2.2 — REST controller call site

**Files:**
- `src/ClinicalCoPilot/Controller/CoPilotRestController.php` line ~85.
- `src/ClinicalCoPilot/Service/CoPilotService.php` (constructor parameter widens to `EvidenceSourceInterface` here, since this is the first non-test consumer).

- Widen `CoPilotService` ctor: `EvidenceSourceInterface $evidenceSource` (rename param from `evidenceAssembler` if it would help readability — but only in this commit, and only at the constructor; existing internal uses of the param remain identical because the interface methods match the assembler's public surface).
- At the REST controller call site, replace `new EvidenceAssembler($clock, $logger)` with `$evidenceSourceFactory->forPatient($pid)`. Construct the factory inline at the call site (mirrors the existing pattern of constructing the assembler inline).
- After construction, tag the active span with `openemr.copilot.evidence_source = $factory->lastResolved()`. Use the existing `setSafeCurrentSpanAttributes` pattern in `CoPilotService` — the attribute is allowlisted from Step 1.8.
- Run `docker compose exec openemr /root/devtools api-test` — green.

Commit:
```
refactor(copilot/evidence): swap REST controller call site to factory + widen CoPilotService ctor (Phase 2.2)

Track 1 Phase 2.2 — REST surface migrates to EvidenceSourceFactory.
CoPilotService constructor now accepts EvidenceSourceInterface (was
EvidenceAssembler concretely). Span attribute openemr.copilot.evidence_source
emitted on briefing/clarify spans, value sql in v1 default.

Assisted-by: Claude Code
```

### Phase 2.3 — AJAX briefing/clarify call site

**File:** `interface/patient_file/summary/clinical_copilot_ajax.php` line ~165.

- Replace `new EvidenceAssembler($clock, $logger)` with `$evidenceSourceFactory->forPatient($pid)`.
- `CoPilotService` ctor type already widened in 2.2 — no constructor change here.
- Tag the active span with `openemr.copilot.evidence_source` per the same pattern as 2.2.
- Manual smoke: hit `/interface/patient_file/summary/clinical_copilot_ajax.php?action=briefing` against a fixture pid; verify the response is byte-identical to pre-2.3 behavior on the SQL flag.
- Run full test suite: `docker compose exec openemr /root/devtools clean-sweep-tests` — green.

Commit:
```
refactor(copilot/evidence): swap AJAX briefing call site to factory (Phase 2.3)

Track 1 Phase 2.3 — AJAX briefing/clarify hot path migrates to
EvidenceSourceFactory. Behavior unchanged on default sql flag.

Assisted-by: Claude Code
```

### Phase 2.4 — AJAX post-visit call site

**Files:**
- `interface/patient_file/summary/clinical_copilot_ajax.php` line ~383.
- `src/ClinicalCoPilot/PostVisit/PostVisitSummaryAgent.php` (constructor parameter widens to `EvidenceSourceInterface`).

- Widen `PostVisitSummaryAgent` ctor.
- Replace the AJAX call site's `new EvidenceAssembler(...)` with `$evidenceSourceFactory->forPatient($pid)`.
- Tag the active span with `openemr.copilot.evidence_source`.
- Manual smoke: hit the post-visit AJAX path; verify response unchanged on default flag.
- Run full test suite — green.

Commit:
```
refactor(copilot/evidence): swap AJAX post-visit call site to factory (Phase 2.4)

Track 1 Phase 2.4 — final call site migrates. PostVisitSummaryAgent
constructor now accepts EvidenceSourceInterface. With this commit,
all four direct-instantiation sites of EvidenceAssembler are replaced
by the factory.

Assisted-by: Claude Code
```

---

## DEFINITION OF DONE (verbatim from FHIR_TOMORROW_HANDOFF.md, with Track 1 specifics)

Track 1 is done when ALL of:

1. **Code merged to master, behind off-by-default feature flag.** `COPILOT_EVIDENCE_SOURCE` defaults to `sql`. The `fhir` value executes the stub which throws — this is intentional in v1 and is the gate Track 2 unblocks.
2. **Unit + integration + parity tests green; coverage delta ≥ 0.** Run `docker compose exec openemr /root/devtools clean-sweep-tests`.
3. **Field-level parity tests where the track touches read/write paths (with `KNOWN_FHIR_LOSSY_FIELDS` registry entries for any lossy mapping).** `DualAdapterParityTest` ships scaffolded with the FHIR side skipped; 5 entries seeded in the registry; CI rule wiring is pre-built (parity test FAILS if a future commit introduces a divergence not in the registry).
4. **Telemetry — Langfuse spans + OTel traces emitting for new code paths.** Span attribute `openemr.copilot.evidence_source` emitted on every briefing/clarify/post-visit span. PHI-clean (closed set `{sql, fhir}`). Verified by `EvidenceSourceFactoryTelemetryTest`.
5. **Documentation — `ARCHITECTURE.md` + `COVERAGE_MATRIX.md` updated.** **DEFERRED PER ORCHESTRATOR INSTRUCTION:** the user has instructed that ARCHITECTURE.md edits only happen after full regression passes green AND the behavior is 100% verified working. Track 1 implementation must NOT modify `ARCHITECTURE.md` in the implementation commits. After full regression confirms Track 1 is green, the orchestrator will surface a follow-up task to update `ARCHITECTURE.md` and `COVERAGE_MATRIX.md` in a separate commit. Do NOT edit ARCHITECTURE.md in this work.
6. **Smoke-tested on Railway with screenshot or video evidence.** Deploy the merged Track 1 to Railway; trigger one briefing on PID 7 with `COPILOT_EVIDENCE_SOURCE` unset; capture screenshot of the panel + Langfuse trace showing `evidence_source=sql`. Toggle to `COPILOT_EVIDENCE_SOURCE=fhir` and confirm the stub-thrown LogicException is handled cleanly by the existing fallback path (no 500 visible to user; verifier returns `CannotAnswer`).
7. **Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`.** Run 20 briefings each at flag=sql and flag=unset (effectively sql), record p50/p95 latency for both. Expected: equivalent within noise. **Adding to docs/copilot-observability.md is NOT an ARCHITECTURE.md edit and is in scope.**
8. **Code review: 1 approval; 2 for safety-critical files.** `EvidenceSourceInterface` IS safety-critical (per FHIR_TOMORROW_HANDOFF.md). Require 2 approvals on the Phase 1 PR. Phase 2 PRs are 1-approval each (call-site swaps, no interface changes).
9. **Rollback validated by flipping the feature flag off.** Set `COPILOT_EVIDENCE_SOURCE=sql` (or unset) and reload PHP-FPM on Railway. Confirm behavior identical to pre-Track-1. The factory falls back to `EvidenceAssembler`.
10. **Risk-register entry closed or carried with explicit status.** Update `docs/COPILOT_FHIR_RISK_REGISTER.md` row #10 (direct-instantiation refactor risk) to `mitigated` with this commit hash. Row #1 (lossy mapping registry) and #2 (reminders gap) remain `open` because Track 2 is needed to actually exercise them.

---

## RETURN CONTRACT (subagent → orchestrator)

When work is complete, report (under 600 words):

1. **Phase 1 commit SHA + diff summary** — files changed, line counts.
2. **Phase 2 commit SHAs** (4 of them) + per-commit diff summary.
3. **Verification command outputs** (paste verbatim, last 30 lines each):
   - `docker compose exec openemr /root/devtools unit-test`
   - `docker compose exec openemr /root/devtools api-test`
   - `composer phpstan` (last 30 lines including the summary line)
   - `composer phpcs`
4. **DoD checklist** — for each of the 10 criteria above, mark `done | deferred | blocked` with one-sentence justification. Items 5 (ARCHITECTURE.md) and 6 (Railway smoke) are explicitly deferred to the orchestrator — mark them `deferred`.
5. **Deviations** — any step you executed differently from the prompt above, with rationale. If there are zero deviations, write "no deviations."
6. **Open questions for the orchestrator** — anything that surfaced during implementation that needs orchestrator judgment before the work merges.

Do NOT push, do NOT open a PR, do NOT modify `ARCHITECTURE.md`, do NOT relitigate locked decisions.

## SUBAGENT PROMPT — copy from above ↑
