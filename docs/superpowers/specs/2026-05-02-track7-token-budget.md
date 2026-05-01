# Track 7 #1 — Chart-Block Token Budget Allocator

**Status:** Spec — pending implementation
**Owner placeholder:** TBD
**Branch:** to-be-created off `feature/clinical-copilot-mvp-clean`
**Starting commit:** `f9ffdffcd`
**Locked decisions honored:** single-tenant v1, R4 only, Track 7 #1 is a HARD prerequisite for Phase 1 evidence types.

---

## 1. Goal

Cap the chart-context block fed to the LLM at a deterministic token budget — default 8000 tokens, env-configurable via `COPILOT_CHART_TOKEN_BUDGET` — so that multi-comorbid patients cannot blow past model context windows. Today, `EvidenceAssembler::assembleForPatient()` returns whatever the SQL queries fetch (recent caps exist on encounters, notes, and labs only) and `PromptRegistry::buildChartDataBlock($bundle)` serializes the full bundle into the user message. There is no measurement, no allocation, and no per-slice compression. As Phase 1 evidence types (immunizations, family history, expanded problem/allergy/vitals/labs windows) come online, a 75-year-old multi-comorbid patient will silently truncate against the model context window, trigger `finish_reason=length`, or push the validator into fallback mode without anyone noticing. **Phase 1 evidence types CANNOT ship before this allocator lands.** This is the gating contract.

---

## 2. Architecture

**New code path:**

- `src/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocator.php` — pure, side-effect-free allocator class.
- `src/ClinicalCoPilot/Evidence/Budget/TokenCounter.php` — deterministic char-based heuristic counter (interface + default impl).
- `src/ClinicalCoPilot/Evidence/Budget/SliceTier.php` — unit enum (`Critical`, `High`, `Normal`).
- `src/ClinicalCoPilot/Evidence/Budget/SliceAllocation.php` — readonly DTO of `(slice_name, tier, default_share, max_share, compressor_id)`.
- `src/ClinicalCoPilot/Evidence/Budget/Compressor/*` — one deterministic compressor per slice; each implements `SliceCompressor::compress(array $slice, int $targetTokens, TokenCounter $counter): array`.
- `src/ClinicalCoPilot/Evidence/Budget/BudgetReport.php` — readonly DTO returned alongside the budgeted bundle (consumed totals, per-slice usage, compressed slices, overflow flag) for telemetry.

**Wiring:**

- Constructor-inject `TokenBudgetAllocator` into `CoPilotService` as a new dependency next to `EvidenceAssembler`. Allocator runs **after** `VerificationLayer::verify()` and **before** `PromptRegistry::buildChartDataBlock()` in both `getBriefing()` and `clarify()`.
- The allocator reads the budget from a small config object (also constructor-injected) that resolves the env var at boot — never read `getenv()` from inside the allocator (deterministic-input rule).
- The allocator returns a `BudgetedEvidenceBundle` (a `VerificationBundle` wrapper that carries the `BudgetReport` alongside the trimmed underlying evidence). The verification result is preserved unchanged — compression operates on slice rows, not on flags or claims.

**Tier definitions and default percentages of total budget (sum to 100%):**

| Slice | Tier | Default share | Compressor strategy |
|---|---|---|---|
| Allergies | Critical | 12% | Severe-first; mild summarized as "N additional mild allergies" |
| Active medications | Critical | 18% | High-risk first (warfarin/insulin/opioid/anticoagulant/chemotherapy registry); inactive truncated |
| Active problems | Critical | 18% | Active + last-12-mo resolved; older only if linked to current med/allergy |
| Vitals | High | 8% | Last 5 readings per measure, drop older |
| Labs | High | 14% | Most recent abnormal first, then last 3 normals per panel |
| Reminders | High | 6% | As-is (already short, derived from `clinical_rules.php`) |
| Recent encounters | Normal | 8% | Already capped at 5; keep as-is |
| Recent notes | Normal | 10% | Already left-truncated to 400 chars; further truncate oldest first |
| Immunizations (Phase 1) | Normal | 4% | Latest-of-each-CVX + "N additional historical immunizations since YYYY" |
| Family history (Phase 1) | Normal | 2% | Structured columns only, never longtext blob |

A slice may exceed its default share if other slices are under their share — the allocator redistributes slack from low-tier under-utilizers to higher-tier over-utilizers up to a `max_share` ceiling (1.5× default share).

**Algorithm (deterministic, no randomness, no LLM call):**

1. Assemble each slice fully via existing `EvidenceAssembler` methods.
2. Count tokens per slice using `TokenCounter`.
3. Compute initial allocation per slice: `share_i × total_budget`.
4. For each slice in tier-priority order (`Critical → High → Normal`): if `tokens_i > allocation_i`, run the slice-specific compressor with `targetTokens = allocation_i`. Re-count.
5. After single pass, sum consumed tokens. If `consumed ≤ total_budget`, redistribute slack from under-utilizers (preferring same-or-lower tier) to over-utilizers up to `max_share`, then re-compress over-utilizers against the new larger allocation.
6. If still over budget after redistribution: drop the lowest-tier slice entirely, set overflow flag, emit `clinical_copilot.token_budget_overflow` event, and re-evaluate. Repeat until under budget. **Never silently mid-slice truncate.**
7. Return `BudgetedEvidenceBundle` and `BudgetReport`.

The algorithm is single-pass-with-redistribute — no convergence loop beyond the explicit drop-lowest-tier step. Bounded iterations: at most `slice_count` drops, at most one redistribute pass.

---

## 3. Per-slice compression strategies (deterministic, no LLM in compressor)

These are **pure functions of (slice contents, target token count, current date from injected ClockInterface)**. No randomness, no network calls, no LLM. Same inputs → byte-identical output.

- **Immunizations** (Phase 1): Group by CVX code. Keep the most recent administration of each CVX. Replace older same-CVX rows with a single summary row: `{cvx, summary: "N additional historical immunizations since YYYY"}` where `YYYY` is the year of the oldest dropped row. If still over allocation, drop CVXs whose last administration is > 10 years ago in oldest-first order.
- **Family history** (Phase 1): Structured columns only (`relation`, `condition`, `icd10`, `age_of_onset`, `deceased_age`). Drop any longtext narrative blob. If still over allocation, drop second-degree relatives (grandparents, aunts/uncles, cousins) before first-degree (parents, siblings, children).
- **Active problems**: Keep all `activity=1` (active) entries. Add resolved entries (`enddate within last 12 months`). Add older resolved entries only if their ICD-10 / SNOMED code links to a currently active medication or allergy (compressor receives a precomputed link set from the allocator). If still over allocation, drop oldest resolved-and-unlinked first.
- **Allergies**: Stable sort: severity tier (severe → moderate → mild → unknown), then `begdate DESC`. Always keep severity ≥ moderate verbatim. If still over allocation, summarize mild allergies as `{summary: "N additional mild allergies", count: N, agents: ["agent1", "agent2", ...]}` with at most 5 agent names.
- **Active medications**: Stable sort: high-risk-class flag (true → false), then `begdate DESC`. High-risk classes: anticoagulants (warfarin, DOACs), insulin and other antidiabetics with hypoglycemia risk, opioids, chemotherapy, immunosuppressants, antiarrhythmics. The high-risk set is a static registry constant (`HIGH_RISK_MEDICATION_CLASSES`) — extending the registry is a code change, never an LLM call. If still over allocation, drop inactive (`active=0`) meds first, then non-high-risk by oldest `begdate`.
- **Vitals**: Currently a single most-recent row. Phase 1 expands to last 5 readings per measure (BP, weight, BMI, pulse, temperature). Compressor: keep latest 5 per measure, drop older. If still over allocation, reduce to latest 3 per measure, then latest 1.
- **Labs**: Stable sort: `abnormal != ''` first, then `date DESC`. Keep all abnormal results in window. Then add the last 3 normals per panel (panel grouping by `result_text` prefix). If still over allocation, drop oldest normals first; never drop abnormals unless the entire labs slice is being dropped at the overflow step.
- **Reminders**: As-is. Already short and high-signal. No compression below allocation.
- **Recent encounters**: As-is (already capped at 5).
- **Recent notes**: Already left-truncated to 400 chars in SQL. Compressor drops oldest notes first if over allocation. Never further truncates an individual note body — that would corrupt assessment/plan continuity.

---

## 4. Implementation contract

**Public API:**

```php
namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final class TokenBudgetAllocator
{
    public function __construct(
        private readonly TokenCounter $counter,
        private readonly TokenBudgetConfig $config,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Allocates the budget across slices, compresses over-allocated slices,
     * and drops lowest-priority slices on overflow.
     *
     * Idempotent: same input + same budget → byte-identical output.
     */
    public function allocate(EvidenceBundle $bundle, int $totalBudget): BudgetedEvidenceBundle;
}
```

**Token counting heuristic (chosen):**

- Use a deterministic char-based heuristic: `tokens ≈ ceil(len(utf8_string) / 3.6)` plus a 10% safety margin applied at the per-slice budget step (i.e., compressor target is `floor(allocation × 0.9)`).
- Why this and not a real tokenizer:
  1. There is no maintained PHP port of `tiktoken` or the Kimi/Anthropic tokenizers we can audit and version-pin. The two community ports (`yethee/tiktoken`, `vanare/php-tiktoken`) are unmaintained and would themselves require a vendor lock.
  2. We need byte-identical determinism across redeploys and across model swaps (Kimi ↔ Haiku fallback). A heuristic delivers that; a model-specific tokenizer wouldn't.
  3. The cost of the 10% safety margin is bounded (we under-fill by at most 10%), and the overflow event covers the long tail.
- The `TokenCounter` is an interface so a real tokenizer can be swapped in later behind the same contract without touching the allocator.

**Idempotence guarantees:**

- Compressors operate on stable-sorted inputs (sort key documented per compressor above).
- No `rand()`, no `time()` outside the injected clock, no `array_rand()`.
- `BudgetReport` field ordering is stable.
- Property-based test (CI): `forall (bundle, budget). allocate(bundle, budget) == allocate(bundle, budget)` byte-for-byte across 100 generated inputs.

**Failure mode for unknown slice:**

If `EvidenceBundle` gains a new slice that the allocator's slice registry does not know about, the allocator logs a warning and treats the unknown slice as `Tier::Normal` with a 1% default share. CI has a guard test that fails if `EvidenceBundle` adds a slice without a corresponding registry entry — surfaces in `BudgetRegistryParityTest`.

---

## 5. Test fixture (mandatory)

**Decision: PHP factory + seed SQL hybrid.**

- **Path:** `tests/Tests/Fixtures/ClinicalCoPilot/MultiComorbidGeriatricFixture.php` (PHP factory) and `tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.sql` (seed SQL for integration tests that run against a live DB).
- **Why not Synthea:** Synthea generates probabilistic patients we cannot pin to a specific clinical profile. We need a deterministic 75-year-old with a known set of comorbidities so the allocator's eval test can assert exact preservation invariants. Synthea also adds a JVM dependency to the test toolchain we don't currently have.
- **Why not pure SQL seed:** The unit/isolated tests for the allocator must run without a database (per CLAUDE.md isolated-tests guidance). The PHP factory builds an `EvidenceBundle` directly in memory.
- **Why hybrid:** Integration tests that exercise the assembler + allocator end-to-end against MySQL need a SQL seed. Both fixtures are generated from the same source-of-truth profile JSON at `tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.profile.json` — a single regenerator script (`tests/Tools/GenerateMultiComorbidFixture.php`) writes both outputs.

**Patient profile (75-year-old female, dM stand-in):**

- 12 active conditions: T2DM with neuropathy, HTN, HFpEF, AFib, CKD stage 3b, hyperlipidemia, osteoarthritis (bilateral knees), GERD, hypothyroidism, depression, glaucoma, BPH-equivalent (urge incontinence).
- 8 active medications: warfarin (high-risk), insulin glargine (high-risk), oxycodone PRN (high-risk), metformin, lisinopril, metoprolol, atorvastatin, levothyroxine. Plus 2 inactive (discontinued lisinopril → losartan switch, discontinued NSAID).
- 4 allergies: penicillin (severe — anaphylaxis), sulfa (severe — Stevens-Johnson), shellfish (moderate), latex (mild).
- 3 years of vital readings: monthly BP, quarterly weight/BMI, quarterly pulse → 36 BP rows, 12 weight rows, 12 BMI rows, 12 pulse rows, 6 temperature rows.
- 2 years of lab orders: quarterly CMP, quarterly CBC, semiannual A1c, semiannual lipid, monthly INR (warfarin) → ~70 result rows, ~12 abnormal (elevated A1c, low eGFR, supratherapeutic INR x2, etc.).
- Multiple immunizations: 8 historical (childhood + adult), 5 recent (annual flu × 5, COVID primary + 3 boosters, pneumococcal, shingles).
- 5 active clinical reminders: A1c due, foot exam due, eye exam due, mammogram (history-of), tdap due.

**Regeneration:**

```bash
php tests/Tools/GenerateMultiComorbidFixture.php
# writes:
#   tests/Tests/Fixtures/ClinicalCoPilot/MultiComorbidGeriatricFixture.php
#   tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.sql
```

The generator is itself deterministic (seed = profile JSON contents). CI verifies the two outputs match the committed copies (drift guard).

---

## 6. Telemetry

PHI-clean — all keys are metadata-only, all values are bounded scalars or short string lists. Prefixes already allowlisted in `CoPilotService::isAllowedTelemetryKey()` (`openemr.copilot.*`).

Span attributes added on `clinical_copilot.evidence.assemble` span (extended) or a new `clinical_copilot.evidence.budget` child span — implementation choice, document in the resulting commit:

- `openemr.copilot.token_budget.total` (int) — the configured total budget for this request.
- `openemr.copilot.token_budget.consumed` (int) — actual tokens consumed by the budgeted chart block.
- `openemr.copilot.token_budget.compressed_slices` (string) — comma-joined list of slice names that were compressed (e.g., `"medications,labs,immunizations"`). Span-attribute single string for cross-exporter compatibility (Langfuse + OTel).
- `openemr.copilot.token_budget.dropped_slices` (string) — comma-joined list of slices fully dropped at the overflow step. Empty string when none.
- `openemr.copilot.token_budget.overflow` (bool) — true iff at least one slice was fully dropped.
- `openemr.copilot.token_budget.heuristic_version` (string) — currently `"v1-chars-3.6-margin-10"`. Bumped if the heuristic constants change so historical traces remain interpretable.

New event added to `ALLOWED_EVENT_NAMES` in `CoPilotService`:

- `clinical_copilot.token_budget_overflow` — emitted only when `overflow == true`. Attributes: `token_budget.total`, `token_budget.consumed`, `token_budget.dropped_slices`.

---

## 7. Failure mode

If the bundle still exceeds budget after every compressor has run at its tightest setting:

1. Drop the lowest-tier slice (Normal first, then High; never drop Critical).
2. Within a tier, drop in this fixed order: family history → immunizations → recent notes → recent encounters → labs (only if all Normal slices already dropped) → vitals (only if all Normal + non-Critical-High dropped) → reminders.
3. Re-count. Repeat until under budget.
4. Emit `clinical_copilot.token_budget_overflow` event with the final dropped-slice list.
5. Set `overflow=true` in the BudgetReport.

**Critical-tier slices (allergies, active medications, active problems) are never dropped.** If the bundle cannot fit even with only Critical slices retained, the allocator throws `BudgetExhaustedException` — which `CoPilotService` catches and routes to the existing `VerificationStatus::CannotAnswer` path (the verifier already knows how to render a safe blocked-briefing response). This is the intentional escape hatch: clinical safety > LLM helpfulness.

**Never silently truncate mid-slice.** No `substr()` of a serialized slice body. No "first N rows then `...`". Compression is always done at the row/structure level, with summary rows where applicable.

---

## 8. Risks and rollback

**Risk 1: Compression regresses clinical quality.**
- *Mitigation:* `TokenBudgetAllocatorEvalTest` is a golden-cohort test that runs the allocator on the 75-year-old fixture at multiple budget settings (8000, 4000, 2000, 1000) and asserts these invariants are preserved at every budget level:
  - All severe allergies present verbatim (no summarization).
  - All high-risk medications present verbatim.
  - All currently active problems with `activity=1` present.
  - At least the most recent abnormal result for every distinct lab panel name.
  - At least the most recent reading per vital measure type.
- The test fails CI on any regression. Eval expansion to a 5-patient cohort (the 75yo + 4 others spanning age ranges) is a follow-up but the 75yo case is mandatory at merge time.

**Risk 2: Token-count heuristic underestimates → still over context window in production.**
- *Mitigation:* 10% safety margin baked into per-slice target (compressor targets `0.9 × allocation`). Plus the overflow event with full per-slice token usage gives us production telemetry to recalibrate.
- *Tripwire:* If `openemr.copilot.token_budget.overflow == true` for >1% of briefing requests in any 24h window, page the on-call (alert spec is a follow-up under `docs/copilot-observability.md`).

**Risk 3: Compressor produces a non-serializable structure that breaks `PromptRegistry::buildChartDataBlock()`.**
- *Mitigation:* `BudgetedEvidenceBundle` constructor validates that every slice element is either the original row shape or a documented summary-row shape (`{summary: string, count: int, ...}`). `PromptRegistry::buildChartDataBlock()` gets a typed `renderSummary()` branch for summary rows. Type-tested by PHPStan at level 10.

**Risk 4: Slice tier table drifts from clinical reality (e.g., a future evidence type belongs in Critical but lands in Normal).**
- *Mitigation:* The slice-registry table is reviewed in the same PR that adds the slice. PR-template checkbox: "Slice tier assigned and justified in the spec."

**Rollback:**
- Set `COPILOT_CHART_TOKEN_BUDGET=999999` — the allocator runs but the budget is effectively infinite; no compression triggers, no slices dropped, behavior reverts to today's "send everything" path.
- Set `COPILOT_CHART_TOKEN_BUDGET=0` is rejected at config-parse time as misconfiguration.
- Set `COPILOT_TOKEN_BUDGET_ENABLED=false` — bypasses the allocator entirely. Provided as the hard kill switch for the implementation phase.

---

## 9. Definition of Done

(Copied verbatim from `docs/FHIR_TOMORROW_HANDOFF.md`.)

1. Code merged to master, behind off-by-default feature flag
2. Unit + integration + parity tests green; coverage delta >= 0
3. Field-level parity tests where the track touches read/write paths (with `KNOWN_FHIR_LOSSY_FIELDS` registry entries for any lossy mapping)
4. Telemetry — Langfuse spans + OTel traces emitting for new code paths
5. Documentation — `ARCHITECTURE.md` + `COVERAGE_MATRIX.md` updated
6. Smoke-tested on Railway with screenshot or video evidence
7. Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`
8. Code review (1 approval; 2 for safety-critical files: `VerificationLayer`, `PostVisitChartWriter`, `EvidenceSourceInterface`)
9. Rollback validated by flipping the feature flag off
10. Risk-register entry closed or carried with explicit status

**Track-7-#1-specific DoD addenda (these are clarifications of the criteria above, not extra criteria):**

- Criterion 2 includes the `TokenBudgetAllocatorEvalTest` golden-cohort test on the 75yo fixture at budgets {8000, 4000, 2000, 1000}.
- Criterion 3 is N/A for this track (no FHIR read/write path touched). Document the N/A in `COPILOT_FHIR_RISK_REGISTER.md` to keep the audit trail explicit.
- Criterion 4 telemetry: the six attributes + one event listed in §6.
- Criterion 7 benchmark: assemble + verify + budget + buildChartDataBlock latency on the 75yo fixture, before vs after.
- Criterion 9 rollback validation: `COPILOT_CHART_TOKEN_BUDGET=999999` and `COPILOT_TOKEN_BUDGET_ENABLED=false` both confirmed working.

---

## 10. Out of scope (explicit)

- **Streaming LLM responses** — separate latency-path track. The allocator caps input only; output streaming is a different bottleneck.
- **Cache pre-warming** — separate latency-path track. Today's `BriefingCache` keyed on `evidenceHash` continues to work; the budgeted bundle's hash will differ from the unbudgeted hash, so existing cache entries pre-allocator are simply cache-missed (acceptable; one-time warm-up cost on rollout).
- **LLM-based summarization of slices** — explicitly rejected. Determinism + auditability trump compression density. If we ever need LLM summarization, it lands as a separate, opt-in `LlmSliceCompressor` behind its own feature flag, never as the default.
- **Phase 2 evidence types** (social history, document references, encounter-level vitals streams) — gated on Track 7 #1 landing AND on the slice-registry being extended with documented tier + compressor for each new type. Track 7 #1 does not pre-build those compressors.
- **Cross-request budget rebalancing** — the budget is per-request. There is no shared pool, no rate-limited carry-over.
- **User-tunable per-physician budget** — single global env var for v1. Per-tenant tuning is a v2 conversation, not a v1 deliverable.

---

## Appendix A — Slice registry as code

Living in `src/ClinicalCoPilot/Evidence/Budget/SliceRegistry.php`:

```php
final class SliceRegistry
{
    /** @var list<SliceAllocation> */
    public const SLICES = [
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
```

A unit test asserts the `default_share` values sum to 1.0 (within float epsilon).

---

## Appendix B — Why Phase 1 evidence types are gated on this

Today's bundle without Phase 1 types fits comfortably in 8000 tokens for typical patients — that's why we haven't hit the wall. Adding immunizations + family history + 5-deep vitals + multi-year labs to a 75-year-old multi-comorbid patient is exactly the case that pushes us over Kimi K2's effective input window before the response. Without the allocator, Phase 1 would silently degrade quality for the patients who need the briefing most.

That is the gate. Phase 1 evidence merge is blocked until this is in production.
