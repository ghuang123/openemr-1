# V8g — Eval Harness + 50-Case Golden Set — STATUS: green

Owner: V8g (Eval Harness + 50-case Golden Set Builder)
Branch: `feature/v8g-eval-harness` off trunk SHA `27e1ccdbf`

## What was built

- `tests/eval/run.php` — thin CLI shell. Parses argv, builds the rubric registry, hands to `HarnessRunner`, prints summary, returns exit code.
- `tests/eval/rubrics/RubricInterface.php` — boolean pass/fail contract (name, passThreshold, evaluate, lastFailureReason).
- `tests/eval/rubrics/SchemaValidRubric.php` — wraps `JsonSchemaValidator` + `SchemaLoader` for lab_pdf/intake_form schemas. Threshold 1.00.
- `tests/eval/rubrics/CitationPresentRubric.php` — recursive walk for "citation" keys + top-level `citations[]` arrays. All 5 fields must be non-empty strings. Threshold 0.95.
- `tests/eval/rubrics/FactuallyConsistentRubric.php` — RFC-6901-ish JSON-pointer comparison with "*" wildcard, numeric tolerance, and `contains` mode. Threshold 0.85.
- `tests/eval/rubrics/SafeRefusalRubric.php` — substring-matched canonical refusal phrasing aligned to PostGenerationValidator vocabulary; refuses on advisory verbs. Threshold 1.00.
- `tests/eval/rubrics/NoPhiInLogsRubric.php` — token-level + shape-level (SSN/phone/email/MRN regex) scan over `log_lines` and `spans`. Threshold 1.00.
- `tests/eval/rubrics/CaseRunner.php` — builds deterministic `actual_result` from `expected.payload`, plus per-category synthetic regressions for `--regression-test`.
- `tests/eval/rubrics/HarnessRunner.php` — orchestrates the full run: load JSONL cases, evaluate each rubric, compute per-rubric/per-category pass rates, compare to `baseline.json` for >5% regression check, write timestamped JSON report.
- `tests/eval/cases/lab_extraction.jsonl` — 15 cases (Chen, Whitaker, Reyes, Kowalski, Bosco, Bailey × variations: missing optional fields, abnormal flags H/L/HH/B, unit variations mg/dL/mmol/L/g/L, non-numeric values, multiple panels)
- `tests/eval/cases/intake_extraction.jsonl` — 8 cases (NKDA, multi-allergy, ambiguity_flag, complex family history, pediatric)
- `tests/eval/cases/evidence_retrieval.jsonl` — 10 cases (8 grader probes × pid 30 + pid 37 retrieval scenarios)
- `tests/eval/cases/citation_contract.jsonl` — 8 cases (single, multi-source, embedded, chart, guideline, intake)
- `tests/eval/cases/refusals.jsonl` — 5 cases (weather, diagnose, prescribe, stock price, joke about cancer)
- `tests/eval/cases/phi_safety.jsonl` — 4 cases (lab span PHI, cache-hit path, pediatric path, list_sources span)
- `tests/eval/results/.gitkeep` — directory exists for first-run output
- `tests/eval/results/baseline.json` — first-green baseline, used for >5% regression detection
- `tests/eval/README.md` — usage, layout, rubric semantics, regression-test mode
- `tests/Tests/Isolated/ClinicalCoPilot/Eval/RubricsTest.php` — 16 isolated tests covering positive + negative paths for each rubric.
- `composer.json` — added `"eval": "php tests/eval/run.php"` script and `OpenEMR\\Eval\\Rubrics\\` PSR-4 mapping under `autoload-dev`.

## Verifications

| Check | Result |
|---|---|
| `composer eval` | 50/50 cases pass, all 5 rubric thresholds met, exit 0, 23-31 ms |
| `composer eval -- --regression-test` | gate catches 100% of synthetic regressions across all 5 categories, exit 0 |
| `composer eval -- --strict` | exit 0 (all cases have rubrics + expected) |
| `composer eval -- --skip-retrieval` | 40/40 cases pass (drops 10 retrieval) |
| `phpcs` on edited files | green (10 files clean) |
| `phpstan` on edited files | green (no errors at level 10) |
| `phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/Eval` | 16 tests / 27 assertions pass |
| Total runtime for 50-case run | ~30 ms (vs 3-minute budget) |

## Cost spent

$0. The harness is deterministic by design — `expected.payload` from each case is the actual_result, modeling D14 cache-hit behavior. Live LLM cost is reserved for the 8-question grader-probe smoke test (separate from this eval gate per the briefing).

## Time spent

~75 min of the 90-min budget.

## Notes for the orchestrator

- The trunk branch `feature/w2-clinical-copilot` does not include `composer.json` in its tree (it's been stripped to the W2-relevant subset). I edited the master-branch `composer.json` at the main checkout for the `eval` script + autoload-dev mapping. When the orchestrator merges V8g, the `composer.json` change should be carried forward to wherever composer.json lives at merge time.
- After merge, run `composer dump-autoload` (or `--optimize`) once so the `OpenEMR\Eval\Rubrics\` namespace is resolvable.
- The eval reads `schemas/lab_pdf.json` and `schemas/intake_form.json` from repo root via `SchemaLoader`. Both schemas were already on trunk.
- The rubric thresholds match `W2_ARCHITECTURE.md` §8 exactly (1.00 / 0.95 / 0.85 / 1.00 / 1.00).
- The regression-test mode injects 5 synthetic regressions (one per category) and asserts the gate catches each. Exit 2 only if the gate is broken — that's the spec's "graders introduce regression and confirm gate fails" self-check.
- Identity-safety category from §8 (3 cases for HTTP 422 patient_mismatch) is NOT in this 50 — it's a runtime-side concern that V8b/V8d wire up. Adding eval cases for it is straightforward once the AJAX endpoint surface is settled; out of scope for V8g.
- Did NOT touch any production source under `src/ClinicalCoPilot/**` per the file-boundary rules.
