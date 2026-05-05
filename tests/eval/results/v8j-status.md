# V8j status — Cost/Latency Report + Interview Cheat Sheet

**Branch:** `feature/v8j-cost-and-cheatsheet` (worktree at `.claude/worktrees/v8j-cost-and-cheatsheet`)
**Base:** `feature/w2-clinical-copilot` @ `27e1ccdbf`
**Status:** ✅ complete

## Deliverables

| File | Purpose | Lines / words |
|------|---------|---------------|
| `docs/W2_COST_LATENCY_REPORT.md` | Per-step + per-encounter cost, latency targets, bottleneck analysis, production projection, risks | 2,478 words |
| `docs/W2_INTERVIEW_CHEATSHEET.md` | D1–D22 Q&A doc + 5 common-question answers + recall card | 3,418 words (target: <4,000) |
| `scripts/cost_report.php` | Idempotent, runs without/with DB, computes per-step + per-encounter cost from `AnthropicClient` constants | (ran successfully both modes) |

## Verifications run

1. **Word count cheat sheet < 4000:** ✅ 3,418 words.
2. **All file:line citations resolve:** ✅ 18 distinct citations checked, all in-range. (One initial out-of-range fixed: `sql/copilot_extracted_facts.sql:8-29` → `:8-27`.)
3. **All D-decision references resolve:**
   - D1–D12 → `~/.claude/projects/.../memory/project_w2_architecture_decisions.md` (12/12 ✅)
   - D13–D16 → `W2_ARCHITECTURE.md` §10 (4/4 ✅)
   - D17–D22 → referenced 1–5× each in `W2_ARCHITECTURE.md` (6/6 ✅)
4. **`scripts/cost_report.php` runs without error:** ✅ both human-readable and `--json` mode tested in docker. Numbers match arch §12 ($0.0500 cold / $0.0275 warm).
5. **Markdown sanity:** code fences balanced (cost report 2, cheat sheet 0); no empty headers; logical heading hierarchy.
6. **Touched only owned files:** ✅ `docs/W2_COST_LATENCY_REPORT.md` (NEW), `docs/W2_INTERVIEW_CHEATSHEET.md` (NEW), `scripts/cost_report.php` (NEW), this status file. **Did not touch** `W2_ARCHITECTURE.md` or any source code.

## What's MEASURED vs ESTIMATED (called out in the report)

- **MEASURED:** per-call cost (deterministic from `usage.input_tokens × $3/M + usage.output_tokens × $15/M` at `AnthropicClient.php:336-337`); per-call latency (`microtime(true)` deltas at `AnthropicClient.php:328`); per-call tokens.
- **DERIVED:** per-encounter totals — multiplication of MEASURED per-call rates against the §12 token estimates.
- **ESTIMATED:** p50/p95 latency distributions (we lack the sample size; report restates §12 targets and explicitly labels them "ESTIMATED"); production scale projections (assume `c` cold-rate; report shows the math).

## Cost incurred

$0. No live LLM calls made. Script computation is local arithmetic against the published constants.

## Time

~50 min wall-clock for read + write + verify + status. Within the 90-min cap.

## Notes for Grace

- The report's pricing constants for Haiku come from public Anthropic pricing (Haiku 4.5 $1/$5 per M tokens), not from a constant in the codebase, because there is no Haiku call site yet — the Haiku rerank is slated for the Wednesday milestone (per `OVERNIGHT_BRIEF.md` lines 343–344). When Haiku lands, ideally add a `HAIKU_INPUT_COST_PER_MTOK` constant alongside the Sonnet ones in `AnthropicClient.php` and update the cost script to import from a shared pricing module.
- The "actual sprint spend" section honestly says: 0 rows in the local docker `copilot_extracted_facts` cache (V8a hadn't seeded into this branch); production sprint total lives in Langfuse. If you want a measured sprint roll-up before grading, run `scripts/cost_report.php` against the Railway DB.
- The cheat sheet's recall card (table at the end) is designed for 60-second pre-interview re-skim. The 22 tags are the load-bearing memory.
- D17–D22 are not formally enumerated in the arch doc's §10 (only D13–D16 are). The cheat sheet treats them as first-class anyway because the grader will likely ask about the structural-bucket schema (D21) and the per-fact dedup (D20), both of which are heavily defended in the arch text.
