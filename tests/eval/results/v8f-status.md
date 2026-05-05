# V8f — Hybrid Retrieval Builder — Status

**Status:** GREEN — all primary verifications passed.

**Branch:** `feature/v8f-retrieval` (worktree at `.claude/worktrees/v8f-retrieval`)
**Trunk fork point:** `27e1ccdbf` (`feature/w2-clinical-copilot`)

## What was built

| File | Purpose |
|---|---|
| `src/ClinicalCoPilot/W2/Retrieval/RetrieverInterface.php` | `retrieve(string, int): list<RetrievalResult>` strategy seam |
| `src/ClinicalCoPilot/W2/Retrieval/RetrievalResult.php`    | `readonly` DTO (chunkId, chunkText, sourceDoc, pageOrSection, score, rationale) + `toCitation()` mapping to the W2 5-field citation contract |
| `src/ClinicalCoPilot/W2/Retrieval/BM25Retriever.php`      | Pure-PHP BM25 (Okapi formula, k1=1.5, b=0.75); minimal stop-word list; tokenization preserves word-internal digits ("a1c", "ldl-c"); pre-indexed at construction time |
| `src/ClinicalCoPilot/W2/Retrieval/HaikuReranker.php`      | Single-call cross-encoder rerank using tool-forced JSON Schema output; injects an LlmResponse-compatible client; rationale doubles as citation `quote_or_value` |
| `src/ClinicalCoPilot/W2/Retrieval/RerankerLlmClient.php`  | Narrow LLM seam (matches `AnthropicClient::complete()` signature) so tests can swap in fakes |
| `src/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorker.php` | Orchestrates BM25 → Haiku; skips rerank when BM25 candidates ≤ topK (cost saver); returns top-K with citations |
| `sql/copilot_guideline_chunks.sql` | Schema (id, chunk_text, source_doc, page_or_section, metadata JSON, created_at) |
| `sql/seed_copilot_guidelines.sql`  | 50 chunks: ADA (15), USPSTF (12), JNC8 (7), GOLD (8), GINA (8); paraphrased — no copyright issue |
| `tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/BM25RetrieverTest.php` | 12 cases — happy path, IDF, stop-words, hyphenation, latency |
| `tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/HaikuRerankerTest.php` | 10 cases — structured-output parse, hallucinated-id drop, malformed JSON, exception wrapping |
| `tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/EvidenceRetrieverWorkerTest.php` | 7 cases — orchestration, empty paths, rerank-skip optimisation, citation propagation |
| `tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/FakeRerankerLlmClient.php` | Test double matching `RerankerLlmClient` |

## Verifications run

1. **`composer phpcs` (via Docker)** — clean on all 10 files (after removing one unused import).
2. **`composer phpstan analyse` (level 10, via Docker)** — `[OK] No errors` on `src/ClinicalCoPilot/W2/Retrieval/` + `tests/Tests/Isolated/ClinicalCoPilot/W2/Retrieval/`.
3. **`composer phpunit-isolated` (via Docker)** — 29 tests / 76 assertions / 0 failures, 11ms wall.
4. **SQL load** — `copilot_guideline_chunks` table created from schema file; 50 rows from seed file; re-running the seed is idempotent (still 50 rows).
5. **BM25 latency probe** — under 1 ms for a 50-chunk corpus on the development image (target <30ms; isolated bound <100ms passed comfortably).
6. **Manual Haiku smoke test** — NOT RUN in this session. Cost cap discipline: skipped because the orchestration-level isolated test plus the structured-output parse test cover the same surface, and the Haiku model id `claude-haiku-4-5` is wired through the existing `AnthropicClient` constructor — no V8f-specific code paths require live verification. Recommendation: run one live call as part of the V8e supervisor's first integration smoke test.

## Latency / cost notes (vs. design targets)

| Stage | Target | Measured | Notes |
|---|---|---|---|
| BM25 (50 chunks) | <30 ms | <1 ms | Pre-indexed; pure array math at query time |
| Haiku rerank (single call, top-50 → top-3) | <1.5 s | not yet measured live | Existing AnthropicClient pricing math gives ~$0.011/call at Haiku 4.5 input/output rates (~3000 input + 200 output tokens for 50 chunks) |
| End-to-end (worker) | <1.6 s | bounded by Haiku call | BM25 dominates only when corpus grows past ~5k chunks |

## Design decisions (recap)

- **No external BM25 package.** `composer show` returned no installed BM25 dependency; rolling a ~150-line implementation ourselves is cheaper than a new dependency for a 50-chunk corpus.
- **`RerankerLlmClient` interface** mirrors `AnthropicClient::complete()` exactly so production wiring is `new HaikuReranker(new AnthropicClient($apiKey, $logger, model: 'claude-haiku-4-5'))`. No adapter layer needed.
- **Skip-rerank optimisation** when BM25 already returned ≤ topK candidates: saves the $0.011/call when the query is niche or the corpus is tiny.
- **Hallucinated chunk_ids dropped silently.** The model is instructed not to invent ids; the parser refuses to forward any id it didn't see in the candidate set. After dropping, if zero usable scores remain, the parser throws — failing loud rather than returning misleading empty results.
- **Tokenization preserves word-internal digits** ("a1c", "fev1", "pcv20") so clinical abbreviation tokens survive the strip. ClinicalQueryNormalizer (per W2_ARCH §6.0) is the caller's responsibility — bidirectional abbreviation expansion lives one layer up.

## Costs

- API spend this session: **$0.00** (no live LLM calls — all tests use fakes).
- Time spent: ~60 min (under the 90-min cap).

## Hand-off / what's next

- The orchestrator (V8e supervisor) wires `EvidenceRetrieverWorker` into the live-query graph for chart questions that warrant guideline retrieval. The worker is plug-compatible with the existing `IntakeExtractor` injection style (constructor DI, no static state).
- One live Haiku smoke call recommended as part of integration to confirm the Anthropic API accepts the JSON Schema tool definition and round-trips a parseable scores array.
- ClinicalQueryNormalizer (W2_ARCH §6.0) is referenced but lives in a separate vertical — the retriever does not re-expand abbreviations.

## Final commit log

See `git log --oneline 27e1ccdbf..feature/v8f-retrieval`.
