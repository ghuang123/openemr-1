# Track 7 #1 — Implementation Prompt (Token Budget Allocator)

> **Audience:** A fresh coding subagent (Sonnet 4.6 or Opus 4.7) dispatched by the orchestrator AFTER Track 1 has fully landed (5 commits) and the user has approved Checkpoint #2.
>
> **Status:** DRAFT — pre-staged while Track 1 implementation runs in background. Orchestrator will re-verify the `CoPilotService.php` line numbers and any other Track-1-modified file references before dispatch, since Track 1's Phase 2 commits modify `CoPilotService.php`.
>
> **Source spec:** `docs/superpowers/specs/2026-05-02-track7-token-budget.md` (orchestrator distilled this spec; the subagent does NOT need to re-read the source spec for instructions — everything required is here. The spec remains the reference for any sub-question.)
>
> **Source handoff:** `docs/FHIR_TOMORROW_HANDOFF.md` (locked decisions reproduced inline below).

---

## SUBAGENT PROMPT — copy from here ↓

You are implementing Track 7 #1 of the Clinical Co-Pilot FHIR hybrid plan: a deterministic token-budget allocator that caps the chart-context block fed to the LLM at 8000 tokens (default, env-configurable via `COPILOT_CHART_TOKEN_BUDGET`). Without this allocator, multi-comorbid patients can blow past model context windows and silently degrade briefing quality. **Phase 1 evidence types CANNOT ship before this lands** — that is the gating contract.

You are NOT building Phase 1 evidence types (Track 6), the FHIR adapter (Track 2), the SMART client (Track 3), or the hybrid orchestrator (Track 5). Stay in the budget/allocator scope.

You operate on branch `feature/clinical-copilot-mvp-clean`. **Track 1 must already have landed** (Phase 1 + 4 Phase 2 commits visible in `git log`). The orchestrator confirms this before dispatch. Verify with `git log --oneline -10` and look for the 5 Track 1 commits before starting. If the 5 commits aren't present, STOP and surface the issue — Track 7 #1 depends on Track 1's `EvidenceSourceInterface` shape.

### REQUIRED READING (in order; do not skip)

1. `docs/FHIR_TOMORROW_HANDOFF.md` — locked decisions, dependency graph, DoD template.
2. `docs/superpowers/specs/2026-05-02-track7-token-budget.md` — the source spec.
3. `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` — existing chart slice methods. The allocator operates on the `EvidenceBundle` this returns.
4. `src/ClinicalCoPilot/Service/CoPilotService.php` — where the allocator gets wired in. Track 1's Phase 2 commits already widened the constructor param type to `EvidenceSourceInterface` (param name remains `$evidenceAssembler` per Track 1's named-arg-preservation rule). You will add a new `TokenBudgetAllocator` parameter to this constructor.
5. `src/ClinicalCoPilot/Llm/OpenRouterClient.php` — verify the current `max_tokens` setting and `finish_reason` handling. The allocator reduces the chart-context to fit; it does not modify LLM request shape.
6. `src/ClinicalCoPilot/Prompt/PromptRegistry.php` (or wherever `buildChartDataBlock` lives) — the consumer of the budgeted bundle. Confirm where the bundle is serialized for the LLM.
7. `tests/Tests/Isolated/ClinicalCoPilot/PostVisitSummaryAgentTest.php` — example of test patterns + isolated-test guidance from CLAUDE.md.
8. `CLAUDE.md` — coding standards. Strict types. PSR-3 logging context. PHPStan level 10. `final readonly` for value objects. Inject `ClockInterface` not `new \DateTimeImmutable()`.

### LOCKED DECISIONS (do NOT relitigate)

- **Single-tenant v1.** No per-tenant budget tuning. Single global env var.
- **R4 only.**
- **Track 7 #1 is a HARD prerequisite for Phase 1 evidence types.** Make this explicit in commit messages and the slice registry doc.
- **Determinism > precision.** No LLM-based summarization. Char-based heuristic token counter; no external tokenizer dependency.
- **Critical-tier slices are never dropped.** If even Critical alone exceeds budget, throw `BudgetExhaustedException` → `CoPilotService` routes to `VerificationStatus::CannotAnswer`. Clinical safety > LLM helpfulness.
- **Never silent mid-slice truncation.** Compression operates at row/structure level, with explicit summary rows. No `substr()` of serialized slice bodies.

### ORCHESTRATOR SIMPLIFICATIONS (relative to source spec)

Three simplifications relative to the source spec. Follow the prompt, not the spec, where they differ:

1. **Two-phase implementation** (source spec implied a single-shot wire-in). Phase 1 builds the allocator + DTOs + compressors + 75yo fixture + tests with NO wiring into `CoPilotService`. Phase 2 wires the allocator into `CoPilotService::getBriefing()` and `CoPilotService::clarify()`, one commit per method. This mirrors Track 1's pattern: Phase 1 is independently revertable; Phase 2 is the integration step. Each phase has its own verification + commit.

2. **Skip `BudgetRegistryParityTest`** (the "fail CI if `EvidenceBundle` adds a slice without a registry entry" guard test from spec §4 / failure-mode-for-unknown-slice). It's premature — there is no future slice in flight that would trigger it. Add it the first time someone actually proposes a new slice. The unknown-slice fallback (treat as `Tier::Normal`, 1% share, log warning) ships in v1; only the CI guard test is deferred.

3. **One token counter heuristic, not an interface ladder.** The spec proposed `TokenCounter` as an interface so a real tokenizer could be swapped behind it. Ship `TokenCounter` as a `final` class directly with a single `count(string): int` method. No interface in v1. Add interface when there is a second implementation. (One-of-something is not yet a contract.) The 10% safety margin is a constant, not configurable.

If a future PR review asks for the interface ladder or the parity guard test, point to this paragraph.

### FILES (concrete paths, both phases)

**New files (Phase 1):**

- `src/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocator.php` (the algorithm)
- `src/ClinicalCoPilot/Evidence/Budget/TokenBudgetConfig.php` (env-driven config; resolves `COPILOT_CHART_TOKEN_BUDGET` once at construction)
- `src/ClinicalCoPilot/Evidence/Budget/TokenCounter.php` (final class, char heuristic with 10% margin)
- `src/ClinicalCoPilot/Evidence/Budget/SliceTier.php` (unit enum: `Critical`, `High`, `Normal`)
- `src/ClinicalCoPilot/Evidence/Budget/SliceAllocation.php` (final readonly DTO)
- `src/ClinicalCoPilot/Evidence/Budget/SliceRegistry.php` (typed list of `SliceAllocation`)
- `src/ClinicalCoPilot/Evidence/Budget/SliceCompressor.php` (interface — multiple implementations exist immediately, so interface is justified)
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/AllergyCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/MedicationCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/ProblemCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/VitalsCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/LabsCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/NotesCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/ImmunizationCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/FamilyHistoryCompressor.php`
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/NullCompressor.php` (for slices that never compress: reminders, encounters)
- `src/ClinicalCoPilot/Evidence/Budget/BudgetReport.php` (final readonly DTO)
- `src/ClinicalCoPilot/Evidence/Budget/BudgetedEvidenceBundle.php` (wraps `EvidenceBundle` + `BudgetReport`)
- `src/ClinicalCoPilot/Evidence/Budget/Exception/BudgetExhaustedException.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocatorTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenCounterTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/SliceRegistryTest.php` (assert default shares sum to 1.0)
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/Compressor/AllergyCompressorTest.php` + 8 more (one per compressor)
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocatorEvalTest.php` (golden-cohort eval at 8000/4000/2000/1000)
- `tests/Tests/Fixtures/ClinicalCoPilot/MultiComorbidGeriatricFixture.php` (PHP factory)
- `tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.profile.json` (source-of-truth profile)
- `tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.sql` (DB seed; generated)
- `tests/Tools/GenerateMultiComorbidFixture.php` (regenerator script)

**Modified files (Phase 2 — TWO commits):**

- 2.1: `src/ClinicalCoPilot/Service/CoPilotService.php` — `getBriefing()` wires the allocator. Constructor gains `TokenBudgetAllocator $tokenBudgetAllocator` param. Telemetry attrs added inside the briefing span. Commit message: `feat(copilot/budget): wire allocator into briefing path (Phase 2.1)`
- 2.1 also touches the 4 ctor call sites of `CoPilotService` (briefing path):
  - `interface/patient_file/summary/clinical_copilot_ajax.php` (line ~165 — briefing)
  - `src/ClinicalCoPilot/Controller/CoPilotRestController.php` (line ~85 — REST briefing)
  - Each must construct `TokenBudgetAllocator` (with injected `TokenCounter` + `TokenBudgetConfig` + `Clock` + `Logger`) and pass it.
- 2.2: `src/ClinicalCoPilot/Service/CoPilotService.php` — `clarify()` wires the allocator (using the same constructor-injected dependency). Telemetry attrs added inside the clarify span. The same 4 call sites already pass the dependency from 2.1; no further call-site changes needed. Commit message: `feat(copilot/budget): wire allocator into clarify path (Phase 2.2)`

**DO NOT MODIFY:**
- `docs/ARCHITECTURE.md` — DEFERRED per user rule (only updated after full regression green AND 100% verified).
- `docs/COVERAGE_MATRIX.md` (currently shows as M in `git status` for unrelated edits)
- `src/ClinicalCoPilot/Dto/BriefingResponse.php` (unrelated M)
- `src/ClinicalCoPilot/Dto/ClarifyResponse.php` (unrelated M)

---

## PHASE 1 — build the allocator (single commit)

Phase 1 ships zero wired-in code. Existing code paths are untouched. The allocator is constructed in tests but no production path consumes it.

### Step 1.1 — Define enums + readonly DTOs

`SliceTier.php` (unit enum):
```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

enum SliceTier
{
    case Critical;
    case High;
    case Normal;
}
```

`SliceAllocation.php` (readonly DTO):
```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final readonly class SliceAllocation
{
    public function __construct(
        public string $sliceName,
        public SliceTier $tier,
        public float $defaultShare, // 0..1
        public float $maxShare,     // ≤ 1.5 × defaultShare per spec
        public string $compressorClass, // FQN of SliceCompressor implementation
    ) {}
}
```

`BudgetReport.php` (readonly DTO; emitted as telemetry source):
```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final readonly class BudgetReport
{
    /**
     * @param array<string, int> $perSliceConsumed
     * @param list<string> $compressedSlices
     * @param list<string> $droppedSlices
     */
    public function __construct(
        public int $totalBudget,
        public int $consumed,
        public array $perSliceConsumed,
        public array $compressedSlices,
        public array $droppedSlices,
        public bool $overflow,
        public string $heuristicVersion, // e.g. "v1-chars-3.6-margin-10"
    ) {}
}
```

`BudgetedEvidenceBundle.php` wraps the trimmed `EvidenceBundle` + the report. Verification result preserved unchanged.

### Step 1.2 — `TokenCounter` (final class, no interface)

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final class TokenCounter
{
    public const VERSION = 'v1-chars-3.6-margin-10';
    private const CHARS_PER_TOKEN = 3.6;

    public function count(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }

    public function safeBudget(int $allocation): int
    {
        // 10% safety margin: compressor targets 90% of allocation
        return (int) floor($allocation * 0.9);
    }
}
```

### Step 1.3 — `SliceCompressor` interface + 9 implementations

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

interface SliceCompressor
{
    /**
     * @param array<int, array<string, mixed>> $slice
     * @return array<int, array<string, mixed>>
     */
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array;
}
```

Each compressor follows the strategy in source spec §3:
- **Allergy:** stable sort severity tier (severe → moderate → mild → unknown), then `begdate DESC`. Always keep ≥ moderate verbatim. Summarize mild as `{summary: "N additional mild allergies", count: N, agents: [...]}` with at most 5 agent names.
- **Medication:** sort high-risk-class flag (true → false), then `begdate DESC`. Drop inactive first, then non-high-risk by oldest `begdate`. `HIGH_RISK_MEDICATION_CLASSES` is a static `private const` array (anticoagulants, insulin, opioids, chemotherapy, immunosuppressants, antiarrhythmics).
- **Problem:** keep `activity=1`. Add resolved within last 12 months. Add older only if ICD-10/SNOMED links to current med/allergy (compressor receives precomputed link set from the allocator). Drop oldest resolved-and-unlinked first.
- **Vitals:** keep last 5 per measure, drop older. If still over: 3 per measure, then 1 per measure.
- **Labs:** sort `abnormal != ''` first, then `date DESC`. Keep all abnormals. Add last 3 normals per panel. Drop oldest normals first.
- **Notes:** drop oldest first. NEVER truncate a single note body further (corrupts assessment/plan continuity).
- **Immunization:** group by CVX, keep most recent per CVX. Older same-CVX → `{cvx, summary: "N additional historical since YYYY"}`. If still over: drop CVXs whose latest is > 10 years ago, oldest-first.
- **FamilyHistory:** structured columns only. Drop second-degree relatives first.
- **Null:** returns input unchanged. Used for `reminders` (already short) and `encounters` (already capped at 5).

Each compressor is a `final class implements SliceCompressor` with no constructor state. Pure functions of inputs.

### Step 1.4 — `SliceRegistry`

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor\{
    AllergyCompressor, MedicationCompressor, ProblemCompressor,
    VitalsCompressor, LabsCompressor, NotesCompressor,
    ImmunizationCompressor, FamilyHistoryCompressor, NullCompressor
};

final class SliceRegistry
{
    /** @var list<SliceAllocation>|null */
    private static ?array $slices = null;

    /** @return list<SliceAllocation> */
    public static function slices(): array
    {
        return self::$slices ??= [
            new SliceAllocation('allergies',      SliceTier::Critical, 0.12, 0.18, AllergyCompressor::class),
            new SliceAllocation('medications',    SliceTier::Critical, 0.18, 0.27, MedicationCompressor::class),
            new SliceAllocation('problems',       SliceTier::Critical, 0.18, 0.27, ProblemCompressor::class),
            new SliceAllocation('vitals',         SliceTier::High,     0.08, 0.12, VitalsCompressor::class),
            new SliceAllocation('labs',           SliceTier::High,     0.14, 0.21, LabsCompressor::class),
            new SliceAllocation('reminders',      SliceTier::High,     0.06, 0.06, NullCompressor::class),
            new SliceAllocation('encounters',     SliceTier::Normal,   0.08, 0.10, NullCompressor::class),
            new SliceAllocation('notes',          SliceTier::Normal,   0.10, 0.15, NotesCompressor::class),
            new SliceAllocation('immunizations',  SliceTier::Normal,   0.04, 0.06, ImmunizationCompressor::class),
            new SliceAllocation('family_history', SliceTier::Normal,   0.02, 0.03, FamilyHistoryCompressor::class),
        ];
    }
}
```

`SliceRegistryTest.php` asserts the default shares sum to 1.0 within float epsilon.

### Step 1.5 — `TokenBudgetAllocator`

Algorithm per source spec §2. Public API:
```php
public function allocate(EvidenceBundle $bundle, int $totalBudget): BudgetedEvidenceBundle;
```

Constructor injects `TokenCounter`, `TokenBudgetConfig`, `ClockInterface`, `LoggerInterface`. Idempotent: same input + same budget → byte-identical output. Property-based test asserts this across 100 generated inputs.

Failure modes per spec §7:
- Overflow → drop slices in fixed tier order, emit `BudgetReport.overflow=true`.
- Critical-tier exhaustion → throw `BudgetExhaustedException`.

### Step 1.6 — 75-year-old fixture

PHP factory + profile JSON + SQL seed + regenerator script. Profile per source spec §5. Patient profile (75-year-old female):
- 12 active conditions (T2DM with neuropathy, HTN, HFpEF, AFib, CKD-3b, hyperlipidemia, OA bilateral knees, GERD, hypothyroidism, depression, glaucoma, urge incontinence)
- 8 active meds (3 high-risk: warfarin, insulin glargine, oxycodone PRN) + 2 inactive
- 4 allergies (2 severe: penicillin/anaphylaxis + sulfa/Stevens-Johnson; 1 moderate; 1 mild)
- 3 years of vitals (~78 readings)
- 2 years of labs (~70 results, ~12 abnormal)
- Multiple immunizations (8 historical + 5 recent)
- 5 active clinical reminders

Regenerator script:
```bash
php tests/Tools/GenerateMultiComorbidFixture.php
# writes: MultiComorbidGeriatricFixture.php + multi_comorbid_geriatric.sql
```

CI verifies the two outputs match the committed copies (drift guard).

### Step 1.7 — Tests

- **TokenCounterTest:** known-string → known-token-count for several inputs (English, multibyte UTF-8).
- **SliceRegistryTest:** shares sum to 1.0 within `0.001`.
- **9 CompressorTests:** each compressor compresses correctly under tight budget; preserves invariants (severe allergies kept, high-risk meds kept, etc.).
- **TokenBudgetAllocatorTest:**
  - Default 8000 budget on the 75yo fixture: returns a `BudgetedEvidenceBundle` under 8000 tokens.
  - Smaller budgets (4000/2000/1000): same fixture, asserts critical invariants (severe allergies, high-risk meds, active problems all preserved).
  - Idempotence: 100 repeated runs return byte-identical output.
  - Overflow: budget=500 (impossible), `BudgetReport.overflow=true`, dropped_slices is non-empty.
  - Exhaustion: budget so small even Critical exceeds → `BudgetExhaustedException` thrown.
  - Unknown slice: bundle with unknown slice name → logs warning, treats as Normal/1%.
- **TokenBudgetAllocatorEvalTest** (the golden-cohort): runs at all 4 budget tiers (8000/4000/2000/1000) and asserts hard invariants per spec §8 risk #1.

### Step 1.8 — Verification

```bash
docker compose exec openemr /root/devtools unit-test
docker compose exec openemr /root/devtools api-test
composer phpstan          # full codebase, level 10, zero NEW baseline entries
composer phpcs
```

All four green. Coverage delta ≥ 0.

### Step 1.9 — Phase 1 commit

```
feat(copilot/budget): add TokenBudgetAllocator + 9 compressors + 75yo fixture (Phase 1)

Track 7 #1 Phase 1 — deterministic token-budget allocator with three-tier
slice registry (Critical/High/Normal), 9 per-slice compressors (8 strategies
+ NullCompressor), char-based heuristic counter (4 chars/token + 10%
safety margin, no external tokenizer dependency), and a 75-year-old
multi-comorbid fixture (PHP factory + JSON profile + SQL seed + regenerator).

No production code path consumes the allocator yet — that's Phase 2.
Phase 1 evidence types remain blocked from merge until both Phase 1 and
Phase 2 of this track land.

Refs: docs/superpowers/specs/2026-05-02-track7-token-budget.md
Assisted-by: Claude Code
```

---

## PHASE 2 — wire allocator into CoPilotService (TWO commits)

### Phase 2.1 — Briefing path

**File:** `src/ClinicalCoPilot/Service/CoPilotService.php` (`getBriefing()` method).

- Add `TokenBudgetAllocator $tokenBudgetAllocator` to ctor. **DO NOT rename existing params.** Add the new param at the end of the constructor signature (additive; preserves named-arg compatibility everywhere).
- Inside `getBriefing()`, after `VerificationLayer::verify()` and BEFORE `PromptRegistry::buildChartDataBlock()`:
  ```php
  $budget = $this->tokenBudgetAllocator->allocate($bundle, $this->config->chartTokenBudget());
  $this->setSafeCurrentSpanAttributes([
      'openemr.copilot.token_budget.total' => $budget->report->totalBudget,
      'openemr.copilot.token_budget.consumed' => $budget->report->consumed,
      'openemr.copilot.token_budget.compressed_slices' => implode(',', $budget->report->compressedSlices),
      'openemr.copilot.token_budget.dropped_slices' => implode(',', $budget->report->droppedSlices),
      'openemr.copilot.token_budget.overflow' => $budget->report->overflow,
      'openemr.copilot.token_budget.heuristic_version' => $budget->report->heuristicVersion,
  ]);
  if ($budget->report->overflow) {
      $this->addSafeEvent('clinical_copilot.token_budget_overflow', [...]);
  }
  $bundle = $budget->bundle; // downstream uses the budgeted bundle
  ```
- Catch `BudgetExhaustedException` and route to `VerificationStatus::CannotAnswer` per the existing fallback pattern.
- Add `'clinical_copilot.token_budget_overflow'` to `ALLOWED_EVENT_NAMES`.

**4 call sites construct CoPilotService** — must pass the new allocator:
- `interface/patient_file/summary/clinical_copilot_ajax.php` (briefing path, ~line 165 post-Track-1)
- `src/ClinicalCoPilot/Controller/CoPilotRestController.php` (~line 85 post-Track-1)
- (The post-visit and test sites at clarify/post-visit don't construct CoPilotService for the briefing path; they're handled in 2.2 if needed)

Each call site constructs `new TokenBudgetAllocator(new TokenCounter(), new TokenBudgetConfig(), $clock, $logger)` inline and passes it.

Verification: `docker compose exec openemr /root/devtools clean-sweep-tests` green. Smoke briefing on PID 7 (locally / docker), confirm Langfuse trace shows the new attributes.

Commit: `feat(copilot/budget): wire allocator into briefing path (Phase 2.1)`.

### Phase 2.2 — Clarify path

**File:** `src/ClinicalCoPilot/Service/CoPilotService.php` (`clarify()` method).

Same wiring as 2.1. Same telemetry. Same fallback. The same `$tokenBudgetAllocator` dependency from 2.1's constructor change is reused — no constructor change in 2.2; no call-site change in 2.2 (call sites already pass the dependency from 2.1).

Verification: full test suite green. Smoke clarify on PID 7.

Commit: `feat(copilot/budget): wire allocator into clarify path (Phase 2.2)`.

---

## DEFINITION OF DONE (verbatim from FHIR_TOMORROW_HANDOFF.md, with Track 7 #1 specifics)

1. **Code merged to master, behind off-by-default feature flag.** Behind `COPILOT_TOKEN_BUDGET_ENABLED` flag (default `true` is fine in v1 — it's an additive guard, not a behavior change toggle. Setting `COPILOT_CHART_TOKEN_BUDGET=999999` is the effective kill switch).
2. **Unit + integration + parity tests green; coverage delta ≥ 0.** Includes the golden-cohort eval test at 4 budget tiers.
3. **Field-level parity tests where the track touches read/write paths.** N/A for this track (no FHIR read/write touched). Document the N/A in `docs/COPILOT_FHIR_RISK_REGISTER.md` for audit.
4. **Telemetry — Langfuse spans + OTel traces emitting for new code paths.** 6 attributes + 1 event listed in source spec §6.
5. **DEFERRED per user rule:** ARCHITECTURE.md + COVERAGE_MATRIX.md updates do NOT happen in Track 7 #1 implementation. Surface as follow-up after full regression green + 100% verified.
6. **Smoke-tested on Railway with screenshot or video evidence.** DEFERRED to user.
7. **Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`.** Run 20 briefings each with allocator enabled vs `COPILOT_CHART_TOKEN_BUDGET=999999` (effectively disabled), record p50/p95. Expect: minor latency add for the allocator (deterministic char counting is cheap), much smaller chart block → faster LLM call → net p50 improvement on multi-comorbid patients.
8. **Code review.** 1 approval; 2 for safety-critical files (none in this track unless `CoPilotService.php` counts; orchestrator decides).
9. **Rollback validated by flipping the feature flag off.** Set `COPILOT_CHART_TOKEN_BUDGET=999999`. Reload PHP-FPM. Confirm behavior identical to pre-Track-7-#1.
10. **Risk-register entry closed or carried with explicit status.** Update `docs/COPILOT_FHIR_RISK_REGISTER.md` row #7 (token budget overrun) to `mitigated` with this commit hash.

---

## RETURN CONTRACT (subagent → orchestrator)

When work is complete, report (under 600 words):

1. **Phase 1 commit SHA + diff summary** — files changed, line counts.
2. **Phase 2.1 + 2.2 commit SHAs** + per-commit diff summary.
3. **Verification command outputs** (paste verbatim, last 30 lines each):
   - `docker compose exec openemr /root/devtools unit-test`
   - `docker compose exec openemr /root/devtools api-test`
   - `composer phpstan`
   - `composer phpcs`
4. **Golden-cohort eval results** — print the test output for `TokenBudgetAllocatorEvalTest` at all 4 budget tiers (8000/4000/2000/1000), one line per tier showing pass/fail + invariants preserved.
5. **DoD checklist** — for each criterion mark `done | deferred | blocked` with one-sentence justification. Items 5/6/7/8/9 explicitly deferred to orchestrator.
6. **Deviations** — any step you executed differently from the prompt above, with rationale. If zero, write "no deviations."
7. **Open questions** — anything that surfaced during implementation that needs orchestrator judgment.

Do NOT push, do NOT open a PR, do NOT modify `ARCHITECTURE.md`, do NOT relitigate locked decisions.

## SUBAGENT PROMPT — copy from above ↑
