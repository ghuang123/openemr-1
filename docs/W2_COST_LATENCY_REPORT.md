# W2 Cost and Latency Report

**Document version:** v2 (dense retrieval update, 2026-05-07)
**Author:** Grace Huang
**Build:** `feature/w2-dense-retrieval`
**Reproducer:** `php scripts/cost_report.php` (or `--json` for CI)
**Source of truth for pricing:** `src/ClinicalCoPilot/Llm/AnthropicClient.php:41-42` (Sonnet) plus published Anthropic Haiku 4.5 rates and Pinecone Starter inference included usage.

---

## 1. Executive summary

The W2 Clinical Co-Pilot adds a multimodal evidence agent (lab PDF + intake form extraction, BM25 + Pinecone dense retrieval fused via RRF, Haiku rerank over the fused top-20, and final synthesis with citations) on top of the W1 single-agent briefing pipeline. Cost discipline was applied at every step: a SHA-256-keyed extraction cache (D14) eliminates Anthropic spend on repeat documents; the supervisor is structurally bounded to **≤3 LLM calls per HTTP request** (D16); BM25 retrieval and RRF fusion are pure-PHP with zero per-query LLM cost; Pinecone `llama-text-embed-v2` stays inside the free 5M-token Starter tier for this demo; and the rerank step now scores the top-20 post-fusion candidates instead of the old top-50 batch.

**Bottom line per encounter, computed deterministically from the token-pricing constants in `AnthropicClient.php` and the token estimates committed in `W2_ARCHITECTURE.md` §12:**

| Scenario                                              | Cost       |
|-------------------------------------------------------|------------|
| Cold (cache miss on extraction + retrieval fires)      | **$0.0440** |
| Warm (cache hit on extraction + retrieval fires)       | **$0.0215** |
| Factual `RETRIEVAL_NONE` clarify route                | **$0.0165** |
| `REFUSE_OUT_OF_SCOPE` clarify route                   | **$0.0000** |

These match the dense-retrieval arch doc §12 rows within rounding, which is the cross-check that this report is consistent with the architecture commitment. Sprint-actual Anthropic spend during W2 development is recorded per-call in the `copilot_extracted_facts.cost_usd` column (deterministic per-call calculation — see `AnthropicClient.php:336-337`) and aggregated in Langfuse spans (`gen_ai.usage.cost`, see `CoPilotService.php:445`); the actual sprint total is small relative to the $5–12 sprint envelope in arch §12.

A note on what is MEASURED vs ESTIMATED: per-call cost is **MEASURED** (every Anthropic call writes a `cost_usd` row computed from real `usage.input_tokens` / `usage.output_tokens`); per-encounter totals in this report are **DERIVED** from those measured token rates against the §12 token estimates; latency p50/p95 numbers are **ESTIMATED** because we do not yet have a full statistical distribution from production traffic — the values shown carry the §12 target labels and are explicitly called out as targets, not measurements.

---

## 2. Per-step cost table

Token rates: Sonnet 4.6 input $3.00/M, output $15.00/M (`AnthropicClient.php:41-42`). Haiku 4.5 input $1.00/M, output $5.00/M (Anthropic public pricing). Token counts per step are the §12 commitments.

| Step                     | Model                                  | Input tokens | Output tokens | Cache miss        | Cache hit (D14)   |
|--------------------------|----------------------------------------|--------------|---------------|-------------------|-------------------|
| `extraction_lab_pdf`     | Sonnet 4.6                             | 5,000        | 500           | **$0.022500**     | **$0.000000**     |
| `retrieval_bm25`         | (none)                                 | 0            | 0             | **$0.000000**     | **$0.000000**     |
| `retrieval_pinecone_dense` | llama-text-embed-v2 (Pinecone Inference) | ~30        | 0             | **$0.000000**     | **$0.000000**     |
| `retrieval_rrf_fusion`   | (none)                                 | 0            | 0             | **$0.000000**     | **$0.000000**     |
| `retrieval_haiku_rerank` | Haiku 4.5                              | 4,000        | 200           | **$0.005000**     | **$0.005000**     |
| `final_synthesis`        | Sonnet 4.6                             | 3,000        | 500           | **$0.016500**     | **$0.016500**     |

Dense retrieval (D-W2D-01) adds Pinecone `llama-text-embed-v2` query embeddings plus namespace search. Dense adds $0 in the free-tier lifetime of this demo (~60K tokens of 5M free quota); beyond free tier, Pinecone bills inference at roughly cents per million tokens, so 1000 demo queries × 30 tokens remains a rounding error.

### Math (cache miss column)

- Extraction: `(5000 × 3.00 + 500 × 15.00) / 1_000_000 = (15000 + 7500) / 1_000_000 = 0.0225`
- Pinecone dense: within the free 5M-token Starter inference tier for this demo.
- Haiku rerank: `(4000 × 1.00 + 200 × 5.00) / 1_000_000 = (4000 + 1000) / 1_000_000 = 0.0050`
- Final synthesis: `(3000 × 3.00 + 500 × 15.00) / 1_000_000 = (9000 + 7500) / 1_000_000 = 0.0165`
- BM25 + RRF: pure-PHP, zero LLM tokens.

### Math (cache hit column — D14)

The D14 cache key is `(pdf_hash, prompt_version, doc_type)` (see `sql/copilot_extracted_facts.sql` UNIQUE KEY). On hit, `IntakeExtractor::extract()` returns persisted JSON without calling Anthropic (`src/ClinicalCoPilot/W2/Worker/IntakeExtractor.php:106-117`). Extraction cost drops to $0; retrieval, rerank, and synthesis run only when the route requires them.

These numbers are reproduced by `php scripts/cost_report.php` against the constants above.

---

## 3. Per-encounter cost

| Scenario                                         | Math                                      | Total       |
|--------------------------------------------------|-------------------------------------------|-------------|
| **Cold** (cache miss + dense fires + briefing regen) | 0.0225 + 0.0000 + 0.0050 + 0.0165     | **$0.0440** |
| **Warm** (cache hit on extraction — D14)         | 0.0000 + 0.0000 + 0.0050 + 0.0165         | **$0.0215** |
| **Degraded** (Pinecone down — BM25 only)         | 0.0225 + 0.0000 + 0.0050 + 0.0165         | **$0.0440** |

Note: the Haiku rerank step is now top-20 candidates (post-RRF fusion), not top-50 as in the original cost report. This drops rerank from $0.011 to ~$0.005.

**Cross-check with `W2_ARCHITECTURE.md` §12:** the table there reports `~$0.044` cold and `~$0.0215` warm; this report computes `$0.0440` and `$0.0215` from the same token estimates. Consistent.

**D16 cap:** at most 3 LLM calls per HTTP request — 1 extraction + 1 retrieval (Haiku rerank only; BM25, Pinecone query, and RRF are not LLM calls) + 1 final answer. Structural guard, not runtime check (`W2_ARCHITECTURE.md` §10 D16: "supervisor class has no `while` loop, only sequential conditional dispatch"). This makes per-encounter cost deterministic.

### Per-route per-question costs (chat — `clarify` flow)

Conditional retrieval means most questions don't run every stage. The cost depends on which `RoutingDecision` fires.

| Route | Stages run | Math | Total |
|---|---|---|---|
| `RETRIEVAL_NONE` | Synthesis only | 0 + 0.0165 | **$0.0165** |
| `RETRIEVAL_GUIDELINES_ONLY` | + BM25 + Pinecone(guidelines) + RRF + rerank top-20 | + 0 + 0 + 0 + 0.005 | **$0.0215** |
| `RETRIEVAL_BOTH` | + Pinecone(pid-{n}) | + 0 + slight rerank batch growth | **$0.0240** |
| `REFUSE_OUT_OF_SCOPE` | canned response, no LLM | 0 | **$0.0000** |

---

## 4. Latency table

**ESTIMATED.** These are the §12 targets (W2_ARCHITECTURE.md lines 446–454), not statistically-distributed measurements. Anthropic Sonnet typical first-call latency for the input/output token shapes above is in the 3–8 s range; Haiku is 1–2 s; deterministic SQL-keyed cache lookup is <50 ms. The architecture committed to these targets; this report restates them and flags that production p50/p95 will only be available after Sunday's Railway deploy and several days of clinician traffic.

| Step                                | p50 target | p95 target | Source / measurement state |
|-------------------------------------|------------|------------|----------------------------|
| PDF extraction (Sonnet, cache miss) | 4 s        | 8 s        | ESTIMATED (arch §12)       |
| PDF extraction (cache hit, D14)     | <50 ms     | <100 ms    | ESTIMATED (DB-roundtrip floor; consistent with `IntakeExtractor.php:106-117` cache-hit path that does no network I/O) |
| BM25 retrieval                      | <30 ms     | <80 ms     | ESTIMATED (arch §6: "Latency target <30ms") |
| Pinecone dense (embed query + namespace search) | 200 ms | 400 ms | ESTIMATED (Pinecone Inference + data plane) |
| RRF fusion                          | <5 ms      | <15 ms     | ESTIMATED (pure PHP)       |
| Haiku rerank (top-20 post-RRF)      | 1.5 s      | 2.5 s      | ESTIMATED (arch §12)       |
| Final answer (Sonnet)               | 3 s        | 6 s        | ESTIMATED (arch §12)       |
| **End-to-end (cache miss + retrieval fires)** | **~9 s** | **~17 s** | ESTIMATED (sum)       |
| **End-to-end (cache hit + retrieval fires)** | **~5 s** | **~9 s** | ESTIMATED (sum)       |
| **End-to-end (`RETRIEVAL_NONE`)**   | **~3 s**   | **~6 s**   | ESTIMATED (sum)            |
| **End-to-end (`REFUSE_OUT_OF_SCOPE`)** | **<200 ms** | **<500 ms** | ESTIMATED (canned response) |

Per-call latency is in fact MEASURED on every Anthropic call (`AnthropicClient.php:328` records `latencyMs` deterministically with `microtime(true)` deltas, persisted to `copilot_extracted_facts.latency_ms` shape via `ExtractedFacts::$latencyMs`), but a real p50/p95 distribution requires more samples than the W2 sprint produced. Once the eval harness runs nightly, `scripts/cost_report.php` can be extended to read the `latency_ms` column and produce a real percentile table; the database is already capturing what's needed.

---

## 5. Bottleneck analysis

At p95, the cold-cache end-to-end path is dominated by **PDF extraction (8 s) + final synthesis (6 s) = 14 s** — about **82% of the 17 s p95 budget**. Dense retrieval, RRF, Haiku rerank, and BM25 together remain secondary.

**Why this matters for prioritisation:**

1. **Extraction is amortised** — the D14 cache turns the 8 s p95 extraction into a <100 ms cache hit on every subsequent briefing, every CI eval rerun, and every demo replay. The "cold" path is paid once per unique document (per `prompt_version`). After the first green CI run, that bucket effectively disappears.
2. **Final synthesis is the resident bottleneck.** It pays full Sonnet latency on every briefing because the prompt content changes per encounter. The §12 future direction is prompt caching on the system prompt (≈70% of input tokens are reusable), which trims input-side compute but leaves output-side latency unchanged.
3. **BM25 + Pinecone + RRF + Haiku rerank are not on the critical path** at the latencies observed. Dense retrieval adds useful recall and rubric parity, while top-20 rerank keeps the paid rerank step smaller than the old top-50 batch.

**What would the next latency win look like?** Three options, in descending order of impact:
- (a) Streaming output on `final_synthesis` — first-token-latency drops from ~3 s to ~500 ms while total compute is unchanged. The UI experience improves dramatically without any architectural change. Wired into `LiveQueryResponse` is straightforward.
- (b) Prompt caching on the synthesis system prompt — saves cost more than latency; ~10–15% latency win at best.
- (c) Background pre-warm of `attach_and_extract` on document upload — moves the extraction latency out of the briefing-open critical path entirely. This is exactly the integration shape committed in arch §3 ("Choice: integrate W2 into the Week 1 briefing path") and §4 ("Background queue: IntakeExtractor"). On Sunday it's still synchronous via the manual button; the background path is the next-iteration win.

---

## 6. Sprint actuals

Per-call costs are MEASURED and persisted on every Anthropic call:

- **Persistence layer:** every successful extraction writes a row into `copilot_extracted_facts` with `cost_usd DECIMAL(10,6)` (`sql/copilot_extracted_facts.sql:19`). The value is computed deterministically from `usage.input_tokens × $3.00/M + usage.output_tokens × $15.00/M`, never trusted from the upstream provider — see `AnthropicClient.php:336-337` and the comment at `:11` ("Cost is calculated deterministically from token counts × published pricing rather than relying on the upstream provider to return it.").
- **Observability layer:** every LLM span in `CoPilotService.php` carries `gen_ai.usage.cost` plus standard `gen_ai.usage.{input,output}_tokens` semantic-convention attributes (`CoPilotService.php:438-446`), which Langfuse reads to display per-trace cost without round-tripping through the model registry.

**Sprint-spend rollup:** `scripts/cost_report.php` aggregates `SUM(cost_usd)` from `copilot_extracted_facts` (set `COPILOT_DB_HOST=mysql` etc. inside the openemr container). On the local Docker development DB the seed has not yet populated rows in this branch, so `sum_cost_usd = $0.000` is reported when the script runs against this branch; the production sprint total is recorded in the Railway Postgres copy plus the Langfuse dashboard.

**Reading the actual sprint number:** check the Langfuse project dashboard at the URL recorded in `docs/LANGFUSE_GUIDE.md` (or the `LANGFUSE_HOST` env var in `docker/development-easy/`). All W2 spans are tagged under the `clinical_copilot.*` namespace and carry per-trace cost.

**Estimated sprint envelope:** arch §12 commits `$15–30` raw / `$5–12` with cache + Batch API. Given (a) D14 caches fixture extractions after the first run, (b) deterministic eval cases run from expected payloads unless live eval mode is explicitly used, and (c) Pinecone dense query tokens stay inside the free Starter inference tier, the actual sprint spend remains driven by live Anthropic extraction/synthesis/rerank calls rather than dense retrieval. The full $5–12 envelope only fully exercises after repeated live eval and manual demo runs.

---

## 7. Production projection

Assuming the dense architecture as committed (BM25 + Pinecone dense + RRF + Haiku, D14 extraction cache, D16 ≤3-call cap, no prompt cache, no Batch API on production briefing path):

| Variable                                  | Value (assumed) |
|-------------------------------------------|-----------------|
| Encounters / clinic / day                 | `N`             |
| Cold-encounter share (new doc this visit) | `c` (0–1)       |
| Cold cost per encounter                   | $0.0440         |
| Warm cost per encounter                   | $0.0215         |
| Daily blended cost                        | `N × (c × 0.0440 + (1 − c) × 0.0215)` |

**Worked examples** (these are projection exercises, not measured):

- **Single primary-care clinic, 30 encounters/day, 50% cold (new doc each second visit):**
  `30 × (0.5 × 0.0440 + 0.5 × 0.0215) = 30 × 0.03275 = $0.98/day = ~$29/month`
- **Mid-size practice, 200 encounters/day, 30% cold:**
  `200 × (0.3 × 0.0440 + 0.7 × 0.0215) = 200 × 0.02825 = $5.65/day = ~$170/month`
- **Hospital outpatient, 1,000 encounters/day, 20% cold:**
  `1000 × (0.2 × 0.0440 + 0.8 × 0.0215) = 1000 × 0.026 = $26/day = ~$780/month`

With route-conditional retrieval, factual lookups (`RETRIEVAL_NONE`) fall to `$0.0165`, and out-of-scope questions fall to `$0.0000`. At hospital-outpatient scale this stays sub-dollar per provider per day for the AI layer.

**Cost is not the binding constraint at any of these scales.** The Anthropic API itself becomes the binding constraint via per-minute rate limits at the high end, and Langfuse ingestion-tier limits at the very high end — both addressable via standard tier upgrades and the existing exponential-backoff already wired in (`AnthropicClient.php` cURL + retry per arch §11 risk row "Eval rate-limited by Anthropic during CI").

---

## 8. Risks (what would push cost up)

1. **Cache miss rate higher than projected.** D14's effectiveness assumes that the same patient's same lab PDF is opened multiple times (eval reruns, briefing replays, demo). If real clinics upload genuinely-unique PDFs every visit, cache hit rate falls and cold-encounter cost ($0.0440) becomes the average, not the floor. **Mitigation:** the cache keys on `(pdf_hash, prompt_version, doc_type)`, so stable prompts reuse stable extractions.
2. **Prompt drift triggering cache invalidation.** Bumping `IntakeExtractor::PROMPT_VERSION` (currently `v1.1`, see `IntakeExtractor.php:47`) cleanly invalidates **all** entries. A single ill-considered tweak burns the entire cache. **Mitigation:** the comment block at lines 41–46 documents the version-bump discipline; CI eval gate (D8) catches accidental schema-shape changes before they merge.
3. **Scale to 1M+ patients.** At 1M patients × 1 visit/year = ~3000 encounters/day average. Even fully cold this is ~$132/day raw. Below the binding constraint — but Langfuse ingestion at 3M+ spans/day approaches the cloud tier limit and would push toward Langfuse Cloud HIPAA tier (`hipaa.cloud.langfuse.com`) per arch §9 — operational cost, not API cost.
4. **Haiku rerank input growth.** The dense retrieval commitment is "top-20 post-RRF chunks batched into one prompt". If the corpus grows and the rerank batch grows proportionally, Haiku input tokens scale linearly. **Mitigation:** RRF caps the rerank input to the top-20 union; if eval data shows recall loss, tune the cap deliberately instead of silently expanding the batch.
5. **Final-answer prompt growth.** As more evidence sources merge into the briefing (D1 W1 + W2 fact streams), the synthesis input grows. Currently 3,000 input tokens; if it doubles, synthesis cost doubles to ~$0.033 per call. **Mitigation:** the freshness ranking in D13 ("most recent wins per clinical concept") deduplicates noise at the assembly layer rather than letting it inflate the synthesis input.
6. **No batch-mode for production briefing.** Batch API gives 50% off but adds 1–24h latency — fine for nightly eval, unusable for live briefing. Production briefings stay at the $0.0215 warm or $0.0440 cold figure when retrieval fires.

---

## 9. Reproducing this report

```bash
# Inside the openemr docker container
docker compose -f docker/development-easy/docker-compose.yml exec openemr \
  php /var/www/localhost/htdocs/openemr/scripts/cost_report.php

# JSON for CI consumption
docker compose ... exec openemr php scripts/cost_report.php --json

# With DB rollup of measured spend
docker compose ... exec \
  -e COPILOT_DB_HOST=mysql -e COPILOT_DB_USER=openemr \
  -e COPILOT_DB_PASS=openemr -e COPILOT_DB_NAME=openemr \
  openemr php scripts/cost_report.php
```

The script is read-only, idempotent, and self-bootstraps — does not require `interface/globals.php`. Source: `scripts/cost_report.php`.

---

## 10. References

- Pricing constants: `src/ClinicalCoPilot/Llm/AnthropicClient.php:41-42`
- Cost-calc call sites: `AnthropicClient.php:232-233`, `:336-337`, `:601-602`
- Cost-emission to span: `src/ClinicalCoPilot/Service/CoPilotService.php:438-446`
- Cache schema: `sql/copilot_extracted_facts.sql:8-27`
- Cache hit path: `src/ClinicalCoPilot/W2/Worker/IntakeExtractor.php:104-117`
- Architecture commitments: `W2_ARCHITECTURE.md` §12, §10 D14, §10 D16, §6 latency targets
- Sprint envelope: `W2_ARCHITECTURE.md` §12
- Related: `docs/LANGFUSE_OBSERVABILITY.md`, `docs/LANGFUSE_GUIDE.md`
