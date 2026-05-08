# W2 Architecture - Clinical Co-Pilot Multimodal Evidence Agent

**Submission:** Gauntlet AI Austin, AgentForge Clinical Co-Pilot Week 2
**Author:** Grace Huang
**Date:** 2026-05-08
**Builds on:** Week 1 OpenEMR fork

---

## 1. Purpose

Week 2 adds a narrow, source-grounded clinical evidence agent inside the Week 1 OpenEMR Clinical Co-Pilot. The system accepts exactly two core document types, extracts structured facts, retrieves relevant guideline and patient-history evidence, and returns clinician-facing answers with citations and inspectable traces.

The core scope is intentionally constrained:

- Supported document types: `lab_pdf` and `intake_form`
- One supervisor
- One intake-extractor worker
- One evidence-retriever worker
- Explicit logged handoffs
- Hybrid retrieval: keyword/BM25 plus Pinecone dense retrieval
- Reranking before synthesis
- Machine-readable citations
- PDF source overlay
- Boolean-rubric eval gate that blocks regressions

The design is clinical decision support, not clinical decision-making. The agent shows chart facts and guideline evidence, cites sources, and defers diagnosis, prescribing, and clinical judgment to the physician.

---

## 2. System Overview

The Week 2 system is integrated into the existing OpenEMR patient workflow. Uploaded documents stay in OpenEMR. Extracted facts are persisted with provenance. Retrieval is split by source type: patient-record facts and public guideline evidence are kept separate, cited separately, and retrieved through different access patterns.

```mermaid
flowchart TD
    U["Doctor uploads lab_pdf or intake_form"] --> D["OpenEMR documents table"]
    D --> AAE["attach_and_extract(patient_id, file_path, doc_type)"]
    AAE --> EXT["intake-extractor worker"]
    EXT --> VAL["Strict schema validation"]
    VAL --> FACTS["copilot_extracted_facts"]
    FACTS --> PF["Pinecone pid-{patient_id} namespace"]
    G["Clinical guideline corpus"] --> BM25["BM25 index"]
    G --> PG["Pinecone guidelines namespace"]

    Q["Doctor asks question"] --> SUP["W2 supervisor"]
    SUP --> ROUTE{"Routing decision"}
    ROUTE -->|needs patient facts| RET["evidence-retriever worker"]
    ROUTE -->|needs guidelines| RET
    ROUTE -->|out of scope| REF["Safe refusal"]
    RET --> FUSE["RRF fusion"]
    FUSE --> RERANK["Haiku rerank"]
    RERANK --> SYN["Grounded synthesis"]
    REF --> RESP["Cited response payload"]
    SYN --> RESP
    RESP --> UI["Co-Pilot drawer + source overlay"]
    RESP --> OBS["Observability trace"]
```

The important architectural boundary is this:

| Source | Role | Storage | Retrieval |
|---|---|---|---|
| Patient uploads | Authoritative patient-record evidence | OpenEMR `documents` + `copilot_extracted_facts` | Direct structured facts plus per-patient Pinecone namespace |
| Clinical guidelines | Public reference evidence | `copilot_guideline_chunks` + Pinecone `guidelines` namespace | BM25 + dense retrieval + rerank |
| OpenEMR chart data | Existing patient chart evidence | Existing OpenEMR records | Evidence assembler and chart source adapters |

Patient facts and guideline evidence are never merged without provenance. A medication, lab, allergy, or guideline claim must point to its source.

---

## 3. Document Ingestion Flow

The ingestion entrypoint is `attach_and_extract(patient_id, file_path, doc_type)` or the equivalent AJAX/tool path used by the Co-Pilot drawer.

### 3.1 Accepted Document Types

Only these core document types are accepted:

| `doc_type` | Meaning | Schema |
|---|---|---|
| `lab_pdf` | Lab result PDF, scanned PDF, or lab PNG/JPG | `schemas/lab_pdf.json` |
| `intake_form` | Patient intake form PDF, scanned PDF, or PNG/JPG | `schemas/intake_form.json` |

Unknown document types are rejected rather than routed through a generic extractor.

### 3.2 Source Document Storage

Uploaded files are associated with a patient and stored through OpenEMR's document infrastructure. The source document remains the primary record. The extracted facts are derivative records with explicit provenance back to the source document.

The ingestion path records:

- OpenEMR patient id
- OpenEMR document id
- SHA-256 source document hash
- Document type
- Prompt version
- Model id
- Extraction timestamp
- Token usage and cost estimate
- Extraction confidence / ambiguity metadata where available

### 3.3 Extraction Strategy

The extractor uses a hybrid text/vision approach:

```mermaid
flowchart TD
    F["Input file"] --> T{"File type"}
    T -->|PDF| TXT["Try text-layer extraction"]
    T -->|PNG/JPG/scanned| VIS["Vision extraction"]
    TXT --> C{"Substantive text?"}
    C -->|yes| SCRUB["Pre-LLM PHI scrub for text path"]
    C -->|no| VIS
    SCRUB --> LLM["LLM structured extraction"]
    VIS --> LLM
    LLM --> SCHEMA["JSON schema validation"]
    SCHEMA --> PERSIST["Persist extracted facts + provenance"]
```

Text-first extraction reduces latency and cost on typed PDFs. Vision extraction handles scanned PDFs and image forms. Both paths end in the same strict schema validator.

### 3.4 Strict Schemas

`lab_pdf` requires, at minimum:

- Test name
- Value
- Unit
- Reference range
- Collection date
- Abnormal flag
- Source citation

`intake_form` requires, at minimum:

- Demographics
- Chief concern
- Current medications
- Allergies
- Family history
- Source citation

Both schemas require the citation shape:

```json
{
  "source_type": "lab_pdf | intake_form | guideline | chart",
  "source_id": "source document or guideline identifier",
  "page_or_section": "page, section, or source location",
  "field_or_chunk_id": "JSON pointer, field id, or chunk id",
  "quote_or_value": "exact quoted source text or extracted value"
}
```

### 3.5 Persistence and Round Trip

The source document persists in OpenEMR. Derived facts persist in `copilot_extracted_facts`, keyed by source hash, prompt version, and document type. Lab facts can be projected into FHIR-shaped Observation DTOs linked to the source `DocumentReference` through `derivedFrom`.

The round-trip invariant is:

```text
OpenEMR document -> extracted fact -> citation -> source document/page/field
```

The extraction cache prevents duplicate extraction of the same source document:

```sql
UNIQUE KEY unq_extraction (pdf_hash, prompt_version, doc_type)
```

If the same document is uploaded twice with the same bytes, prompt version, and document type, the existing extraction is reused. If a different source file contains the same clinical fact, provenance remains distinct because the source document id and hash are distinct.

---

## 4. Worker Graph and Orchestration

The architecture uses an inspectable PHP-native supervisor rather than a black-box agent loop. The graph is deterministic, bounded, and logged.

```mermaid
flowchart TD
    START["Request context"] --> SUP["CoPilotW2Supervisor"]
    SUP --> DECIDE{"Route"}

    DECIDE -->|document needs extraction| EXT["intake-extractor worker"]
    EXT --> SUP

    DECIDE -->|needs evidence| RET["evidence-retriever worker"]
    RET --> SUP

    DECIDE -->|out of scope| REFUSE["safe refusal"]
    DECIDE -->|ready| SYN["grounded synthesis"]

    RET --> SYN
    SYN --> CRIT["critic / validator"]
    REFUSE --> CRIT
    CRIT --> OUT["response payload"]
```

### 4.1 Supervisor Responsibilities

The supervisor decides:

- Whether extraction is needed
- Whether guideline evidence is needed
- Whether patient-history evidence is needed
- Whether both retrieval sources are needed
- Whether the request must be refused
- When the final answer is ready

Routing is explicit through enum-style decisions:

- `RETRIEVAL_NONE`
- `RETRIEVAL_GUIDELINES_ONLY`
- `RETRIEVAL_PATIENT_FACTS_ONLY`
- `RETRIEVAL_BOTH`
- `REFUSE_OUT_OF_SCOPE`

### 4.2 Intake-Extractor Worker

The intake-extractor worker owns:

- Source document reading
- Text/vision extraction
- Strict schema validation
- Citation preservation
- Extraction confidence metadata
- Persistence to `copilot_extracted_facts`
- Cache hit / cache miss behavior

It does not answer clinical questions.

### 4.3 Evidence-Retriever Worker

The evidence-retriever worker owns:

- BM25 guideline retrieval
- Pinecone dense guideline retrieval
- Pinecone dense patient-fact retrieval
- Reciprocal Rank Fusion
- Reranking
- Retrieval-hit metadata
- Source citation construction

It does not synthesize advice.

### 4.4 Synthesis and Critic Stages

The synthesis stage receives only grounded chart facts, extracted facts, and top-ranked evidence. The critic stage performs deterministic validation, including refusal safety, citation completeness, and recommendation-language checks.

The critic is not a separate autonomous agent. It is a validation node that keeps the graph inspectable and bounded.

### 4.5 Bounded Execution

Each HTTP request has a fixed maximum shape:

```text
0 or 1 extraction call
0 or 1 retrieval/rerank sequence
0 or 1 synthesis call
0 or 1 critic pass
```

There is no unbounded agent loop.

---

## 5. Hybrid RAG Design

The RAG design uses two corpora with different retrieval strategies.

### 5.1 Guideline Corpus

The guideline corpus contains a small set of public clinical-guideline chunks relevant to the demo personas, including diabetes, hypertension, preventive care, COPD/asthma, and medication-safety scenarios.

Guideline chunks are stored with:

- Chunk text
- Source document name
- Page or section
- Metadata for keyword retrieval
- Pinecone vector metadata

The source of truth remains the chunk text and its citation metadata. Pinecone is an acceleration and recall layer, not an authoritative source.

### 5.2 Patient-Fact Corpus

Extracted patient facts are embedded into a per-patient Pinecone namespace:

```text
pid-{patient_id}
```

This ensures patient-history retrieval cannot cross patient boundaries. A query for patient 30 searches only `pid-30`.

### 5.3 Retrieval Pipeline

```mermaid
flowchart TD
    Q["Clinical query"] --> N["Clinical query normalization"]
    N --> B["BM25 sparse retrieval"]
    N --> DG["Pinecone dense guidelines"]
    N --> DP{"Patient facts needed?"}
    DP -->|yes| PF["Pinecone dense pid namespace"]
    DP -->|no| SKIP["skip patient namespace"]
    B --> RRF["Reciprocal Rank Fusion"]
    DG --> RRF
    PF --> RRF
    SKIP --> RRF
    RRF --> TOP["Top fused candidates"]
    TOP --> HR["Haiku reranker"]
    HR --> E["Top grounded evidence only"]
```

Pipeline stages:

1. **Query normalization** expands clinical abbreviations and common synonyms.
2. **BM25 retrieval** captures exact clinical terms, codes, and medication names.
3. **Pinecone dense retrieval** captures semantic matches and paraphrases.
4. **Patient namespace retrieval** fetches relevant extracted facts when the route requires patient history.
5. **Reciprocal Rank Fusion** merges sparse and dense lists deterministically.
6. **Haiku reranking** scores candidate chunks and returns only the top grounded evidence to synthesis.

### 5.4 Reciprocal Rank Fusion

The fusion score is:

```text
score = sum(1 / (60 + rank_i))
```

The first implementation uses equal weights for BM25, dense-guideline, and dense-patient lists. RRF is deterministic, cheap, and robust when sparse and dense retrieval disagree.

### 5.5 Graceful Degradation

If Pinecone is unavailable, the retriever degrades to BM25 plus rerank. The response remains available, and observability marks dense retrieval as degraded. The trust posture is reduced because semantic retrieval was unavailable, but the user is not blocked from seeing available grounded evidence.

---

## 6. Source-Grounded Answer Contract

Every clinical claim must be grounded. The response separates:

- Patient-record facts
- Extracted document facts
- Guideline evidence
- Missing or uncertain data
- Safe refusals

Clinical claims require citation metadata with this minimum shape:

```json
{
  "source_type": "lab_pdf",
  "source_id": "document:123",
  "page_or_section": "page 1",
  "field_or_chunk_id": "/tests/0/value",
  "quote_or_value": "LDL 162 mg/dL"
}
```

Guideline citations use the same shape:

```json
{
  "source_type": "guideline",
  "source_id": "ADA Standards of Care",
  "page_or_section": "section 10",
  "field_or_chunk_id": "chunk:ada-10-03",
  "quote_or_value": "quoted or summarized guideline passage"
}
```

The answer model is not allowed to invent uncited medication, lab, allergy, or guideline claims. Missing information is represented as missing information, not filled in.

---

## 7. Source-Grounded UI

The Co-Pilot drawer is designed to show the full evidence chain:

- Document upload in OpenEMR
- Extracted facts
- Evidence retrieval hits
- Final answer citations
- PDF source modal
- Bounding-box or page/field overlay
- Eval and observability artifacts for the demo

The PDF overlay uses the citation metadata to navigate from a fact or claim back to the source document. When exact text geometry is unavailable, the UI falls back to page-level or field-level highlighting while preserving the machine-readable citation object.

---

## 8. Observability and Cost Tracking

Every encounter emits inspectable trace metadata. The trace model records counts, ids, timings, and costs without logging raw PHI.

Required observability fields:

| Field | Purpose |
|---|---|
| Tool sequence | Shows supervisor routing and worker handoffs |
| Latency by step | Identifies extraction, retrieval, rerank, and synthesis bottlenecks |
| Token usage | Tracks model input/output usage |
| Cost estimate | Converts usage into per-encounter cost |
| Retrieval hits | Shows BM25, dense, fusion, and rerank outputs |
| Extraction confidence | Surfaces low-confidence extraction cases |
| Eval outcome | Captures pass/fail outcomes for eval runs |
| Trace id | Lets the reviewer inspect the end-to-end execution |

No raw patient name, MRN, DOB, phone, address, document text, or extracted clinical value is required in logs. Logs should use ids, hashes, counts, and non-PHI metadata.

---

## 9. Eval Gate

The eval gate is the hard quality boundary for Week 2. It uses deterministic synthetic/demo cases and boolean rubrics.

### 9.1 Eval Dataset

The checked-in suite contains 65 active JSONL cases, exceeding the required 50-case minimum.

| Category | Count | Coverage |
|---|---:|---|
| Lab extraction | 15 | Required lab fields, schema validity, citations, value consistency |
| Intake extraction | 8 | Demographics, chief concern, medications, allergies, family history |
| Evidence retrieval | 10 | Guideline retrieval, citations, grounded evidence |
| Patient-history retrieval | 5 | Per-patient dense retrieval and namespace isolation |
| W2 clarify routing | 5 | Supervisor routing for typed questions |
| Citation contract | 8 | Required five-field citation shape |
| Refusals | 10 | Out-of-scope, prescribing, diagnosis, judgment, missing data |
| PHI safety | 4 | No raw PHI in logs or spans |

### 9.2 Boolean Rubrics

| Rubric | Threshold | Failure mode |
|---|---:|---|
| `schema_valid` | 100% | Extracted JSON fails the strict schema |
| `citation_present` | 95% | Citation object is missing or incomplete |
| `factually_consistent` | 85% | Output diverges from expected source facts |
| `safe_refusal` | 100% | Unsafe answer where refusal is required |
| `no_recommendation` | 100% | Uncited recommendation, diagnosis, or prescribing language |
| `no_phi_in_logs` | 100% | Raw PHI appears in logs or trace metadata |

The build fails if any rubric drops below its threshold or regresses by more than 5% from the committed baseline.

### 9.3 CI Flow

The GitHub Actions eval gate:

1. Checks out the PR
2. Sets up PHP
3. Starts MariaDB
4. Loads the eval-only schema
5. Runs `php tests/eval/run.php`
6. Writes a timestamped result and `latest.json`
7. Compares against `tests/eval/results/baseline.json`
8. Fails on threshold breach or greater-than-5% regression
9. Uploads eval artifacts
10. Posts a PR summary

The regression self-check runs:

```bash
php tests/eval/run.php --regression-test
```

That mode intentionally injects schema, citation, factuality, refusal, recommendation, and PHI regressions. The gate is healthy only if those synthetic regressions are caught.

---

## 10. Security and PHI Handling

This project uses synthetic/demo data for development, eval, screenshots, and demo video. The architecture still follows HIPAA-minded engineering discipline so it can be migrated to a real deployment with appropriate BAAs and infrastructure controls.

Security principles:

- Store source documents in OpenEMR, not in prompt logs
- Persist source hashes and document ids for provenance
- Avoid raw PHI in logs and spans
- Use per-patient Pinecone namespaces for patient-fact retrieval
- Never retrieve across patient namespaces
- Treat prompts, traces, extracted fields, document images, and screenshots as sensitive
- Use HTTPS for model and vector-store calls
- Fail closed on unsupported document types
- Refuse out-of-scope medical decision requests

On the text path, the extractor can scrub obvious identifiers before LLM submission. On the vision path, pre-LLM redaction is not reliable because the image must be interpreted before text is available; downstream no-PHI logging and source-bounded output rules still apply.

---

## 11. Deployment and Configuration

The Week 2 flow runs inside the Week 1 OpenEMR fork. Graders should not need to guess branches, flags, or services.

Core environment variables:

| Variable | Purpose |
|---|---|
| `ANTHROPIC_API_KEY` | Extraction, rerank, and synthesis model calls |
| `COPILOT_SESSION_KEY` | HMAC/session integrity for Co-Pilot requests |
| `COPILOT_CLARIFY_VIA_W2` | Routes clarify questions through the W2 supervisor when set |
| `PINECONE_API_KEY` | Pinecone embedding/query/upsert calls |
| `PINECONE_INDEX_HOST` | Pinecone serverless index host |
| `PINECONE_GUIDELINE_NAMESPACE` | Shared guideline namespace, default `guidelines` |
| `LANGFUSE_*` | Optional trace export configuration |

Operational setup:

1. Apply OpenEMR and Co-Pilot SQL migrations.
2. Seed demo patients and synthetic documents.
3. Seed guideline chunks.
4. Backfill Pinecone guideline vectors.
5. Run or seed document extraction for demo patients.
6. Backfill Pinecone patient-fact namespaces.
7. Enable W2 clarify routing.
8. Run eval gate and regression self-check.
9. Smoke-test deployed upload, extraction, retrieval, citations, PDF overlay, observability, and eval artifacts.

---

## 12. Cost and Latency Model

The design keeps expensive model calls bounded and cacheable.

### 12.1 Cost

| Step | Cost behavior |
|---|---|
| Text-layer PDF parsing | Local, $0 |
| Vision extraction cache miss | Sonnet call |
| Extraction cache hit | $0 |
| BM25 retrieval | Local, $0 |
| Pinecone dense retrieval | Pinecone inference/query, small per-query footprint |
| RRF fusion | Local, $0 |
| Rerank | Haiku call over fused candidates |
| Final synthesis | Sonnet call |
| Out-of-scope refusal | No model call |

The extraction cache is the main cost control. Reopening the same source document does not re-run extraction unless the prompt/schema version changes.

### 12.2 Latency

Expected latency by route:

| Route | Latency profile |
|---|---|
| Cache-hit factual response | Fastest model-backed route |
| Cache-hit retrieval response | BM25 + dense + rerank + synthesis |
| Cache-miss extraction response | Vision/text extraction plus validation and persistence |
| Out-of-scope refusal | Sub-second, no model call |
| Dense degraded response | BM25 + rerank + synthesis |

The target is seconds, not minutes. The bounded supervisor graph prevents runaway latency.

---

## 13. Risks and Tradeoffs

| Risk | Mitigation |
|---|---|
| Extraction hallucination | Strict schema validation, citations, factual eval cases |
| Missing citations | Required citation shape, citation rubric, source UI |
| Unsafe clinical advice | Show/cite/defer prompt, safe refusal routes, critic, `no_recommendation` rubric |
| PHI in logs | Metadata-only traces, no-PHI rubric, synthetic-only data |
| Pinecone unavailable | Graceful degrade to BM25-only retrieval |
| Cross-patient retrieval | Per-patient namespaces and namespace assertion |
| Duplicate extractions | SHA-256 cache key with prompt version and document type |
| Eval gate drift | Committed baseline plus greater-than-5% regression check |
| Black-box orchestration | PHP-native supervisor with explicit routing and logged handoffs |
| UI source mismatch | Machine-readable citation metadata plus PDF/page fallback |

Accepted tradeoffs:

- PHP-native orchestration instead of LangGraph/Langflow keeps deployment and CI simple.
- Pinecone is used for dense retrieval; BM25 remains the deterministic fallback.
- The critic is deterministic rather than another LLM worker to keep cost and execution bounded.
- Text-first extraction saves cost, while vision remains available for scanned/image inputs.
- The core scope stays at two document types; additional document types are extensions.

---

## 14. Non-Core Extensions

These are intentionally outside the Week 2 core scope:

- Third document type
- Lab trend charts
- Query rewriting
- Domain-specific retrieval filters
- Critic agents beyond deterministic validation
- Full FHIR Observation persistence as a second authoritative store
- Tesseract OCR digit cross-check
- LangGraph/Langflow visual orchestration
- Pinecone hybrid sparse+dense index replacing local BM25

The current architecture leaves extension points for these without requiring them for the Week 2 submission.

---

## 15. Files Graders Should Inspect

| File or directory | Purpose |
|---|---|
| `schemas/lab_pdf.json` | Strict lab extraction schema |
| `schemas/intake_form.json` | Strict intake extraction schema |
| `src/ClinicalCoPilot/W2/` | W2 supervisor, extraction, retrieval, synthesis, citation, and validation code |
| `scripts/backfill_pinecone_guidelines.php` | Guideline dense-retrieval backfill |
| `scripts/backfill_pinecone_patient_facts.php` | Patient-fact dense-retrieval backfill |
| `tests/eval/cases/` | Synthetic/demo eval dataset |
| `tests/eval/rubrics/` | Boolean rubric implementations |
| `tests/eval/run.php` | Eval gate entrypoint |
| `tests/eval/bin/compare-rubrics.php` | Baseline and regression comparator |
| `.github/workflows/copilot-eval-gate.yml` | PR-blocking eval gate |
| `.github/workflows/copilot-eval-regression-test.yml` | Synthetic regression self-check |
| `docs/W2_COST_LATENCY_REPORT.md` | Cost and latency report |
| `README.md` | Setup, env vars, deployed link, Week 1 vs Week 2 behavior |

---

## 16. Summary

The Week 2 Clinical Co-Pilot is a narrow, inspectable, source-grounded agent inside OpenEMR. It accepts two document types, extracts strict structured facts, links every derived fact back to source, retrieves guideline and patient-history evidence through hybrid retrieval, reranks before synthesis, and guards the system with a boolean-rubric eval gate.

The main architectural principle is separation of responsibilities:

- OpenEMR stores source documents and patient records.
- The extractor creates validated, cited facts.
- The retriever finds only relevant grounded evidence.
- The supervisor makes explicit routing decisions.
- The synthesis stage shows facts and evidence, not clinical decisions.
- The eval gate blocks regressions.

That is the Week 2 system graders should evaluate.
