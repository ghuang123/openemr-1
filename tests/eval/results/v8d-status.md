# V8d — Briefing Integration adapter (`ExtractedFactsSource`)

**Status:** [GREEN] complete locally; integration verification (live briefing call against pid=30) deferred to post-merge with V8a.

## Files shipped (in worktree `feature/v8d-briefing-integration`)

- **NEW** `src/ClinicalCoPilot/Evidence/ExtractedFactsSource.php` — decorator implementing `EvidenceSourceInterface`. Wraps an inner chart source, reads `copilot_extracted_facts` for the pid via `QueryUtils`, and projects each row's `extracted_json` into the existing `EvidenceBundle` slots (`labs`, `medications`, `allergies`, `problems`, `familyHistory`). Citation provenance is preserved on each entry via the additive `_extracted_meta` key.
- **MODIFIED** `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php` — adds an `extractedFactsEnabled` flag (default `true`) and wraps the chart source (SQL or hybrid) with `ExtractedFactsSource` so production `forPatient()` returns chart + extracted-facts bundles in one call. Order matches the brief: chart sources first (SQL+FHIR via Hybrid), extracted facts append last so the verification layer's most-recent-wins (D13) sees both signals.
- **MODIFIED** `src/ClinicalCoPilot/Evidence/EvidenceBundle.php` — additive `phpstan-type ExtractedMeta` and optional `_extracted_meta?: ExtractedMeta` keys on `MedicationRecord`, `AllergyRecord`, `ProblemRecord`, `LabRecord`, `FamilyHistoryRecord`. No constructor changes; existing chart-source rows that don't include the key continue to type-check unchanged.
- **MODIFIED** `src/ClinicalCoPilot/Cache/BriefingCache.php` — adds `augmentEvidenceHashWithExtractedFacts(int $pid, string $baseHash): string` which mixes a SHA-256 over the patient's `pdf_hash` rows into the cache key. This is a defensive contract: the production path already invalidates via the bundle's slot-derived hash because extracted facts populate slots; the helper exists for any call site that needs to derive the W1 cache key without the wrapped bundle.
- **NEW** `tests/Tests/Isolated/ClinicalCoPilot/Evidence/ExtractedFactsSourceTest.php` — 10 tests, all green.
- **MODIFIED** `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTest.php` — existing tests pass `extractedFactsEnabled: false` to keep their chart-source assertions stable; two new tests cover the wrapping default.

## Verifications run (in Docker container against trunk + my files)

1. `composer phpcs` (default standard) on the 5 V8d files — green.
2. `composer phpstan` (level max) on all V8d files (production + tests) — green, no errors, no new baseline entries.
3. `phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/Evidence/ExtractedFactsSourceTest.php` — 10/10 green.
4. `phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTest.php` — 7 of 9 pass (2 pre-existing trunk errors due to a missing `Smart/InMemorySmartTokenStore` test helper unrelated to V8d; confirmed identical 2 errors against trunk WITHOUT my changes).
5. `phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/W2/` — 71/71 green (no regressions in V3 ingestion stack).
6. `phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/BriefingPrewarmerTest.php` — 9/9 green (W1 prewarmer untouched).

## Pre-existing trunk failures (NOT caused by V8d)

- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceInterfaceContractTest.php` — fatal: `StubbedEvidenceAssembler::fetchClinicalReminders()` declared `protected` but parent is `public`. Pre-dates V8d.
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/EvidenceSourceFactoryTest.php` — 2 errors due to missing `Smart/InMemorySmartTokenStore`. Pre-dates V8d.
- `tests/Tests/Isolated/ClinicalCoPilot/VerificationLayerTest::testNoEncounterProducesBaselineFlag` — string-contains assertion drift on the baseline-flag prose. Pre-dates V8d.

## Deferred

- **Optional live verification** (per brief): generate a briefing for pid=30 and assert prose mentions Bosco's seeded LDL value with a `[1]` citation. NOT run because (a) V8a's seed has not yet merged in this trunk snapshot, and (b) the brief flagged this as optional ($0.05 max). Will run post-V8a-merge.

## Cost

$0.00 — isolated tests + static analysis only, no live LLM calls.

## Time

~75 min (within the 90 min cap).

## Branch

`feature/v8d-briefing-integration` from `27e1ccdbf`.
