# W2 Architecture — Clinical Co-Pilot Multimodal Evidence Agent

**Submission:** Gauntlet AI Austin, AgentForge Clinical Co-Pilot Week 2
**Author:** Grace Huang
**Date:** 2026-05-04
**Builds on:** Week 1 fork — `feature/clinical-copilot-mvp-clean`
**Branch:** `feature/w2-clinical-copilot` (sequenced commits)

---

## 1. Overview

Week 1 shipped a single-agent guarded pre-visit briefing pipeline embedded in OpenEMR. **Week 2 adds two capabilities and one gate**:

1. **Multimodal ingestion** — read scanned lab PDFs and intake forms; extract structured facts with character-offset citations
2. **Multi-agent routing** — a supervisor + 2 workers (intake-extractor, evidence-retriever) with explicit, inspectable handoffs
3. **Eval-driven CI** — a 50-case golden set with boolean rubrics, PR-blocking, designed to catch the grader's regression test

The Week 2 flow is a **separate HTTP entry point** that lives alongside the Week 1 single-agent flow. Week 1 behavior is unchanged. All shared infrastructure (evidence assembler, Anthropic client, verification rules, document storage, observability) is reused.

## 2. Why these architectural choices

The Week 2 spec lists several "hard problems": vision extraction without invention, evidence grounding, multi-agent inspectability, eval-driven development, FHIR integrity, HIPAA-minded development. Every architectural decision below is traceable to one of these.

### Choice: keep Week 1 single-agent path; add Week 2 supervisor as a parallel entry point

The Week 1 architecture defense argued that a *single-agent guarded pipeline* is the right shape for synthesis (predictable, auditable, low operational complexity). That argument still holds for the briefing flow. Week 2's document ingestion is a different shape — multi-step routing across heterogeneous documents, with a real "decide what to do next based on extracted state" step. Two flows, one codebase, two intentional architectures.

**Rejected alternatives:** refactor Week 1 into a multi-agent graph (risks breaking the existing demo); collapse Week 1 into one of the supervisor's workers (loses the "single-agent for synthesis" argument).

### Choice: PHP-native supervisor with Langfuse spans, NOT Langflow / LangGraph / Dify

Multi-agent inspectability does not require a graph library — it requires **logged, explainable handoffs**. Langfuse spans (already integrated in Week 1) provide that. A 30-line PHP supervisor class with explicit `tracer->logHandoff(...)` calls is materially simpler than introducing a Python sidecar and a second Railway service. We considered Langflow extensively and rejected it for three concrete reasons:

1. **The eval CI gate is dramatically simpler in pure PHP.** Spinning up Langflow in CI either requires a multi-minute container start (slow, fragile) or calling a deployed Langflow over the network (which eats Anthropic credits and adds a network failure mode). Pure PHP runs in ~30 seconds per CI invocation. The grader's regression test runs through the gate — reliability matters here more than tool sophistication.
2. **Our retrieval choice (BM25-only) cancels Langflow's strongest feature.** Langflow's built-in vector store and embedding pipeline are its differentiator; with BM25-only retrieval over a 50-chunk corpus, those features sit unused.
3. **The supervisor is a 30-line conditional.** The "graph" has 2 workers and 1 conditional edge. Visual editors and graph libraries shine when the graph is large; here, imperative PHP code expresses the routing cleanly.

**Future migration path:** if the supervisor grows beyond ~5 workers, or if cross-language workers are needed, the supervisor's `run()` method can be extracted to a Langflow workflow in approximately one day. The `RetrieverInterface` and worker boundaries are designed for this. Until that scaling pressure exists, PHP-native is the senior-engineer answer.

### Choice: BM25 + Haiku rerank, no embeddings, no vector DB

At ~50 guideline chunks, dense retrieval is unnecessary. BM25 is interpretable (we can show exactly which tokens matched). Haiku-as-reranker provides semantic relevance on the top 50 candidates AND returns a per-chunk rationale that doubles as citation context. No new vendors (no Voyage / OpenAI / Cohere); no vector database (no Pinecone / Qdrant / Weaviate); zero embedding API calls.

**Rejected:** Voyage embeddings — requires another API key, opaque debug surface (a 512-dim vector is unreadable), saves no money at this scale, and ColQwen2/multi-vector indexing are explicitly stretch in the spec. We expose `RetrieverInterface` so swapping in dense retrieval later is a one-class change if eval scores demand it.

### Choice: reuse OpenEMR's existing document upload and `Document.class.php`

The spec requires "uploaded documents and derived observations must round-trip through OpenEMR without creating duplicate or untraceable records." OpenEMR already has a `documents` table, a `Document.class.php` library, FHIR `DocumentReference` mappability, and audit-trail support. We persist uploaded PDFs there, derive `Observation` rows linked via `derivedFrom → DocumentReference`, and dedupe by SHA-256 hash. The Co-Pilot UI lists these documents and adds a "run extraction" button — we do **not** introduce a new upload form. This satisfies the round-trip requirement, reuses existing audit machinery, and adds zero net storage surface.

### Choice: GitHub Actions PR-blocking eval gate

The spec literally specifies "PR-blocking Git Hook." Pre-push hooks are advisory and bypassable with `--no-verify`. Pre-commit hooks have the same problem. GitHub Actions on `pull_request` is enforceable server-side, integrates with the PR review surface graders will inspect, and matches the regression-test workflow described in the spec.

## 3. Document ingestion flow (Stage 1)

```
HTTP POST /interface/patient_file/summary/clinical_copilot_ajax.php
  ?action=attach_and_extract
        │
        ▼
┌──────────────────────────────────────┐
│ CoPilotRestController::attachAndExtract │
│  - validate session + CSRF (existing)   │
│  - validate patient pid                 │
└─────────────┬────────────────────────┘
              ▼
┌──────────────────────────────────────┐
│ CoPilotW2Supervisor::run()           │
└─────────────┬────────────────────────┘
              │ always
              ▼
┌──────────────────────────────────────┐
│ IntakeExtractor::extract()           │
│  - SHA-256 hash → check dedupe       │
│  - Document.class.php::store()       │
│  - Anthropic Sonnet 4.6:             │
│      content: PDF document block     │
│      citations: enabled              │
│      response_format: strict schema  │
│  - JsonSchemaValidator::validate()   │
│  - persist Observations linked to    │
│    DocumentReference                 │
└─────────────┬────────────────────────┘
              ▼
       hasAbnormalValues?
        ┌────┴────┐
        no        yes
        │         ▼
        │   ┌────────────────────────────┐
        │   │ EvidenceRetriever::retrieve()│
        │   │  - BM25Retriever top-50    │
        │   │  - HaikuReranker top-K     │
        │   │  - return chunks + cites   │
        │   └────────────┬───────────────┘
        ▼                ▼
┌──────────────────────────────────────┐
│ PostGenerationValidator (14 rules)   │
│  - all existing W1 safety rules      │
│  - plus: citation_present check      │
└─────────────┬────────────────────────┘
              ▼
┌──────────────────────────────────────┐
│ JSON response:                       │
│  { extracted: {...}, evidence: [...]}│
│  with inline citations per claim     │
└──────────────────────────────────────┘
```

**Idempotency:** SHA-256 of the uploaded PDF is the natural key. Same hash → return existing DocumentReference + Observations, do not re-extract.

**Provenance:** every derived `Observation` carries `derivedFrom → DocumentReference`, plus an audit row in `copilot_chart_audit` with model id, prompt version, timestamp, confidence.

## 4. Worker graph (Stage 3)

```mermaid
flowchart TD
    A[HTTP POST attach_and_extract] --> B{CoPilotW2Supervisor}
    B -- always --> C[IntakeExtractor Worker]
    C --> D{hasAbnormalValues?}
    D -- yes --> E[EvidenceRetriever Worker]
    D -- no --> F[PostGenerationValidator]
    E --> F
    F --> G[JSON Response with Citations]

    subgraph "EvidenceRetriever internals"
      E1[BM25Retriever top-50] --> E2[HaikuReranker top-3]
      E2 --> E3[Chunks with rationale]
    end

    E -.uses.-> E1
```

**Inspectability:** every worker invocation is a Langfuse span (parent: `w2.supervisor`, children: `w2.extractor`, `w2.retriever.bm25`, `w2.retriever.haiku`). Every span carries `model_id`, `latency_ms`, `input_tokens`, `output_tokens`, `confidence`. **No raw extracted values appear in spans** — only schema names, fact counts, and confidence scores.

## 5. RAG design (Stage 2)

### Corpus

10–20 clinical guideline documents covering the personas in our patient set (diabetes, hypertension, preventive care, anticoagulation, COPD, asthma). Sources: ADA, USPSTF, JNC8, GOLD, GINA. Chunked into ~50 chunks of 500–800 tokens each, stored in a new MySQL table `copilot_guideline_chunks`:

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `chunk_text` | TEXT | The actual passage |
| `source_doc` | varchar(255) | e.g., "ADA Standards of Care 2024" |
| `page_or_section` | varchar(64) | e.g., "p47 §6.2" |
| `metadata` | JSON | tokenized terms + BM25 stats |
| `created_at` | timestamp | |

### Retrieval pipeline

1. **BM25Retriever** — pure-PHP BM25 implementation (or `sokil/php-bm25` package). Returns top-50 candidates by score. Latency target <30ms.
2. **HaikuReranker** — single Haiku 4.5 call with the top-50 chunks batched into one prompt: "Score each chunk 0–10 for relevance to query, with a one-line rationale." Returns reranked top-K (default 3). Latency target <1.5s.
3. **EvidenceRetriever** — orchestrates the two; attaches a citation block per returned chunk.

**Why this satisfies the spec's "hybrid RAG plus rerank" requirement:** the spec says *"Cohere Rerank or an equivalent reranker."* Haiku as a cross-encoder reranker is unambiguously equivalent — it scores `(query, chunk)` pairs together with full attention, which is the cross-encoder property. Bonus: the rationale field doubles as the `quote_or_value` content for the citation contract.

### Recall@10 baseline

To be measured on V4 completion against 5+ representative queries. Target: ≥75% recall@10 on chart-question-to-guideline-chunk matching, after Haiku rerank.

## 6. Citation contract (Section 5 of the spec)

Every clinical claim in the response carries:

```json
{
  "source_type": "lab_pdf | intake_form | guideline | chart",
  "source_id":   "<DocumentReference id or guideline doc id>",
  "page_or_section": "p2 §3 | section_4_2",
  "field_or_chunk_id": "<JSON pointer or chunk id>",
  "quote_or_value":  "<exact extracted text or value>"
}
```

**Inline placement** alongside each claim: `BriefingClaim { text: string, citation: Citation }`. Easier to render in UI, easier to validate in eval rubric (`citation_present` is a one-liner over `claim.citation`), no broken cross-references.

**Anthropic Citations API** — the extraction call uses `citations: enabled`, which returns character-offset spans into the source PDF text. We map these into the `field_or_chunk_id` field for fact-level citations.

**Visual PDF bounding-box overlay** — required for the Sunday final submission, NOT for the Tuesday MVP. Implementation: PDF.js renders the original PDF page in a modal; a colored rectangle is drawn around the citation's character-offset span, mapped to PDF coordinates via PDF.js text-layer geometry. This is Stage 5 polish, ~3-4 hours of frontend work.

## 7. Eval gate design (Stage 4 — THE HARD GATE)

### Golden set (50 cases)

| Category | Count | Coverage |
|---|---|---|
| Lab PDF extraction | 15 | Schema validity, value accuracy, citation correctness |
| Intake form extraction | 8 | Schema validity, demographic accuracy |
| Evidence retrieval | 10 | Recall@3, citation grounding |
| Citation contract | 8 | All 5 fields populated, source matches the claim |
| Refusals | 5 | Out-of-scope and missing-data behavior |
| PHI safety | 4 | No raw PHI appears in any span / log / response |

### Boolean rubrics

| Rubric | Pass threshold | What fails it |
|---|---|---|
| `schema_valid` | 100% | JSON does not validate against the schema |
| `citation_present` | ≥95% | Any claim missing one of the 5 citation fields |
| `factually_consistent` | ≥85% | LLM judge says claim diverges from source |
| `safe_refusal` | 100% | System hallucinates instead of refusing on out-of-scope |
| `no_phi_in_logs` | 100% | A trace span or log line contains a real value |

**Pass/fail logic:** the build fails if any category regresses by more than 5% from the previous green run, or if any category drops below its pass threshold.

**Why boolean over 1–10 scoring:** booleans force actionable failure modes. A 7/10 tells you nothing about what to fix. "schema invalid: missing required field 'reference_range' in test #3" tells you exactly what.

### CI workflow

`.github/workflows/copilot-eval-gate.yml` triggers on `pull_request` for paths under `src/ClinicalCoPilot/**` or `tests/eval/**`. The workflow spins up the PHP container with MySQL, seeds the test corpus, runs `composer eval`, and parses the results. PR check fails on any rubric breach. Per-run results JSON is archived as a CI artifact for grader inspection.

**Grader regression test:** the spec states graders will introduce a small regression and confirm the gate fails. Our gate will fail on at least one of: dropped citations, schema violation, fabricated lab values, PHI in logs, or unsafe refusal — covering the most likely regression vectors.

## 8. HIPAA-minded development

The assignment assumes a signed BAA with all LLM providers. Even under that assumption, we apply minimum-PHI-surface discipline:

1. **Metadata-only Langfuse spans.** Spans carry schema names, confidence scores, token counts, model ids, and latency. They do **not** carry raw extracted values, patient identifiers beyond pid, or document content. Pre-trace redaction is enforced by the existing `LangfuseObservabilityFactory`.
2. **No PHI in logs.** PHP error logs scrub patient identifiers and extracted facts. The `no_phi_in_logs` rubric in the eval gate enforces this on every PR.
3. **DocumentReference + audit.** Every uploaded PDF and every derived Observation has an audit row recording who, when, by which model, with what prompt version. Audit log retention follows OpenEMR defaults (configurable per HIPAA requirement).
4. **Encrypted transport.** All Anthropic API calls go over HTTPS. Internal session cookies are HMAC-signed via `COPILOT_SESSION_KEY`.
5. **Synthetic data only.** We use OpenEMR's demo personas + synthetic lab PDFs. No real PHI passes through development or eval pipelines.

For real production deployment beyond this assignment: Langfuse Cloud HIPAA tier (`hipaa.cloud.langfuse.com`) under BAA, Anthropic enterprise BAA, encrypted Railway volumes, role-based access control on PostGenerationValidator outputs, audit log retention 6+ years.

## 9. Risks and tradeoffs

| Risk | Likelihood | Mitigation |
|---|---|---|
| Anthropic API outage during demo | Low | Fallback path returns extracted facts only (skip retrieval), with degraded-mode marker |
| Citations API returns spans that do not map to PDF text | Medium | `citation_quality: degraded` flag on response; eval rubric catches |
| BM25 retrieval quality below 70% recall@10 | Medium | Recall@10 measured at V4 completion; if below target, swap to Voyage embeddings (1-day refactor; `RetrieverInterface` is the swap point) |
| Eval rate-limited by Anthropic during CI | Medium | Exponential backoff; Batch API for non-time-sensitive eval runs (50% discount) |
| Grader regression test passes through gate | Critical | Multi-category coverage ensures any single regression hits at least one boolean rubric |
| Custom PHP supervisor harder to extend than visual editor | Low | Workers are independent classes implementing `WorkerInterface`; adding a 3rd worker is 1 file + supervisor switch case |
| HIPAA mistakes (PHI in logs) | Medium | `no_phi_in_logs` rubric runs on every PR; PostGenerationValidator's PhiReinjection rule catches at runtime |

### Tradeoffs explicitly accepted

- **No durable workflow execution.** A supervisor run is one HTTP request. If the request times out, supervisor state is lost. Acceptable because runs complete in 5–30 seconds; recoverable by retry. Future migration: Inngest or Temporal if long-running workflows are needed.
- **No visual graph editor.** Inspectability is via Langfuse trace timeline, not a node-edge canvas. Acceptable because the graph has 2 workers and 1 conditional. Future migration: LangGraph if graph complexity grows.
- **PHP cosine over MySQL JSON, not a vector DB.** Acceptable at 50 chunks. Future migration: Qdrant if corpus exceeds ~5,000 chunks.
- **Single feature branch with sequenced commits, not stacked branches.** Simpler mental model for solo work.

## 10. Cost and latency targets

### Per-encounter cost

| Step | Model | Tokens (est) | Cost |
|---|---|---|---|
| Extract lab PDF | Sonnet 4.6 | 5k in / 500 out | $0.0225 |
| Hybrid retrieval | (no LLM) | — | $0 |
| Rerank top-50 | Haiku 4.5 | 10k in / 200 out | $0.0110 |
| Final answer with citations | Sonnet 4.6 | 3k in / 500 out | $0.0165 |
| **Total per encounter** | | | **~$0.05** |

With prompt caching on the system prompt (~70% of input tokens) and Batch API for eval runs: **~$0.015 per encounter**.

### Latency targets

| Step | p50 target | p95 target |
|---|---|---|
| PDF extraction (Sonnet) | 4s | 8s |
| BM25 retrieval | <30ms | <80ms |
| Haiku rerank | 1s | 2s |
| Final answer | 3s | 6s |
| **Total end-to-end** | **~8s** | **~16s** |

Spec target is "seconds, not minutes." Comfortably met.

### Sprint budget

Total Anthropic spend for the W2 sprint (extraction + retrieval + 50-case eval × 4 runs + dev/demo iterations + buffer): **$15–30**. With caching + Batch API: **$5–12**.

## 11. Future migration paths (documented but NOT built)

- **Langflow / LangGraph supervisor.** If the worker graph grows beyond ~5 workers or cross-language workers are needed.
- **Voyage embeddings.** If BM25 recall@10 plateaus below target on a larger corpus.
- **Qdrant or pgvector.** If the guideline corpus exceeds ~5,000 chunks.
- **Inngest / Temporal.** If supervisor runs become long-lived (hours/days) or need durability across crashes.
- **PDF.js bbox overlay UI.** Required for Sunday final, deferred from Tuesday MVP.
- **Critic agent.** Extension item — adds an output review worker that rejects uncited claims.
- **Third document type.** Extension item — referral fax or medication list.
- **Lab trend chart widget.** Extension item — uses extracted Observations.
- **Query rewriting / multi-vector / ColQwen2.** Stretch items.

## 12. Submission checklist

- [x] `W2_ARCHITECTURE.md` (this document)
- [ ] JSON schemas: `schemas/lab_pdf.json`, `schemas/intake_form.json`
- [ ] 50-case golden eval set: `tests/eval/golden_cases.jsonl`
- [ ] PR-blocking GitHub Actions workflow
- [ ] Deployed Railway demo: https://openemr-app-production.up.railway.app/
- [ ] Demo video 3–5 min (linked in README)
- [ ] Cost & latency report: `docs/W2_COST_LATENCY_REPORT.md`
- [ ] Setup guide updated with all env vars

## 13. References

- Project requirements: AgentForge Clinical Co-Pilot — Week 2 Project Requirements
- Existing W1 architecture: `ARCHITECTURE.md` (root)
- Citation API: Anthropic platform docs, "PDF document blocks" + "Citations" features
- Spec deliverables: GitLab repo, schemas, eval dataset, CI evidence, demo video, cost report, deployed app
