# Track 5 — Implementation Prompt (Hybrid Orchestrator)

> **Audience:** A fresh coding subagent (Sonnet 4.6 or Opus 4.7) dispatched after Track 2 (FHIR adapter) lands.
>
> **Status:** DRAFT — pre-staged while earlier tracks run.
>
> **Why no separate spec doc:** Step 1 of the handoff didn't author one. Track 5's scope is small + well-defined by Track 1's interface contract + Track 2's adapter + the locked decision that reminders are SQL-only forever. Spec + dispatch folded into this prompt.
>
> **Reference docs:**
> - `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — what the SQL+FHIR boundary looks like in v1
> - `docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md` — `EvidenceSourceInterface` contract + the registry entry that locks reminders to SQL
> - `docs/superpowers/plans/2026-05-02-track2-implementation-prompt.md` — Track 2's FHIR adapter shape

---

## SUBAGENT PROMPT — copy from here ↓

You are implementing Track 5: the hybrid orchestrator that merges the SQL adapter (`EvidenceAssembler`) with the FHIR adapter (`FhirEvidenceSource` from Track 2) so a single `EvidenceSourceInterface` implementation produces the full canonical evidence bundle even when `COPILOT_EVIDENCE_SOURCE=fhir`. This is the **gate that makes FHIR mode actually shippable** — without Track 5, FHIR mode is missing reminders + encounters + notes + vitals + meds + immunizations, which makes briefings clinically incomplete.

This is the LAST track before Checkpoint #3 (external-EHR readiness gate). Keep scope tight.

### REQUIRED READING

1. `docs/FHIR_TOMORROW_HANDOFF.md`.
2. `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` — the boundary table (what's FHIR, what's SQL).
3. `src/ClinicalCoPilot/Evidence/EvidenceSourceInterface.php` (Track 1).
4. `src/ClinicalCoPilot/Evidence/EvidenceAssembler.php` (the SQL adapter; reused as a delegate).
5. `src/ClinicalCoPilot/Evidence/FhirEvidenceSource.php` (Track 2; reused as a delegate).
6. `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php` — you modify the `'fhir'` branch.
7. `src/ClinicalCoPilot/Evidence/Lossy/KnownLossyFields.php` (Track 2) — the `reminders[*]` entry confirms the carve-out.
8. `CLAUDE.md`.

### LOCKED DECISIONS

- **Reminders always SQL.** No matter what `COPILOT_EVIDENCE_SOURCE` is set to, reminders come from `EvidenceAssembler::fetchClinicalReminders()`. This is non-negotiable. The capability matrix says it; the lossy registry says it; this prompt says it.
- **4 resources from FHIR, everything else from SQL** when flag = `fhir`. Patient, Condition (= problems), AllergyIntolerance (= allergies), Observation/lab (= labs) come from FHIR. Encounters, notes, vitals, medications, immunizations, family history, reminders all from SQL.
- **No new flag values.** `COPILOT_EVIDENCE_SOURCE` stays `sql` (default) or `fhir`. The hybrid mode IS the `fhir` mode at the user's perspective.
- **Single-tenant.**
- **R4 only.**

### THE MAIN DESIGN DECISION

When `COPILOT_EVIDENCE_SOURCE=fhir`, the factory NOW returns a `HybridEvidenceSource` (not the pure `FhirEvidenceSource`). Pure-FHIR mode (no SQL fallback for reminders/etc.) is no longer a production path — it exists only for `DualAdapterParityTest` (which tests OpenEMR-on-OpenEMR FHIR mapping fidelity, separate concern).

### ORCHESTRATOR SIMPLIFICATIONS

Three:

1. **Single-commit implementation.** One small class + factory wiring update + one parity test sanity-check that hybrid output on default flag is identical to SQL output (sanity check; not a full parity rig).

2. **No new feature flag for "pure FHIR" mode.** If anyone needs pure-FHIR for testing, they instantiate `FhirEvidenceSource` directly in test code. No config knob.

3. **Merge logic is dead-simple slice substitution, not field-level synthesis.** Take FHIR's slices for the 4 resources, take SQL's slices for everything else, concatenate. Do NOT attempt to "merge" data within a slice (e.g., FHIR conditions UNION SQL conditions) — that's a v2 feature when 2+ EHRs need cross-referencing.

### FILES (concrete paths)

**New files:**
- `src/ClinicalCoPilot/Evidence/HybridEvidenceSource.php` — implements `EvidenceSourceInterface`. Constructor takes `EvidenceAssembler` (SQL delegate) + `FhirEvidenceSource` (FHIR delegate). `assembleForPatient(int $pid)` orchestrates: call both delegates, take FHIR's 4 slices, take SQL's everything-else slices, return a merged `EvidenceBundle`.
- `tests/Tests/Isolated/ClinicalCoPilot/Evidence/HybridEvidenceSourceTest.php`
  - Default behavior: SQL slices win for non-FHIR resources; FHIR slices win for the 4 resources.
  - Reminders always come from SQL even when FHIR adapter is "active" — assert this explicitly with a stub FHIR adapter that throws if asked for reminders.
  - Empty FHIR bundle (e.g., new patient with no FHIR data) → fall back to empty FHIR slices, SQL slices unchanged.
  - FHIR adapter throws → propagate up; downstream verifier handles via `CannotAnswer`.

**Modified files:**
- `src/ClinicalCoPilot/Evidence/EvidenceSourceFactory.php` — the `'fhir'` branch now returns `new HybridEvidenceSource(SQL adapter, FHIR adapter)` instead of pure `FhirEvidenceSource`. Constructor gains another dependency (factory needs both adapters available); the 3 production call sites update accordingly.
- 3 production call sites (clinical_copilot_ajax.php, CoPilotRestController.php, scripts/export_clinical_briefs.php) update factory construction with the new dependency surface.

**DO NOT MODIFY:**
- `docs/ARCHITECTURE.md` — DEFERRED per user rule.
- `docs/COVERAGE_MATRIX.md` (M)
- `src/ClinicalCoPilot/Dto/BriefingResponse.php` (M)
- `src/ClinicalCoPilot/Dto/ClarifyResponse.php` (M)
- `src/RestControllers/SMART/*` (Authorization Server — different code path)
- `src/Services/FHIR/*` (OpenEMR upstream services — read-only reference)

### Implementation sketch

```php
namespace OpenEMR\ClinicalCoPilot\Evidence;

final class HybridEvidenceSource implements EvidenceSourceInterface
{
    /** Slices that come from the FHIR adapter when it's available. */
    private const FHIR_OWNED_SLICES = ['patient', 'problems', 'allergies', 'labs'];

    public function __construct(
        private readonly EvidenceAssembler $sqlAdapter,
        private readonly FhirEvidenceSource $fhirAdapter,
    ) {}

    public function assemble(int $pid): array
    {
        $sql = $this->sqlAdapter->assemble($pid);
        $fhir = $this->fhirAdapter->assemble($pid);

        // Take FHIR's slices for the 4 USCDI core resources; SQL's for everything else.
        $merged = $sql;
        foreach (self::FHIR_OWNED_SLICES as $slice) {
            if (isset($fhir[$slice])) {
                $merged[$slice] = $fhir[$slice];
            }
        }
        return $merged;
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        // Same delegation pattern but at the typed-bundle level.
    }
}
```

### Telemetry

OTel + Langfuse spans under `openemr.copilot.evidence_source.hybrid.*`:

| Attribute | Type |
|---|---|
| `openemr.copilot.evidence_source.hybrid.fhir_slices_present` | string (comma-joined slices the FHIR adapter returned) |
| `openemr.copilot.evidence_source.hybrid.sql_slices_present` | string (comma-joined slices the SQL adapter returned) |
| `openemr.copilot.evidence_source.hybrid.merged_slices` | string (final slice list in the merged bundle) |
| `openemr.copilot.evidence_source.hybrid.reminders_source` | enum `sql` (always — assertion-guarded) |

The `reminders_source=sql` attribute is a runtime assertion that the locked decision wasn't violated. If it ever shows anything but `sql`, page on-call.

### Verification

```bash
docker compose exec -T openemr sh -c 'cd /var/www/localhost/htdocs/openemr && vendor/bin/phpunit -c phpunit-isolated.xml --testsuite isolated 2>&1 | tail -10'
```

Expected: Track 2's baseline + ~10 new tests for HybridEvidenceSource. Coverage delta ≥ 0.

Sanity check: with `COPILOT_EVIDENCE_SOURCE=sql` (default), behavior is unchanged — the factory still returns `EvidenceAssembler` directly. Track 5 only affects the `fhir` branch.

### Single commit message

```
feat(copilot/evidence): add HybridEvidenceSource (Track 5 — SQL+FHIR merge for FHIR mode)

Track 5 — the gate that makes COPILOT_EVIDENCE_SOURCE=fhir actually
shippable. HybridEvidenceSource implements EvidenceSourceInterface
and delegates: SQL adapter for reminders + encounters + notes +
vitals + meds + immunizations + family history; FHIR adapter for
the 4 USCDI core resources (Patient, Condition, AllergyIntolerance,
Observation/lab).

When COPILOT_EVIDENCE_SOURCE=fhir, the factory now returns
HybridEvidenceSource (not pure FhirEvidenceSource). Pure-FHIR mode
exists only for DualAdapterParityTest's OpenEMR-on-OpenEMR mapping
fidelity check — not a production path.

Reminders carve-out is enforced as a runtime assertion: span
attribute openemr.copilot.evidence_source.hybrid.reminders_source
is checked at every assembly call and must equal 'sql'.

Three orchestrator simplifications: single-commit, no new flag value
for pure-FHIR, slice substitution rather than field-level synthesis
(v2 cross-referencing concern).

Refs: docs/COPILOT_FHIR_CAPABILITY_MATRIX.md
      docs/superpowers/specs/2026-05-02-track1-read-interface-refactor.md
Assisted-by: Claude Code
```

### Definition of Done

1. **Off-by-default flag** — default `sql` unchanged. Setting `fhir` activates Track 5's hybrid (which uses Track 2's adapter underneath). ✓ done by design.
2. **Tests green** — ~10 new tests for HybridEvidenceSource. ✓ verifiable in session.
3. **Field-level parity** — `DualAdapterParityTest` continues to compare pure-SQL vs pure-FHIR (hybrid is not in that test's scope; hybrid is the production path, parity tests OpenEMR's mapping). ✓ existing test unaffected.
4. **Telemetry** — span attributes per the table above. ✓ in session.
5. **ARCHITECTURE.md / COVERAGE_MATRIX.md** — DEFERRED per user rule.
6. **Railway smoke** — DEFERRED to user. With Track 5 landed, `COPILOT_EVIDENCE_SOURCE=fhir` is finally a complete production briefing path (FHIR for 4 resources + SQL for everything else including reminders). User runs the smoke against a SMART Health IT sandbox-launched session.
7. **Performance benchmark** — DEFERRED to user. Hybrid mode adds two adapter calls instead of one; expect modest p50 increase, dominated by the FHIR HTTP roundtrips.
8. **Code review** — DEFERRED. 2 approvals required (touches `EvidenceSourceFactory` which is safety-critical).
9. **Rollback** — verified in session by `COPILOT_EVIDENCE_SOURCE=sql` (default). SQL-only path unchanged.
10. **Risk register** — update `docs/COPILOT_FHIR_RISK_REGISTER.md` row #2 (clinical reminders gap on FHIR path) to `mitigated by Track 5 (commit <sha>) + reminders_source=sql runtime assertion`. Risk register exempt from ARCHITECTURE.md gate.

### Return contract

When complete, report (under 500 words):

1. Commit SHA + diff summary (file count + line counts).
2. Verification command outputs (verbatim, last 30 lines): `vendor/bin/phpunit`, `composer phpcs` (if runnable).
3. **DoD checklist** — each criterion `done | deferred | blocked` with one-sentence justification.
4. **Deviations** — anything you executed differently. Zero deviations = "no deviations."
5. **Open questions** — anything that surfaced needing orchestrator judgment.
6. **The reminders_source assertion result.** Confirm the runtime check fires on every `assembleForPatient` call and that the span attribute is exactly `sql` in all test cases.

This is the final track before Checkpoint #3. The orchestrator surfaces all 4 tracks (Track 1 + 7 #1 + 3 + 2 + 5) to the user with the external-EHR readiness gate criteria when this lands.

Do NOT push. Do NOT open a PR. Do NOT modify ARCHITECTURE.md or the protected M files.

## SUBAGENT PROMPT — copy from above ↑
