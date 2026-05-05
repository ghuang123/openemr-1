# V8e — W2 Supervisor + 2-Worker graph builder

**Branch:** `feature/v8e-supervisor` (worktree: `.claude/worktrees/v8e-supervisor`)
**Trunk:** `feature/w2-clinical-copilot @ 27e1ccdbf`
**Cap consumed:** $0 (isolated tests only — no Anthropic key required)
**Time spent:** ~75 minutes

## What shipped

PHP-native supervisor for the W2 worker graph (extraction → maybe-retrieval → synthesis), wiring three handoffs as Langfuse child spans under a `w2.supervisor` parent. Routing is fully sequential — no `while` loops, no agentic re-entry. The 3-LLM-calls iteration cap (D16) is structural, not runtime.

### New files (production)
- `src/ClinicalCoPilot/W2/Supervisor/CoPilotW2Supervisor.php` — main supervisor, `run(SupervisorContext): SupervisorRunResult`
- `src/ClinicalCoPilot/W2/Supervisor/RoutingDecision.php` — closed enum of 6 routing reasons
- `src/ClinicalCoPilot/W2/Supervisor/HandoffEvent.php` — readonly value object, `toSpanAttributes()`
- `src/ClinicalCoPilot/W2/Supervisor/SupervisorContext.php` — request DTO with the abnormal/question predicate
- `src/ClinicalCoPilot/W2/Supervisor/SupervisorRunResult.php` — result envelope; carries the handoff trail
- `src/ClinicalCoPilot/W2/Supervisor/DocumentToExtract.php` — extractor handoff descriptor
- `src/ClinicalCoPilot/W2/Supervisor/IntakeExtractorPort.php` — port for IntakeExtractor (V3 stays untouched)
- `src/ClinicalCoPilot/W2/Retriever/RetrieverInterface.php` — stub interface for V8f to implement
- `src/ClinicalCoPilot/W2/Retriever/RetrievalResult.php` — retriever output DTO
- `src/ClinicalCoPilot/W2/Synthesis/BriefingSynthesizerInterface.php` — port wrapping W1 CoPilotService
- `src/ClinicalCoPilot/W2/Synthesis/SynthesisResult.php` — synthesis output DTO

### New files (tests)
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/CoPilotW2SupervisorTest.php` — 6 test methods covering paths A/B/C, iteration cap, handoff logging, no-while-loop reflection check
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/HandoffEventTest.php` — VO guards + canonical-name mapping (5 test methods)
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/FakeIntakeExtractor.php`
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/FakeEvidenceRetriever.php`
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/FakeBriefingSynthesizer.php`
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/SpyObservabilityService.php`
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/SpyObservedSpan.php`
- `tests/Tests/Isolated/ClinicalCoPilot/W2/Supervisor/FrozenClock.php` — PSR-20 ClockInterface impl

## Verifications

| Check | Result |
|---|---|
| `php -l` (syntax) on all 14 new files | clean |
| `composer phpcs` on supervisor + tests | clean (19/19) |
| `composer phpstan` (level 10) on supervisor + tests | clean (No errors) |
| `composer phpunit-isolated tests/.../W2/Supervisor` | **11/11 pass, 62 assertions** |
| Code review: zero `while` loops in CoPilotW2Supervisor.php | confirmed (only mentioned in docblock; reflection-based test asserts) |

## Test paths covered

| Path | Inputs | LLM calls | Decision sequence |
|---|---|---|---|
| A | no abnormal, no question | 2 | EXTRACTION_DOCS_PENDING → RETRIEVAL_SKIPPED → SYNTHESIS_READY_TO_ANSWER |
| B | abnormal labs | 3 | EXTRACTION_DOCS_PENDING → RETRIEVAL_ABNORMAL_VALUES → SYNTHESIS_READY_TO_ANSWER |
| C | doctor question | 3 | EXTRACTION_DOCS_PENDING → RETRIEVAL_DOCTOR_QUESTION → SYNTHESIS_READY_TO_ANSWER |
| D | iteration cap (4 input combinations) | ≤ 3 in all | structurally enforced |
| E | handoff logging | n/a | parent `w2.supervisor`, 3 children with `decision_reason` attrs |

## What's NOT in scope (correctly deferred)

- The actual BM25 + Haiku retriever implementation (V8f owns)
- DI wiring of `IntakeExtractorPort` to the real `IntakeExtractor` (production adapter, separate task)
- `BriefingSynthesizerInterface` adapter to W1 `CoPilotService` (production adapter, separate task)

The supervisor's contract is stable: V8f swaps in its real `RetrieverInterface` impl with a one-line DI change.

## D16 invariant — structural, not runtime

`CoPilotW2Supervisor::dispatch()` has exactly 3 dispatch sites in fixed order:
1. extraction (always logged; LLM cost iff `EXTRACTION_DOCS_PENDING`)
2. retrieval (always logged; LLM cost iff not `RETRIEVAL_SKIPPED`)
3. synthesis (always; always LLM-costed)

Adding a 4th LLM-invoking step requires:
- a new `RoutingDecision` case
- a new dispatch block in `dispatch()`
- raising `MAX_LLM_CALLS_PER_REQUEST`

…all of which are reviewable as one structural change. There is no `while` loop, no recursion, no agentic re-entry — re-firing a worker is impossible by construction.

## PHI discipline

All span attributes are scalar metadata (counts, decision reasons, latencies). The doctor's question is hashed (SHA-256, 12-char prefix) before any span attribute reference; the raw question never traverses. Lab values, extracted facts, and chart fragments NEVER enter span attributes.
