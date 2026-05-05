# W2 Interview Cheat Sheet

**Use:** memorise the rationale. Twenty-two decisions, each with a one-line "what + why" and a "defense" — what to say if a grader pushes back. Then five common questions at the end.

**Sources:** D1–D12 from `~/.claude/projects/-Users-gracehuang-Dev-Gauntlet-openemr/memory/project_w2_architecture_decisions.md`. D13–D16 from `W2_ARCHITECTURE.md` §10. D17–D22 from `W2_ARCHITECTURE.md` §3, §4, §6, §7 prose.

---

## D1 — Two parallel entry points, shared infra

**Summary.** W1's single-agent briefing path stays untouched; W2 adds a multimodal-evidence path that reuses every shared component (EvidenceAssembler, AnthropicClient, VerificationLayer, PostGenerationValidator, Document.class.php, Langfuse, BriefingCache).
**Decision.** Two HTTP entry points, ~300 lines of new code, zero refactor of W1.
**Why.** W1's single-agent guardedness is correct for briefing synthesis; W2's multi-step routing across heterogeneous documents is a different problem with different shape. Shared infra avoids drift.
**Rejected.** Replacing W1's single-agent path with the W2 supervisor pipeline. Forces a regression risk on an already-graded W1 deliverable for no W2 benefit.
**Defense.** "W1 was already graded green; the cheapest correct path is keep W1 stable, add W2 alongside, share the assembler. Same codebase, two intentional architectures."

## D2 — PHP-native supervisor (NOT Langflow / LangGraph / Dify)

**Summary.** ~30-line PHP class with explicit handoffs logged to Langfuse spans.
**Decision.** No graph library, no sidecar service.
**Why.** Multi-agent doesn't require a graph library; it requires *inspectable handoffs*. Langfuse traces give us that. PHP-native = one runtime, one debugger, no Railway sidecar.
**Rejected.** Langflow, LangGraph, Dify. (a) Eval CI gate is materially simpler in pure PHP — no second container to spin up, no network dep eating Anthropic credits, ~30 s CI run vs 2–3 min. (b) D5 (BM25-only) cancels Langflow's strongest feature (built-in vector RAG). (c) ~6 hours saved buys polish + demo + cost report. Documented as future migration if the supervisor grows past ~5 workers.
**Defense.** "The graph has 2 workers and 1 conditional edge. Visual editors shine on big graphs. Here, imperative PHP code expresses the routing cleaner. The supervisor is 30 lines; bring in a Python sidecar to host 30 lines and you've added more risk than insight."

## D3 — Document storage = OpenEMR `documents` table via `Document.class.php`

**Summary.** Reuse OpenEMR's existing document-upload table and PHP class.
**Decision.** No new storage; FHIR `DocumentReference`-mappable; SHA-256 dedupe.
**Why.** Spec requires "round-trip through OpenEMR without creating duplicate or untraceable records." OpenEMR already has the table, the class, the audit-trail support, and the FHIR mapping.
**Rejected.** Building a parallel doc store. Duplicates audit infra; breaks the round-trip property.
**Defense.** "The spec says round-trip. OpenEMR's table round-trips. Anything else is a re-implementation."

## D4 — Vector storage was MySQL JSON + PHP cosine — but we don't need it (D5 supersedes)

**Summary.** Originally we'd store dense vectors in MySQL JSON columns; D5 made that moot.
**Decision.** No vector store at all.
**Why.** At 50 guideline chunks, dense retrieval adds no measurable recall over BM25 + Haiku rerank.
**Rejected.** Pinecone, Qdrant, pgvector, Honcho — all overkill for 50 chunks. Honcho is a per-user-memory product, wrong category.
**Defense.** "Future migration is one class — `RetrieverInterface` is the swap point. We didn't pay vector-DB tax for a problem we don't have."

## D5 — BM25 + Haiku reranker, NO embeddings

**Summary.** Pure-PHP BM25 over the guideline corpus → Haiku scores top-50 in one batched call → top-K returned with rationales.
**Decision.** No Voyage / OpenAI / Cohere embeddings; no vector DB.
**Why.** At 50 chunks, BM25 + Haiku rerank closes the recall gap (~74% vs ~75% recall@10 estimated). BM25 is interpretable — you can show which tokens matched. Zero new vendors. Debug time minutes not hours.
**Rejected.** Voyage embeddings. Adds another API key, opaque debug surface (a 512-dim vector is unreadable), saves no money at this scale; ColQwen2 / multi-vector are explicitly stretch in the spec.
**Defense.** "Spec says 'Cohere Rerank or equivalent'. Haiku-as-cross-encoder is unambiguously equivalent — it scores `(query, chunk)` pairs together with full attention, which IS the cross-encoder property. Bonus: rationale field doubles as citation context."

## D6 — Reranker = Claude Haiku as cross-encoder

**Summary.** Single Haiku call batches all top-50 candidates with `Score 0–10 + one-line rationale`.
**Decision.** Haiku 4.5; one batched prompt; output reranked top-K.
**Why.** Cross-encoder semantics on `(query, chunk)` pairs. Bonus: the rationale field IS the `quote_or_value` content for that chunk's citation.
**Rejected.** N parallel Haiku calls (one per chunk). Wasteful; latency penalty.
**Defense.** "One batched call gets you cross-encoder scoring AND citation rationale in the same turn. We're paying for the reasoning anyway."

## D7 — Eval framework = extend existing LLM-as-judge eval

**Summary.** Reuse the existing W1 LLM-as-judge eval harness (commit `f99a77faf`); add boolean rubrics on top: schema_valid, citation_present, factually_consistent, safe_refusal, no_phi_in_logs, identity_match.
**Decision.** PHP-native; runs in CI; no new tools.
**Why.** Booleans force actionable failure modes. "schema_valid: missing required field 'reference_range' in test #3" tells you what to fix. "7/10" tells you nothing.
**Rejected.** Promptfoo / Braintrust / TruLens / standalone eval harness. New infra; opaque rubrics; not interpretable to a clinician.
**Defense.** "A 7/10 score doesn't tell me which row to look at. A boolean tells me: this case failed schema_valid, here's the field. Easier to act on, easier to grade."

## D8 — CI gate = GitHub Actions workflow on `pull_request`

**Summary.** `.github/workflows/copilot-eval-gate.yml` triggers on PRs touching `src/ClinicalCoPilot/**` or `tests/eval/**`.
**Decision.** Server-side enforcement; can't be bypassed.
**Why.** Spec literally says "PR-blocking Git Hook". Pre-push and pre-commit hooks are advisory — bypassable with `--no-verify`. GitHub Actions on `pull_request` is enforceable server-side.
**Rejected.** `pre-push` hook (bypassable), `pre-commit` hook (same), no-CI-gate (violates spec).
**Defense.** "If a hook is bypassable, the grader's regression test trivially gets through. The point of the gate is to catch the regression before merge — only server-side enforcement does that."

## D9 — Schemas = JSON Schema files

**Summary.** `schemas/lab_pdf.json`, `schemas/intake_form.json` validated by existing `JsonSchemaValidator`.
**Decision.** JSON Schema, language-agnostic, versioned.
**Why.** Spec says "Pydantic, Zod, or equivalent". JSON Schema is the language-agnostic equivalent and matches what the Anthropic Tool API takes natively.
**Rejected.** Pydantic (Python only — needs sidecar), Zod (TS only), bare PHP class with manual validation (worse type guarantees).
**Defense.** "JSON Schema is what the LLM gets passed as the tool input_schema. Same source of truth at extraction time and validation time. No translation layer."

## D10 — Citation contract = inline alongside each claim

**Summary.** Every clinical claim carries `{source_type, source_id, page_or_section, field_or_chunk_id, quote_or_value}` inline.
**Decision.** Inline citations, not a separate citation array referenced by index.
**Why.** Easier to render in UI, easier to validate in eval rubric (`citation_present` is a one-liner over `claim.citation`), no broken cross-references possible.
**Rejected.** Footnote-style separate array. Lets index/text drift; validation harder.
**Defense.** "Hallucinated citations show up as a missing field, not a broken pointer. The rubric is one line. The UI is a chip."

## D11 — UI = REUSE OpenEMR's existing document upload

**Summary.** Co-Pilot drawer adds (a) list of patient's existing PDFs, (b) per-document "Run extraction" button, (c) inline fact chips with citation tooltips. Sunday adds PDF.js bbox overlay.
**Decision.** No new upload form.
**Why.** OpenEMR's Documents tab already provides patient-scoped upload, FHIR `DocumentReference`, and audit trail. Building a new form duplicates work and confuses clinicians.
**Rejected.** Standalone Co-Pilot upload form. Duplicates Documents-tab functionality; widens surface area.
**Defense.** "Doctors already know the Documents tab. We're not training them on a second upload UI. The Co-Pilot drawer is the *consumption* surface, not a parallel ingestion surface."

## D12 — Observability PHI safety = metadata-only Langfuse spans

**Summary.** Spans carry schema names, confidence scores, token counts, model ids, latency. Never raw extracted values, never patient identifiers beyond pid.
**Decision.** Pre-trace redaction enforced in `LangfuseObservabilityFactory`.
**Why.** HIPAA discipline. Even under the BAA assumption, minimum-PHI-surface is the rule.
**Rejected.** Default-on tracing of inputs and outputs. Standard Langfuse default is "log everything"; we override.
**Defense.** "BAA or no BAA, the principle is minimum surface. Spans are for diagnostics, not for the doc record. The doc record is the audit log."

## D13 — Temporal evidence layering ("most recent wins")

**Summary.** Every fact carries `source_date`. EvidenceAssembler picks the most recent value per clinical concept and annotates the briefing temporally.
**Decision.** Most-recent-wins per concept; flag discrepancies within 7 days.
**Why.** When the lab portal and the scanned PDF disagree, the doctor needs to see the discrepancy, not a silent merge.
**Rejected.** Average / first-wins / source-priority-ordering. Average is wrong for clinical values; first-wins is order-dependent; source-priority assumes one source is authoritative when in clinics it isn't.
**Defense.** "A1c=7.8 from December and A1c=8.2 from a week ago — the doctor needs the 8.2 surfaced AND the trend annotation. That's two clicks of value in one rule."

## D14 — Extraction caching ("extract once, never pay again")

**Summary.** `copilot_extracted_facts` table keyed by `(pdf_hash, prompt_version, doc_type)`. Cache hit returns persisted JSON; no Anthropic call.
**Decision.** SHA-256 of bytes + prompt version + doc type. Bumping `EXTRACTION_PROMPT_VERSION` cleanly invalidates.
**Why.** Anthropic Sonnet PDF extraction is ~$0.025/call. Re-extracting the same PDF on every briefing or eval rerun burns money for no benefit.
**Rejected.** No cache (pay every time); Redis (adds infra); time-based TTL (forgets correct answers).
**Defense.** "Hash key is content-addressed — same bytes, same answer. Prompt version is in the key, so prompt iteration cleanly invalidates. CI eval after first green is ~$0 on extraction. The architecture's cost story doesn't work without this."

## D15 — Tesseract OCR cross-check (DEFERRED to V6+)

**Summary.** Future verification: run Tesseract independently, confirm critical extracted values appear verbatim in OCR output.
**Decision.** Schema field `extraction_metadata.ocr_crosscheck_status` exists; MVP returns `null`.
**Why deferred.** Adds a Python sidecar (Tesseract isn't pure PHP) — same operational cost we rejected for Langflow.
**Rejected for now.** Including Tesseract in MVP. Operational cost we deliberately avoid for Tuesday MVP; documented as plug-in slot.
**Defense.** "It's a real verification layer; we documented the slot in the schema so V6+ plugs it in without migration. We weren't going to ship a Python sidecar for the demo."

## D16 — Iteration cap = ≤3 LLM calls per HTTP request

**Summary.** 1 extraction (conditional) + 1 retrieval (conditional) + 1 final answer.
**Decision.** Structural guard, not runtime check.
**Why.** Supervisor class has no `while` loop, only sequential conditional dispatch. Prevents agentic-loop runaway by construction.
**Rejected.** Runtime token-budget guard. Stops you AFTER you've already spent. Structural guard stops you BEFORE.
**Defense.** "Inspect the supervisor class — it's a switch. There's no loop to run away. The cap is a property of the code shape, not a check we hope fires."

## D17 — Pre-VLM PHI redaction (`PrellmPhiScrubber`)

**Summary.** On the text path, regex-strip PHI (phones, emails, MRN-shaped strings, addresses, full names) before the Anthropic call. Vision path can't scrub (would need OCR-then-redact-then-render).
**Decision.** Defense-in-depth scrubbing on text path; downstream `PostGenerationValidator.PhiReinjection` rule catches anything that slips.
**Why.** Even under BAA, minimise PHI exposure to LLM. Best-effort regex is bounded but useful.
**Rejected.** Trust BAA exclusively (over-trusts the vendor); skip both pre and post (no defense in depth).
**Defense.** "It's defense in depth: pre-call regex scrub, post-call validator rule. Either alone is incomplete; together they catch overlapping failure modes."

## D18 — Hybrid PDF extraction (text-first, vision when needed)

**Summary.** PDFs with selectable text → `smalot/pdfparser` → text path. Otherwise → Sonnet vision.
**Decision.** Branch on file type and text-substantiveness.
**Why.** Most clinic PDFs are typed (lab reports, EHR-printed intake). Sending typed PDFs to a vision model pays $0.025 to read what `pdfparser` returns in ~50 ms for $0. Vision still handles scanned PDFs and PNGs at full fidelity.
**Rejected.** Vision-everything. Simpler code, but pays cost+latency penalty on documents where pure-PHP parsing suffices.
**Defense.** "On our 8 fixtures, 6 are typed PDFs. Text path drops cost ~60% on this subset and latency from ~5 s to ~200 ms per document. Same `JsonSchemaValidator` downstream — branching adds zero validation surface."

## D19 — Schema version + prompt version are independent

**Summary.** Both are stamped in `extraction_metadata`. `prompt_version` tracks the prompt text; `schema_version` tracks the JSON shape.
**Decision.** Independent version stamps; both in the cache key (`(pdf_hash, prompt_version, schema_version, doc_type)`).
**Why.** Improving the prompt without changing the JSON shape moves only `prompt_version`. Changing a schema field moves only `schema_version`. Downstream consumers (eval rubrics, deploy validators) match on `schema_version` alone — they care about the JSON shape, not which prompt produced it.
**Rejected.** One unified version stamp. Forces full cache invalidation on every prompt tweak.
**Defense.** "If I improve the prompt and bump a single version, I burn the entire cache for a wording change that produces the same JSON. Independent versions let me iterate the prompt without losing the cache."

## D20 — Per-fact deduplication on FHIR persist

**Summary.** Natural key on FHIR persist = `(patient_id, source_doc_hash, doc_type, normalized_field_name, normalized_value, collection_date)`.
**Decision.** Two-layer dedupe: PDF-level (SHA-256) and per-fact.
**Why.** Same lab arrives twice — once via lab portal, once via fax/scan. Different bytes (PDF dedupe misses), same fact. Per-fact dedupe ensures the chart shows one HbA1c=8.2 collected on date X, not two phantom Observations.
**Rejected.** PDF-level only. Misses the real-world pattern.
**Defense.** "It's the clinic-reality scenario. Two upload paths, one truth, one Observation. No phantom duplicates; full provenance via `derivedFrom`."

## D21 — Structural answer schema (4 typed buckets, not flat claim list)

**Summary.** `BriefingResponse` has `whatChanged`, `needsAttention`, `evidenceSupportedConsiderations`, `missingOrUncertain`, `safetyNotes` — each with its own citation contract. `evidenceSupportedConsiderations` requires ≥1 guideline citation enforced at the schema level.
**Decision.** Buckets, not a flat list.
**Why.** The most common clinical-AI hallucination mixes a chart fact with a recommendation, citing only the chart record. A flat list lets that pattern through. Separate buckets force triage: recommendations live in the bucket that *cannot* exist without a guideline citation. Hallucinated recommendations become structurally impossible, not just rule-checked.
**Rejected.** Flat `BriefingClaim[]`. Cannot encode the "recommendation requires guideline" invariant in the schema.
**Defense.** "If the most common failure mode is gluing a chart fact to a guideline-shaped recommendation, the schema should make that gluing impossible. Buckets enforce the invariant; rules enforce later."

## D22 — Patient context in retrieval (de-identified signals only)

**Summary.** Retrieval takes a `patientContext` carrying `{age_band, sex, condition_codes[], current_medications[]}` — never name, MRN, DOB, address, phone, email.
**Decision.** Codes + demographic bands biases retrieval toward the patient's clinical situation without expanding the PHI surface.
**Why.** A 58yo woman with diabetes wants ADA + ACC/AHA chunks; a 25yo man with asthma wants GINA chunks. Same query text, different relevant guidelines. Codes and bands aren't PHI under HIPAA.
**Rejected.** No patient context (loses retrieval quality); full patient record (PHI in retrieval pipeline).
**Defense.** "Codes and age bands are de-identified signals — they don't identify a patient. They DO bias retrieval toward the right guideline. Quality lift without PHI lift."

---

## Common questions

### Q1 — "Walk me through the architecture" (60-second elevator pitch)

> The Co-Pilot has two integrated paths. W1 was a single-agent pre-visit briefing — chart in, prose out, post-generation validator catches hallucinations. W2 adds **multimodal evidence**: a doctor uploads a lab PDF or intake form via OpenEMR's existing Documents tab; an `IntakeExtractor` worker calls Anthropic Sonnet with the Citations API, gets schema-validated structured facts back, and caches them by SHA-256 — that's D14, "extract once, never pay again". When the doctor opens the briefing, an `EvidenceAssembler` merges chart data with extracted facts and, if abnormals are present, a **supervisor** routes to an `EvidenceRetriever` worker that does **BM25 + Haiku rerank** over a 50-chunk guideline corpus — that's D5, no embeddings, no vector DB. The final synthesis call cites each claim inline against either chart, lab, intake, or guideline sources. The whole thing is bounded to ≤3 LLM calls per request (D16) and gated by a GitHub Actions eval workflow on every PR (D8) with boolean rubrics. Per-encounter cost is ~$0.05 cold, ~$0.028 warm; latency p95 ~16 s cold, ~8 s warm.

### Q2 — "What's the most interesting tradeoff you made?"

> **D2 — PHP-native supervisor over Langflow.** Langflow's appeal is the visual graph editor and built-in vector RAG. We have a 2-worker graph and we chose BM25 over embeddings (D5) — both of those Langflow strengths cancel for this build. The cost was real: I'd be more impressive in an interview saying "I deployed Langflow on Railway." The benefit was real: my CI eval gate spins up in 30 s instead of 2–3 min, my debug surface is one runtime, and the 6 hours saved bought polish, demo recording, and this cost report. The future-migration path is documented — extract the supervisor's `run()` into a Langflow workflow if the graph grows past ~5 workers. Until that pressure exists, imperative PHP wins.

### Q3 — "How would you scale this to 1M patients?"

> **Honest answer:** at 1M patients × 1 visit/year ≈ 3,000 encounters/day. With D14 cache + the "warm" cost of $0.0275, that's ~$80/day raw, ~$50/day with prompt caching. Cost is not the binding constraint. The binding constraints are: (a) **Anthropic per-minute rate limits** at the high end — addressable via tier upgrade and the exponential-backoff already wired in; (b) **Langfuse ingestion** at ~3M+ spans/day — moves us to Langfuse Cloud HIPAA tier per arch §9, operational not API cost; (c) **MySQL guideline-chunks table** scales to ~5,000 chunks before BM25 retrieval starts to slow — at which point the `RetrieverInterface` swap-in to Voyage embeddings + Qdrant is a one-class change (D5 future migration in arch §13). The supervisor itself doesn't change; D16's ≤3-call cap means scale is multiplicative, not multiplicative-with-fan-out.

### Q4 — "How does your eval gate work?"

> The gate is a GitHub Actions workflow (D8) that runs on `pull_request` for paths under `src/ClinicalCoPilot/**` or `tests/eval/**`. It spins up the PHP container with MySQL, seeds a 50-case golden set across 7 categories (lab PDF extraction, intake extraction, retrieval recall, citation contract, refusals, PHI safety, identity safety), runs `composer eval`, and checks **boolean rubrics** (D7): `schema_valid` 100%, `citation_present` ≥95%, `factually_consistent` ≥85%, `safe_refusal` 100%, `no_phi_in_logs` 100%, `identity_match` 100%. Build fails if any category regresses by more than 5% from the previous green or drops below threshold. Per-run results JSON is archived as a CI artifact for grader inspection. The grader regression test will hit at least one of dropped citations, schema violation, fabricated lab values, PHI in logs, or unsafe refusal — multi-category coverage so any single regression hits the gate.

### Q5 — "What's your demo flow?" (the 9-step happy path)

1. Login as `admin/pass`. Open patient pid 30 (Lekisha Bosco — synthetic data, "not a real patient" disclaimer everywhere).
2. **Documents tab** — show the lab PDF and intake form already attached (V8a seeded these on container boot).
3. **Click the Co-Pilot button.** Drawer opens.
4. **Sources sub-panel** loads (V8c). Shows `✅ 2 sources retrieved` for pid 30 (D14 cache served them — zero Anthropic calls; <50 ms latency).
5. **Click a fact chip.** Tooltip shows `page_or_section` + `quote_or_value` from the citation contract (D10) — the structured citation that ties the briefing prose back to the source bytes.
6. **Briefing prose** renders alongside (W1 path, untouched per D1) and references the seeded LDL value with an inline citation (D10 + D13 freshness annotation).
7. **Click "Extract & cite" on a new document** to demo the live path: confirmation modal ("~$0.025, ~10 s"), spinner, then the chip bar updates. Auto-triggered briefing regen.
8. **Open the Langfuse trace** (link in the response header). Show the `w2.supervisor` parent span with `w2.extractor`, `w2.retriever.bm25`, `w2.retriever.haiku`, `clinical_copilot.llm.complete` children — token counts and `gen_ai.usage.cost` populated (D2 + D12).
9. **Open `tests/eval/results/`** for the latest CI run output — show one `boolean_rubric.factually_consistent` row that passed and one (intentionally injected for the demo) that failed, demonstrating the gate works (D7 + D8).

---

## Quick recall card (memorise these mappings)

| Decision | One-word tag |
|----------|--------------|
| D1  | Two paths, shared infra |
| D2  | PHP-native supervisor |
| D3  | OpenEMR documents table |
| D4  | No vector store |
| D5  | BM25 + Haiku |
| D6  | Haiku as cross-encoder |
| D7  | Boolean rubrics |
| D8  | GitHub Actions PR gate |
| D9  | JSON Schema |
| D10 | Inline citations |
| D11 | Reuse Documents tab |
| D12 | Metadata-only spans |
| D13 | Most recent wins |
| D14 | Extraction cache |
| D15 | Tesseract deferred |
| D16 | ≤3 LLM calls |
| D17 | Pre-VLM scrubber |
| D18 | Text-first hybrid |
| D19 | Independent versions |
| D20 | Per-fact dedupe |
| D21 | Structural buckets |
| D22 | De-identified context |

If a grader names any decision, you should be able to immediately give: the tag → the why → the rejected alternative → one-sentence defense.
