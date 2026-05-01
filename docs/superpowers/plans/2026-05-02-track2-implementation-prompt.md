# Track 2 — Implementation Prompt (FHIR Adapter — 4 Resources)

> **Audience:** A fresh coding subagent (Sonnet 4.6 or Opus 4.7) dispatched after Track 3 (SMART client) lands.
>
> **Status:** DRAFT — pre-staged while Track 3 runs.
>
> **Why no separate spec doc:** Track 2 was not in the original 4-spec dispatch (Step 1 of FHIR_TOMORROW_HANDOFF authorized only Tracks 1, 3, 7 #1 specs + capability matrix + risk register). The orchestrator folds spec + implementation instructions into this single prompt, since the scope is well-defined by the Track 1 spec's "FhirEvidenceSource" stub contract and the capability matrix's 4-resource scope.
>
> **Reference docs:**
> - `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — what 4 resources are in scope
> - `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` — EvidenceSourceInterface contract + KNOWN_FHIR_LOSSY_FIELDS registry §6 (deferred; ships HERE)
> - `docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md` — SmartFhirClient contract

---

## SUBAGENT PROMPT — copy from here ↓

You are implementing Track 2 of the Clinical Co-Pilot FHIR hybrid plan: the FHIR adapter that fills in the `FhirEvidenceSource` stub (Track 1) with a real implementation. It uses Track 3's `SmartFhirClient` to fetch 4 FHIR R4 resources from an external EHR and maps them to OpenEMR's existing evidence shape so the Co-Pilot's downstream code (verifier, validator, prompt builder) can consume them transparently.

You are NOT building reminders-over-FHIR (locked decision: SQL-only forever — Track 5 owns the merge), Phase 1 evidence types (Track 6), or the hybrid orchestrator (Track 5).

### REQUIRED READING (in order; do not skip)

1. `docs/FHIR_TOMORROW_HANDOFF.md` — locked decisions, dependency graph, DoD template.
2. `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — exact v1 scope (4 resources: Patient, Condition, AllergyIntolerance, Observation/lab).
3. `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` — EvidenceSourceInterface contract + the deferred KNOWN_FHIR_LOSSY_FIELDS registry (§6; you ship it).
4. `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php` (Track 1).
5. `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php` (Track 1 stub — you replace its body).
6. `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` (the SQL adapter — its return shape is the contract you must match exactly).
7. `src/ClinicalCoPilot/Smart/SmartFhirClient.php` (Track 3 — your FHIR transport).
8. `src/Services/FHIR/FhirAllergyIntoleranceService.php` lines 138-152 — canonical lossy mapping reference (8 severity → 3 criticality).
9. `src/Services/FHIR/FhirPatientService.php` — read shape for OpenEMR's Patient FHIR mapping (reference, not modified).
10. `tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` (Track 1) — FHIR side currently `markTestSkipped`; you enable it.
11. `CLAUDE.md` — coding standards.

### LOCKED DECISIONS (do NOT relitigate)

- **4 resources only.** Patient, Condition, AllergyIntolerance, Observation (laboratory category only). MedicationRequest, Encounter, Vitals Observations, Immunizations, etc. are explicitly out of v1.
- **Reminders SQL-only forever.** `FhirEvidenceSource` does NOT serve reminders. If asked, throw `\LogicException("Reminders are SQL-only; use the SQL adapter or wait for Track 5 hybrid orchestrator.")`. Track 5 will own the SQL+FHIR merge.
- **Single-tenant v1.**
- **R4 only.**
- **No bundle transactions.**
- **No FHIR writes.** Track 2 is read-only. Writes stay 100% SQL.
- **Sandbox is the engineering target.** Real EHR parity gates v1 release at Checkpoint #3, not Track 2's DoD.

### ORCHESTRATOR SIMPLIFICATIONS (relative to what a "complete" Track 2 spec might propose)

Five simplifications, all biased toward "ship the simplest thing that works for the 4 sandbox resources":

1. **Single-commit implementation, no Phase 1/Phase 2 split.** Track 2 has zero production consumer at the default flag value (`COPILOT_EVIDENCE_SOURCE=sql`); flipping the flag to `fhir` is the only consumer. No production hot path to be careful of phasing.

2. **No bulk export, no `_include`, no `_revinclude`, no batch.** Single-resource fetches per resource type, sequentially. v1 sandbox + 1 EHR doesn't justify the complexity. If 2+ EHRs need batching, that's a v2 task.

3. **No client-side FHIR validation.** Trust the SMART Health IT sandbox's validation; trust Epic's eventual production validation. We're not a FHIR validator. Mappers operate on a "best-effort" basis — missing fields → skip / use defaults; malformed data → log warning + skip the row, do not crash the whole bundle.

4. **No retry orchestration at the Track 2 level.** Track 3's `SmartFhirClient` already handles 401 refresh + 429 backoff + 5xx retry. Track 2's `FhirResourceFetcher` calls the client and propagates exceptions; no double-retry layer.

5. **No `_lastUpdated` filtering / incremental fetch.** Each request fetches the full active set. v1 patient charts are small enough; incremental sync is a v2 concern.

If a future PR review asks for any of these cuts, point to this paragraph.

### FILES (concrete paths)

**New files:**
- `src/ClinicalCoPilot/Evidence/Lossy/LossyField.php` — readonly value object (deferred from Track 1 per orchestrator simplification; ships HERE with Track 2's first real consumer).
- `src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php` — registry with 5 seed entries per Track 1 spec §6.4 (allergies severity, reminders, encounters provider_id, notes body composite, vitals BMI).
- `src/ClinicalCoPilot/Evidence/Fhir/FhirResourceFetcher.php` — orchestrates the 4 resource fetches via `SmartFhirClient`. Single public method `fetchAllForPatient(string $patientFhirId): FhirBundle`.
- `src/ClinicalCoPilot/Evidence/Fhir/FhirBundle.php` — internal DTO holding the 4 resource collections before mapping.
- `src/ClinicalCoPilot/Evidence/Fhir/Mapper/PatientMapper.php` — FHIR `Patient` → OpenEMR demographics shape.
- `src/ClinicalCoPilot/Evidence/Fhir/Mapper/ConditionMapper.php` — FHIR `Condition` → OpenEMR `lists` (problem) shape.
- `src/ClinicalCoPilot/Evidence/Fhir/Mapper/AllergyIntoleranceMapper.php` — FHIR `AllergyIntolerance` → OpenEMR `lists` (allergy) shape; populates the lossy severity collapse.
- `src/ClinicalCoPilot/Evidence/Fhir/Mapper/LabObservationMapper.php` — FHIR `Observation` (category=laboratory) → OpenEMR `procedure_result`-like shape.
- `src/ClinicalCoPilot/Evidence/Fhir/Exception/FhirMappingException.php` — domain exception for malformed-data-skip events (warning-level, not crash).
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Lossy/LossyFieldTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Lossy/KnownLossyFieldsTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Fhir/PatientMapperTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Fhir/ConditionMapperTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Fhir/AllergyIntoleranceMapperTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Fhir/LabObservationMapperTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/Fhir/FhirResourceFetcherTest.php` (mocked SmartFhirClient)
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/FhirEvidenceSourceTest.php` (replaces / extends Track 1's stub-throws test)

**Modified files:**
- `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php` — replace stub with real implementation. Constructor takes `FhirResourceFetcher` + 4 mappers + `LoggerInterface`. `assemble(int $pid)` and `assembleForPatient(int $pid)` orchestrate fetch + map + assemble OpenEMR-shaped output.
- `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php` — the `'fhir'` branch now constructs a real `FhirEvidenceSource` with all dependencies (factory needs `SmartFhirClient` injected; orchestrator confirms this is acceptable factory growth).
- `tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` — enable the FHIR side (remove `markTestSkipped`); add per-field hash parity comparison; lossy fields covered by the registry are exempted from the comparison.
- 3 production call sites of `EvidenceSourceFactory` (clinical_copilot_ajax.php, CoPilotRestController.php, scripts/export_clinical_briefs.php — verified by Track 7 #1 agent) gain the `SmartFhirClient` dependency in factory construction.

**DO NOT MODIFY:**
- `docs/ARCHITECTURE.md` — DEFERRED per user rule.
- `docs/COVERAGE_MATRIX.md` (M)
- `src/ClinicalCoPilot/Dto/BriefingResponse.php` (M)
- `src/ClinicalCoPilot/Dto/ClarifyResponse.php` (M)
- Any file under `src/RestControllers/SMART/` (Authorization Server — different code path).
- Any file under `src/Services/FHIR/` (OpenEMR upstream FHIR services — read-only reference for mapping shapes).

### Resource fetch strategy

`FhirResourceFetcher::fetchAllForPatient($patientFhirId)` calls `SmartFhirClient` for each of the 4 resource types sequentially:

| Resource | Endpoint | Search params |
|---|---|---|
| Patient | `GET Patient/{patientFhirId}` | (single fetch) |
| Condition | `GET Condition` | `patient={patientFhirId}&clinical-status=active,recurrence,relapse` |
| AllergyIntolerance | `GET AllergyIntolerance` | `patient={patientFhirId}` |
| Observation (lab) | `GET Observation` | `patient={patientFhirId}&category=laboratory&_count=100` |

If any fetch returns 404, treat as empty collection (some patients have no entries in some categories). If any fetch throws `SmartReauthRequiredException` or `SmartUpstreamException`, propagate up — `FhirEvidenceSource` does NOT catch; the orchestrator (Track 5 or current call site fallback) decides whether to fall back to SQL or surface the error.

### KNOWN_FHIR_LOSSY_FIELDS registry (deferred from Track 1)

Ship the registry per Track 1 spec §6.4 with 5 entries:
1. `allergies[*].severity` (8→3 collapse)
2. `reminders[*]` (entire evidence type — N/A FHIR; permanent)
3. `encounters[*].provider_id` (int FK vs UUID ref — Track 2 maps both)
4. `notes[*].body` (composite vs sections — Track 2 composes the 400-char string client-side)
5. `vitals.BMI` (computed-on-fly vs stored — accepted variance)

CI rule: `DualAdapterParityTest` fails if a hash divergence appears in a field that is NOT in `KnownLossyFields::entries()`. This forces every new lossy mapping to be a deliberate, reviewed decision.

### Telemetry (PHI-clean)

OTel + Langfuse spans under namespace `openemr.copilot.fhir.*`:

| Attribute | Type |
|---|---|
| `openemr.copilot.fhir.resource_type` | string (Patient, Condition, AllergyIntolerance, Observation) |
| `openemr.copilot.fhir.fetch_duration_ms` | int |
| `openemr.copilot.fhir.row_count` | int (number of resources returned) |
| `openemr.copilot.fhir.mapping_status` | enum `success\|partial\|failed` |
| `openemr.copilot.fhir.lossy_fields_hit` | string (comma-joined list of field paths from registry that were exercised) |
| `openemr.copilot.fhir.skipped_rows` | int (rows skipped due to FhirMappingException) |

The Co-Pilot allowlist already covers `openemr.copilot.*` prefix — no allowlist change. Add explicit positive test entries in `tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php`.

### Verification

```bash
docker compose exec -T openemr sh -c 'cd /var/www/localhost/htdocs/openemr && vendor/bin/phpunit -c phpunit-isolated.xml --testsuite isolated 2>&1 | tail -10'
```

Expected: ≥ 182 + ~30 new tests (mappers + fetcher + lossy registry + parity rig) = ~210 tests pass.

`composer phpstan` and `composer phpcs` may have pre-existing baseline drift (per Track 1 + Track 7 #1 agent reports). Substitute focused PHPStan on new files if available; surface in return report otherwise.

`DualAdapterParityTest` requires `COPILOT_FHIR_CLIENT_ENABLED=1` and a running OpenEMR FHIR endpoint (the integration test points the FHIR client at `http://localhost:8300/apis/default/fhir/*`, hitting OpenEMR's own FHIR R4 surface — same OpenEMR instance, same DB, both adapters; the loop closes on whether OpenEMR's SQL→FHIR mapping is faithful). Mark with `@group fhir-parity` so it can be excluded from the default isolated lane.

### Single commit message

```
feat(copilot/fhir): implement FhirEvidenceSource for 4 resources + lossy registry

Track 2 — fills in Track 1's FhirEvidenceSource stub with a real
implementation that fetches Patient + Condition + AllergyIntolerance
+ Observation(lab) via Track 3's SmartFhirClient and maps them to
OpenEMR's evidence shape. Reminders are NOT served (locked decision —
SQL-only forever; Track 5 owns the SQL+FHIR merge). FHIR writes are
out of v1 (locked).

Ships the KNOWN_FHIR_LOSSY_FIELDS registry that Track 1 deferred —
5 seed entries (allergies severity 8→3, reminders gap, encounters
provider_id, notes body composite, vitals BMI). Enables the FHIR side
of DualAdapterParityTest with field-level hash parity vs SQL adapter;
registered lossy fields are exempted, anything else fails CI.

Five orchestrator simplifications relative to a "complete" FHIR
adapter spec: single-commit implementation, no bulk export / _include
/ batch, no client-side FHIR validation, no Track-2-level retry
orchestration (Track 3 owns it), no _lastUpdated filtering.

Refs: docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md (§6)
      docs/COPILOT_FHIR_CAPABILITY_MATRIX.md
Assisted-by: Claude Code
```

### Definition of Done

1. **Off-by-default flag** — `COPILOT_EVIDENCE_SOURCE=sql` default unchanged. Setting `fhir` activates Track 2's adapter. ✓ done by design.
2. **Tests green; coverage delta ≥ 0** — ~30 new tests (4 mappers + fetcher + lossy registry + parity rig wiring + FhirEvidenceSourceTest). ✓ verifiable in session.
3. **Field-level parity** — `DualAdapterParityTest` enabled. Lossy fields registered; un-registered drift fails CI. ✓ in session.
4. **Telemetry** — span attributes per the table above. PHI canary tests cover the new prefix. ✓ in session.
5. **ARCHITECTURE.md / COVERAGE_MATRIX.md** — DEFERRED per user rule.
6. **Railway smoke** — DEFERRED. Track 2 alone activates only when flag flipped to `fhir`; full flag-flipped briefing requires Track 5 (hybrid orchestrator) for reminders. Mark in return.
7. **Performance benchmark** — DEFERRED. Same reason.
8. **Code review** — DEFERRED. 2 approvals required (touches `EvidenceSourceFactory` which is safety-critical per Track 1 DoD).
9. **Rollback** — verified in session by `COPILOT_EVIDENCE_SOURCE=sql`. SQL adapter unchanged.
10. **Risk register** — update `docs/COPILOT_FHIR_RISK_REGISTER.md` row #1 (lossy mappings) to `mitigated by Track 2 (commit <sha>) + KNOWN_FHIR_LOSSY_FIELDS registry`. Risk register exempt from ARCHITECTURE.md gate (per orchestrator memory).

### Return contract

When complete, report (under 600 words):

1. Commit SHA + diff summary (file count + line counts).
2. Verification command outputs (verbatim, last 30 lines):
   - `vendor/bin/phpunit -c phpunit-isolated.xml --testsuite isolated`
   - `composer phpcs` (if runnable)
3. **DoD checklist** — each criterion `done | deferred | blocked` with one-sentence justification.
4. **Deviations** — anything you executed differently. Zero deviations = "no deviations."
5. **Open questions** — anything that surfaced needing orchestrator judgment.
6. **DualAdapterParityTest result** — paste the test output. Specifically: which fields hashed identically, which fields diverged but were registered as lossy, which (hopefully zero) fields diverged unregistered.

Do NOT push. Do NOT open a PR. Do NOT modify ARCHITECTURE.md or the protected M files.

## SUBAGENT PROMPT — copy from above ↑
