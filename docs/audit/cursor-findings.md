# W2 Clinical Co-Pilot — Cursor Audit Findings

Generated: 2026-05-07T12:00:00Z (repo-local audit; timestamps are generation metadata only)  
Auditor: Cursor Agent (read-only codebase review; PHP CLI unavailable here for live retrieval CSV)

---

## Pillar 1: Routing Observability

**Status:** 🟡 YELLOW  

**Current state:** The W2 supervisor entry point is `CoPilotW2Supervisor` in [`src/ClinicalCoPilot/W2/Supervisor/CoPilotW2Supervisor.php`](src/ClinicalCoPilot/W2/Supervisor/CoPilotW2Supervisor.php). It wraps the full run in a parent Langfuse/OpenTelemetry span `w2.supervisor` and nested `trace()` calls for extractor, retriever, synthesis, and critic (`dispatch()`, lines ~96–431). Routing reasons are a **closed enum** [`RoutingDecision`](src/ClinicalCoPilot/W2/Supervisor/RoutingDecision.php): e.g. `extraction.docs_pending`, `retrieval.abnormal_values`, `retrieval.doctor_question`, `retrieval.new_extraction`, `retrieval.skipped`, `synthesis.ready_to_answer`, `critic.ran`. Handoffs are logged to PSR logs (`W2: supervisor.handoff`, `logHandoff()`) with `decision_reason`, latency, `consumes_llm`, etc. Observability is wired via `ObservabilityServiceInterface` (Langfuse factory: [`LangfuseObservabilityFactory.php`](src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php)). The legacy W1 path documents span names in [`docs/LANGFUSE_GUIDE.md`](docs/LANGFUSE_GUIDE.md) (different pipeline, not the W2 supervisor).

**Gaps:**  
- **No “intent classifier” / multi-route labels** in the NLP sense—the graph is deterministic `match` on context (abnormal labs, doctor question, new facts) per [`CoPilotW2Supervisor::dispatch()`](src/ClinicalCoPilot/W2/Supervisor/CoPilotW2Supervisor.php) (~236–241).  
- **`SupervisorRunResult.handoffs`** exists for tests/eval [`SupervisorRunResult.php`](src/ClinicalCoPilot/W2/Supervisor/SupervisorRunResult.php) but **attach/brief JSON to the physician UI does not expose** `route_taken`, `sub_agents`, or per-stage scores analogous to orchestrator debugging in the composer UI. Panel shows **`trace_metadata`** and **confidence badge** (`templates/patient/copilot/panel.html.twig` — e.g. `cp-confidence-badge`, `_renderTraceMeta`), not W2 routing enum values.  
- **Multi-intent / intent splitting:** not found—single `doctorQuestion` string only ([`SupervisorContext`](src/ClinicalCoPilot/W2/Supervisor/SupervisorContext.php)).  
- **`intent = null` / empty input:** `hasDoctorQuestion()` treats null/blank/whitespace as no question ([`SupervisorContext::hasDoctorQuestion()`](src/ClinicalCoPilot/W2/Supervisor/SupervisorContext.php) lines 84–87); retrieval routing then depends on abnormal labs / new extraction facts / skip.  
- **Supervisor-specific timeout:** no separate cap; LLM subgraph uses **`AnthropicClient` 45s timeout** ([`AnthropicClient.php`](src/ClinicalCoPilot/Llm/AnthropicClient.php) `TIMEOUT_SECONDS = 45`).

**Evidence:**  
- Supervisor + spans: [`CoPilotW2Supervisor.php`](src/ClinicalCoPilot/W2/Supervisor/CoPilotW2Supervisor.php) (e.g. line 71 `PARENT_SPAN_NAME`, 104–116 parent `trace`, 152–206 extractor `trace`, 247–277 retrieval `trace`).  
- Route labels: [`RoutingDecision.php`](src/ClinicalCoPilot/W2/Supervisor/RoutingDecision.php).  
- UI trust rail (not routing pills): [`templates/patient/copilot/panel.html.twig`](templates/patient/copilot/panel.html.twig) (grep `cp-confidence-badge`, `trace_metadata`).  
- Isolated proof of span/hierarchy: [`tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/CoPilotW2SupervisorTest.php`](tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/CoPilotW2SupervisorTest.php).

**Negative test (disabled “sub-agent”):** Workers are **hard-wired constructor deps** on `CoPilotW2Supervisor` (extractor, retriever, synthesizer, critic)—there is **no runtime feature flag** to disable one node. If **Haiku rerank** throws (`HaikuReranker` → `CoPilotException`), retrieval fails unless BM25 returned ≤ topK ([`EvidenceRetrieverWorker.php`](src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php) lines 73–79 skip rerank). On **`attach_and_extract`**, supervisor failures collapse to **`RuntimeException` → 500 ERR_INTERNAL** or **`CoPilotException` → 503** ([`clinical_copilot_ajax.php`](interface/patient_file/summary/clinical_copilot_ajax.php) ~1847–1865), not a graceful degraded routing path.

**Blocking issue:** Product-level “routing observability” for physicians/support is incomplete: **telemetry-rich backend, opaque routing in UI/API responses.**

**Smallest unblocking experiment:** Add a **PHI-safe** JSON field on W2 AJAX responses (e.g. ordered `routing_decisions: string[]` mirroring `RoutingDecision` values, plus `handoff_count` / `retrieval_skipped: bool`) and render a **collapsed “Technical details” readout** in the panel beside existing trace metadata—validate against one manual trace in Langfuse.

---

## Pillar 2: Hybrid Retrieval — Sparse + Dense + Reranker

**Status:** 🔴 RED (relative to the pillar wording “sparse + dense + reranker”) / 🟡 YELLOW if the **project canonical spec** [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md) is the source of truth (it explicitly chooses **BM25 + Haiku rerank, no embeddings** § “Choice: BM25 + Haiku rerank, no embeddings, no vector DB”).

**Current state:**  
- **Sparse (BM25):** [`BM25Retriever.php`](src/ClinicalCoPilot/W2/Retrieval/BM25Retriever.php) Okapi BM25, top-N default **50** ([`EvidenceRetrieverWorker::DEFAULT_BM25_TOP_N`](src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php)).  
- **Reranker:** [`HaikuReranker.php`](src/ClinicalCoPilot/W2/Retrieval/HaikuReranker.php)—batched structured scores 0–10 + rationale per chunk；skipped when BM25 yields ≤ **K** candidates ([`EvidenceRetrieverWorker.php`](src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php) 73–79).  
- **Dense embeddings / vector DB:** **Not implemented** in W2 code path; [`EvidenceRetrieverPort.php`](src/ClinicalCoPilot/W2/Supervisor/EvidenceRetrieverPort.php) comments that dense can swap in later. [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md) states ~**50 chunks**, **500–800 tokens** each in `copilot_guideline_chunks` (architecture doc, not runtime logging).

**Gaps:**  
- **No dense score** and no parallel sparse/dense fusion.  
- **Tracing:** Aggregate **info logs** in `EvidenceRetrieverWorker` (bm25/rerank latency, counts)—**not** Langfuse per-candidate fields for `sparse_score`, `dense_score`, `rerank_score`, `final_rank` as first-class span attributes. Each chunk exposes a **single `score`** in [`RetrievalResult::toArray()`](src/ClinicalCoPilot/W2/Retrieval/RetrievalResult.php) (BM25 score, then overwritten by rerank via `withScoreAndRationale`).  
- **Chunking at retrieve time:** not computed in code here; ingest/chunk policy is **documented** in [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md), not emitted in retrieval traces.  
- **Config flags:** No env flag found to independently disable BM25 vs dense (dense absent). Rerank effectively skipped only by **small candidate set** logic, not a config toggle.  
- **Latency budget / fallback-to-sparse:** Comment ~1.6s in [`EvidenceRetrieverWorker`](src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php) header; **no automatic fallback** if Haiku fails—throws ([`HaikuReranker.php`](src/ClinicalCoPilot/W2/Retrieval/HaikuReranker.php) 79–87).

**Evidence:**  
- Pipeline: [`EvidenceRetrieverWorker.php`](src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php).  
- Architecture (no embeddings): [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md) (grep “BM25 + Haiku”, “no embeddings”).  
- Adapter metadata gap: [`EvidenceRetrieverAdapter.php`](src/ClinicalCoPilot/W2/Supervisor/EvidenceRetrieverAdapter.php) sets `modelId: 'bm25+haiku'` but **token/cost fields are 0** at batch boundary (lines 77–89) — Haiku cost not surfaced on `EvidenceRetrievalBatch`.

**Dry-run CSV:** Not produced in this session (PHP CLI unavailable in the audit environment). To generate locally: call `BM25Retriever::retrieve()` with the corpus from [`BM25RetrieverTest::tinyCorpus()`](tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/BM25RetrieverTest.php); add Haiku scores only with API access.

**Blocking issue:** Mismatch between **audit pillar** (dense + sparse + rerank) and **implemented** BM25 + LLM rerank only; **observability for score decomposition** is mostly log-level, not trace-schema.

**Smallest unblocking experiment:** Extend `RetrievalResult`/batch JSON to retain **both** `bm25_score` and `rerank_score` (additive fields) and attach **one compact JSON summary** attribute on span `w2.retriever` (counts + top-K scores only, no PHI).

---

## Pillar 3: Citation Reliability

**Status:** 🟢 GREEN (core extraction + eval) / 🟡 YELLOW (UI normalization + guideline clicks)

**Current state:**  
- **Citation contract:** [`Citation.php`](src/ClinicalCoPilot/W2/Dto/Citation.php)—five fields, validates `source_type` enum + non-empty strings; throws `DomainException` on invalid payloads.  
- **Schema enforcement:** [`JsonSchemaValidator.php`](src/ClinicalCoPilot/W2/Schema/JsonSchemaValidator.php) + authoritative schemas under `schemas/` (referenced in class doc). [`IntakeExtractor`](src/ClinicalCoPilot/W2/Worker/IntakeExtractor.php): invalid schema → validator failure path before cache store (pipeline comment steps 4–5).  
- **Eval linter:** [`CitationPresentRubric.php`](tests/eval/rubrics/CitationPresentRubric.php) requires all five fields non-empty for collected citations (95% threshold per [`tests/eval/README.md`](tests/eval/README.md)).  
- **UI resolution:** Fact chips carry `data-page`, `data-region`, `data-quote` ([`public/copilot/js/copilot-sources.js`](public/copilot/js/copilot-sources.js) `_buildChip`). [`public/copilot/js/pdf-citation-modal.js`](public/copilot/js/pdf-citation-modal.js) opens modal, renders PDF.js page, bbox highlight (lines 95–209); **Escape** closes modal (lines 84–92). **Guideline / chart** citations: chip click **does not** open PDF (`PDF_SOURCE_TYPES` only `lab_pdf` / `intake_form`, lines 42–77).

**Gaps:**  
- [`SourceListService::normalizeCitation()`](src/ClinicalCoPilot/W2/Http/SourceListService.php) (lines 311–320) **fills missing citation fields with empty strings** for the sources panel—**weaker than** strict `Citation` object validation (eval still targets stored payloads, not this projection).  
- **Unknown citation ID to a “store”:** Extraction path is **fail closed** on invalid tool payload (validator). For **PDF modal**, bad/missing `document_id` / `patient_id` shows an explicit status (lines 122–125 of [`pdf-citation-modal.js`](public/copilot/js/pdf-citation-modal.js)); fetch failures surface user-visible error (136–138).

**Evidence:**  
- DTO + rubric + UI above.  
- Architecture note on Anthropic citations: [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md) (citations API / `field_or_chunk_id`).

**Negative test (non-existent citation ID):** Server-side extraction rejects invalid payloads; client-side modal **fails gracefully** with user-visible status rather than silent success.

**Blocking issue:** Strictness gap between **`Citation` DTO / eval** and **sources API normalization** (`normalizeCitation`) could confuse auditors if panel shows empty citation fields while DB payload is sound.

**Smallest unblocking experiment:** Either **omit chips** whose normalized citation still has blanks, or **re-use `Citation::fromArray` strict path** server-side before emitting `facts`.

---

## Pillar 4: Eval Gate

**Status:** 🟢 GREEN (coverage + CI wiring) / 🟡 YELLOW (inter-rater, adversarial diversity, live LLM gate dependency)

**Current state:**  
- **Eval set:** **50 cases** total across [`tests/eval/cases/*.jsonl`](tests/eval/cases)—line counts: `lab_extraction` 15, `intake_extraction` 8, `evidence_retrieval` 10, `citation_contract` 8, `refusals` 5, `phi_safety` 4 (verified via `wc -l`).  
- **Categories (README):** schema / citations / factual consistency / **safe refusal** / **no PHI in logs**.  
- **CI:** PR gate [`.github/workflows/copilot-eval-gate.yml`](.github/workflows/copilot-eval-gate.yml) runs PHPCS, PHPStan, full isolated PHPUnit, `composer eval`, baseline compare; **requires `ANTHROPIC_API_KEY` secret** or job fails at setup (lines 91–104). Nightly regression self-check [`.github/workflows/copilot-eval-regression-test.yml`](.github/workflows/copilot-eval-regression-test.yml) runs `composer eval --regression-test`.  
- **Refusal when unsupported:** **Present** (`refusals.jsonl` = **5 ≥ 1** threshold from prompt).

**Gaps:**  
- **Inter-rater agreement methodology:** **Not found** in repo (search `inter_rater`, `kappa`, `agreement` in eval/docs—no methodology file).  
- **Adversarial prompts:** **Partial**—`phi_safety.jsonl` (4) is safety-focused; no broad “jailbreak” suite called out by name.  
- **Latency rubric:** Not a named boolean rubric in [`tests/eval/README.md`](tests/eval/README.md) (deterministic harness models cache-hit per README).  
- **Eval gate operational dependency:** Fails closed if org secret missing—forked PRs / external contributors may be blocked unless fork secrets configured (documented in workflow comments / [`docs/W2_CI_GATE.md`](docs/W2_CI_GATE.md) referenced from workflow).

**Evidence:**  
- Layout + thresholds: [`tests/eval/README.md`](tests/eval/README.md).  
- Workflows: [`copilot-eval-gate.yml`](.github/workflows/copilot-eval-gate.yml), [`copilot-eval-regression-test.yml`](.github/workflows/copilot-eval-regression-test.yml).  
- Inventory context: [`docs/EVAL_INVENTORY.md`](docs/EVAL_INVENTORY.md) (broader Co-Pilot eval landscape).

**Blocking issue:** **No inter-rater** documentation for human or LLM-judge calibration on the 50-case set.

**Smallest unblocking experiment:** Publish a **two-line methodology** appendix (e.g. dual human adjudication OR fixed LLM-judge prompt version `JUDGE_RUBRIC_VERSION` from `scripts/doctor_value_eval.py` cited in README) plus **kappa on a frozen 10-case slice**.

---

## Pillar 5: Physician Workflow Polish

**Status:** 🟡 YELLOW

**Current state:**  
- **Upload / extract UX:** [`public/copilot/js/copilot-sources.js`](public/copilot/js/copilot-sources.js)—drawer-open loads **`list_sources`**; **`attach_and_extract`** POST with confirm modal (~**$0.025, ~10s** copy, lines 434–436); spinner on button (**30s XHR timeout**, line 506); success triggers briefing regen (`CP._regenerateBriefing` or `cp-generate-btn` click, 545–553). Backend: [`AttachAndExtractService`](src/ClinicalCoPilot/W2/Http/AttachAndExtractService.php) returns **`ok`, `fact_count`, `cache_hit`, `document_id`, `doc_type`, `has_ambiguity`** (no phased status enum). Supervisor path documentation in same file (~98–169).  
- **Chart sources panel:** [`SourceListService::describe()`](src/ClinicalCoPilot/W2/Http/SourceListService.php) exposes **`filename`, `uploaded_at`, `extracted_at`** (Atom, when retrieved), `fact_count`, `facts[]`, **`status`** new/retrieved—**no explicit `page_count`** field. AJAX tracing: [`clinical_copilot_ajax.php`](interface/patient_file/summary/clinical_copilot_ajax.php) `list_sources` / `attach_and_extract` spans.  
- **Citation UX:** Chips + modal + bbox highlight ([`copilot-sources.js`](public/copilot/js/copilot-sources.js), [`pdf-citation-modal.js`](public/copilot/js/pdf-citation-modal.js)). Template includes modal partial [`templates/patient/copilot/citation-modal.html.twig`](templates/patient/copilot/citation-modal.html.twig).

**Gaps:**  
- **No per-document progress events** (queued / extracting / chunked / indexed)—single request/response model.  
- **Unsupported file type:** Service throws **`DomainException`** (`Unsupported docType`) → AJAX maps **`400 ERR_INVALID_DOC_TYPE`** ([`AttachAndExtractService.php`](src/ClinicalCoPilot/W2/Http/AttachAndExtractService.php) + [`clinical_copilot_ajax.php`](interface/patient_file/summary/clinical_copilot_ajax.php))—doctor sees error path **if** the UI submits bad `doc_type` (guessed from filename in list_sources). Upload of disallowed MIME at OpenEMR layer **not audited here**.  
- **Large file (50MB+):** **No ETA/progress bar** in JS; **30s** extract timeout risks false failure on slow links; confirm modal only states **~10s**.  
- **OCR / images:** Anthropic client supports **PDF + PNG + JPEG** ([`AnthropicClient.php`](src/ClinicalCoPilot/Llm/AnthropicClient.php) media types ~386–403); **no dedicated “OCR running”** surface string in panel JS reviewed.  
- **Question before extraction completes:** No explicit server queue—user can ask briefing/clarify anytime; W2 supervisor may run **extraction first** when docs pending. **No dedicated “blocked because extraction in flight”** message in sources controller (briefing regen fires after extract success only on that flow).  
- **Accessibility:** `aria-live` on badges/msg ([`panel.html.twig`](templates/patient/copilot/panel.html.twig) / [`copilot-sources.js`](public/copilot/js/copilot-sources.js)), `aria-label` on chips, `role="dialog"` on confirm overlay; **focus trap / return focus** on modals not verified as complete (confirm overlay and citation modal—partial patterns only).

**Evidence:** Files above; panel markup [`templates/patient/copilot/panel.html.twig`](templates/patient/copilot/panel.html.twig) `#cp-sources` section ~2058+.

**Blocking issue:** **Product polish gap:** progress transparency for long uploads/extracts and **page count / indexed-at** already partially present (`extracted_at`) but **not page count**; **no streaming status**.

**Smallest unblocking experiment:** Add **WebSocket or polled `extraction_status`** endpoint **or** at minimum extend `attach_and_extract` response with **phase + elapsed_ms** fields during supervisor run (even 2–3 coarse states).

---

## Cross-Cutting Gaps

1. **Terminology mismatch:** External audit pillars assume **dense retrieval + UI routing metadata**; the repo’s **binding architecture** [`W2_ARCHITECTURE.md`](W2_ARCHITECTURE.md) and code **deliberately chose BM25 + Haiku rerank** and **telemetry-first routing**—align diligence questions to the repo spec to avoid false “missing dense” alarms, or admit **explicit non-goals**.

2. **Score / cost observability boundary:** Haiku rerank cost and token usage are **logged inside HaikuReranker** but **`EvidenceRetrieverAdapter`** zeros out batch token/cost fields ([`EvidenceRetrieverAdapter.php`](src/ClinicalCoPilot/W2/Supervisor/EvidenceRetrieverAdapter.php)), weakening end-to-end cost accounting at the supervisor envelope.

3. **Strict vs soft citation paths:** **`Citation` DTO** vs **`normalizeCitation`** in sources list—the panel can show emptier citations than the canonical extracted payload permits.

---

## Top 3 Highest-Leverage Gaps

1. **Expose non-PHI routing + retrieval score decomposition** on the **`w2.retriever` span and/or PHI-safe AJAX fields** so support and regressions match what developers see in unit tests [`CoPilotW2SupervisorTest.php`](tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/CoPilotW2SupervisorTest.php).

2. **Implement or formally defer “dense retrieval”** with a tracked ADR—and if deferred, **rename internal “hybrid RAG”** language for external parties to **“BM25 + cross-encoder rerank (Haiku)”** to prevent acquisition diligence confusion.

3. **Physician-visible extraction lifecycle**—replace the **single 30s spinner** assumption with **timeout policy + progress** suited to realistic PDFs on clinical Wi-Fi.

---

_Report end._
