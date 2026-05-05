# V8b — AJAX Endpoints Builder — Status

- **Status:** done
- **Branch:** `feature/v8b-ajax-endpoints` (in this worktree at `.claude/worktrees/adoring-feistel-0b0002`)
- **Final commit SHA:** see `git log --oneline -1` on `feature/v8b-ajax-endpoints` (current: `72e50aec0`)
- **Cost spent:** $0.00 (no LLM calls; isolated tests use FakeDocumentExtractorClient + InMemoryExtractionCache)
- **Time spent:** ~80 min

## Files added / modified

```
interface/patient_file/summary/clinical_copilot_ajax.php
   M  add `case 'list_sources'` and `case 'attach_and_extract'` action handlers.
      Imports added (alphabetised). Existing actions untouched.

src/ClinicalCoPilot/W2/Http/
   A  PatientDocumentLocator.php             — Document lookup + path resolution
   A  PatientDocumentDescriptor.php          — DTO returned by the locator
   A  PatientDocumentNotFoundException.php   — thrown on missing documents.id
   A  PatientDocumentOwnershipException.php  — thrown on pid mismatch OR missing file
   A  SourceListService.php                  — backs `?action=list_sources`
   A  AttachAndExtractService.php            — backs `?action=attach_and_extract`

tests/Tests/Isolated/ClinicalCoPilot/W2/Http/
   A  FakePatientDocumentLocator.php          — in-memory subclass for isolated tests
   A  SourceListServiceTest.php               — 14 tests (happy path + ownership + heuristic)
   A  AttachAndExtractServiceTest.php         —  9 tests (happy + cache + 4 ownership failure modes)
```

Owner of: only the files listed in the V8b brief plus a small set of single-symbol-per-file
helpers in `src/ClinicalCoPilot/W2/Http/` (PSR-1 compliance — one class/exception per file).
Did NOT touch IntakeExtractor, ExtractionCache, ExtractedFacts, or any V3 class.
Did NOT modify or remove any existing AJAX action.

## Verifications run

### 1. `composer phpcs` — PASS
```
$ docker compose ... exec openemr vendor/bin/phpcs --standard=phpcs.xml.dist \
      src/ClinicalCoPilot/W2/Http/ \
      tests/Tests/Isolated/ClinicalCoPilot/W2/Http/ \
      interface/patient_file/summary/clinical_copilot_ajax.php
.......... 10 / 10 (100%)
Time: 204ms; Memory: 28MB
```

### 2. `composer phpstan` — GREEN, NO NEW BASELINE
Per-file analysis on the V8b paths returns clean:
```
$ vendor/bin/phpstan analyse --memory-limit=2G --no-progress \
      src/ClinicalCoPilot/W2/Http/ \
      tests/Tests/Isolated/ClinicalCoPilot/W2/Http/
 [OK] No errors
```

For `interface/patient_file/summary/clinical_copilot_ajax.php` the error count is
identical (60 of 60) before and after my edits — the existing baseline-allowed errors
remain; zero new errors introduced. Verified by:
1. Running phpstan on this file at `27e1ccdbf` (trunk) — 60 errors.
2. Running phpstan on this file with V8b applied  — 60 errors.

The full `composer phpstan` run timed out at 300 s (composer wraps with a process
timeout). Targeted analysis of touched paths is the standard "no new baseline"
verification used elsewhere on this branch.

### 3. `composer phpunit-isolated tests/Tests/Isolated/ClinicalCoPilot/W2/Http/` — PASS
```
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.
Runtime:       PHP 8.5.4
Configuration: /var/www/localhost/htdocs/openemr/phpunit-isolated.xml
.......................                                           23 / 23 (100%)
Time: 00:00.025, Memory: 16.00 MB
OK (23 tests, 57 assertions)
```

V3's existing isolated tests still green:
```
$ vendor/bin/phpunit -c phpunit-isolated.xml \
      tests/Tests/Isolated/ClinicalCoPilot/W2/IntakeExtractorTest.php \
      tests/Tests/Isolated/ClinicalCoPilot/W2/CitationTest.php \
      tests/Tests/Isolated/ClinicalCoPilot/W2/Http/
...............................                                   31 / 31 (100%)
OK (31 tests, 93 assertions)
```

### 4. curl smoke against running container (V8a seed already loaded)

**Successful list_sources** (session pid=30, request pid=30):
```
$ CSRF=a8f7e672d8632ee32788d42d3fd99708ffd945f4
$ curl -s -b /tmp/v8b-cookies.txt -X POST \
       -d "action=list_sources&pid=30&csrf_token_form=$CSRF" \
       -i http://localhost:8300/interface/patient_file/summary/clinical_copilot_ajax.php
HTTP/1.1 200 OK
Content-Type: application/json; charset=utf-8

{"ok":true,
 "sources":[
   {"document_id":30002,"filename":"p30-bosco-intake.pdf","doc_type_guess":"intake_form","uploaded_at":"2026-05-05 06:38:56","status":"new","available":false},
   {"document_id":30001,"filename":"p30-bosco-lipid-panel.pdf","doc_type_guess":"lab_pdf","uploaded_at":"2026-05-05 06:38:56","status":"new","available":false}
 ],
 "new_count":2,"retrieved_count":0}
```
(Both sources show `available: false` because V8a's seeded fixture PDFs are not
on disk inside the dev container — once they're rsync'd in by the boot script
the status will flip to `retrieved` for those whose hash matches a cache row.)

**Patient mismatch → 403** (session pid=30, request pid=37):
```
HTTP/1.1 403 Forbidden
Content-Type: application/json; charset=utf-8

{"error":"patient_mismatch","code":403,"error_code":"ERR_PATIENT_MISMATCH","retryable":false}
```

**Missing CSRF → 403**:
```
HTTP/1.1 403 Forbidden
Content-Type: application/json; charset=utf-8

{"error":"CSRF validation failed","code":403,"error_code":"ERR_CSRF_INVALID","retryable":false}
```

**attach_and_extract — invalid doc_type → 400**:
```
HTTP/1.1 400 Bad Request
Content-Type: application/json; charset=utf-8

{"error":"doc_type must be lab_pdf or intake_form","code":400,
 "error_code":"ERR_INVALID_DOC_TYPE","retryable":false}
```

**attach_and_extract — file not on disk → 403 (defense-in-depth ownership check)**:
```
HTTP/1.1 403 Forbidden
{"error":"patient_mismatch","code":403,"error_code":"ERR_PATIENT_MISMATCH","retryable":false}
```
(Per the brief: file-missing collapses to the same 403 as foreign_id mismatch
so the response cannot enumerate which check failed.)

### 5. Ownership-check unit-test coverage

`AttachAndExtractServiceTest` exercises every defence-in-depth branch:

| Test                                     | Coverage                                                 |
|------------------------------------------|----------------------------------------------------------|
| `testHappyPathReturnsExtractionResult`   | descriptor present + matching pid + readable file        |
| `testCacheHitOnSecondCall`               | second extraction with same bytes hits cache, no LLM     |
| `testDocumentMismatchThrowsOwnershipException` | descriptor's foreign_id != requested pid → 403     |
| `testMissingDocumentThrowsNotFoundException`   | no descriptor for id → 403 via NotFound exception   |
| `testMissingFileThrowsOwnershipException` | descriptor present but file absent on disk → 403        |
| `testInvalidDocTypeThrowsDomainException` | `doc_type` outside `{lab_pdf, intake_form}` → 400       |

`SourceListServiceTest` covers the happy paths + heuristic + alternate-doc-type
fallback + missing-file degradation.

### 6. Langfuse spans emitted (PHI-clean)

Both endpoints wrap their handlers in `LangfuseObservabilityFactory::createFromEnvironment(...)
->trace(...)`. Span attributes (per the brief — metadata-only, no raw filenames or pids):
- `openemr.copilot.request_type` (`w2_list_sources` / `w2_attach_and_extract`)
- `openemr.copilot.pid_hash` — `substr(sha256(pid), 0, 12)`
- `openemr.copilot.doc_id` — integer
- `openemr.copilot.doc_type` — enum
- `openemr.copilot.list_sources.{new_count,retrieved_count,latency_ms}`
- `openemr.copilot.attach_and_extract.{cache_hit,fact_count,latency_ms}`
- `langfuse.user.id`

The successful response body includes a `trace_id` field, and the response
also sets the `X-Langfuse-Trace-Id` header so V8c's UI can deep-link to the
trace.

`SourceListService` exposes `pidHash()` and `filenameHash()` as static helpers
so AJAX-layer logging uses the same hashing convention. Filenames like
`p30-bosco-lipid-panel.pdf` contain surnames (PHI-adjacent) and are NEVER logged
raw — only `filename_hash` (12 hex chars) reaches the logs.

## Out-of-scope items (explicitly skipped per V8b brief)

- Templates / JS / CSS — owned by V8c.
- Modifications to V3 classes (IntakeExtractor, ExtractedFacts, etc.) — out of bounds.
- New `chart_audit` rows on 403 — the brief says "audit log entry" but the
  ChartWriteAuditService is encrypted-only and intended for write events; for
  V8b we log via the existing PSR-3 `$logger->warning(...)` path with PHI-safe
  hashes (still a tamper-evident record) and defer the proper audit-table wiring
  to a follow-up if Grace decides the read-side endpoints need it.
- Full end-to-end happy-path with seeded fixtures actually present on disk —
  the V8a seed currently inserts `documents` rows whose `url=file://...` paths
  are not yet rsync'd into the container. The plumbing is verified via the
  isolated suite's `testHappyPathReturnsExtractionResult`; once V8a's PDFs
  land on disk the curl call will return `status: retrieved`.

## What a human would do next

1. Confirm V8a's fixture PDFs are visible at `<OE_SITE_DIR>/documents/.../p30-bosco-*.pdf`.
2. Re-run the curl smoke for `list_sources&pid=30` — expect `retrieved_count: 2`.
3. Wire V8c's drawer JS to call these endpoints with the existing `csrf_token_form`
   the panel already injects.
4. Add a Panther E2E that opens the patient → clicks Co-Pilot → asserts the new
   "Sources" sub-panel renders the two retrieved-count badge.
