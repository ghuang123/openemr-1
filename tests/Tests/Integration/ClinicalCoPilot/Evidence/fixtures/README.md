# Co-Pilot Evidence Parity Fixtures

These fixtures back `DualAdapterParityTest`. Each fixture is a small,
self-contained SQL seed for one synthetic patient whose every chart slice
has a known expected count. When the FHIR adapter ships in Track 2, the
parity test will run both adapters against each fixture and assert the
returned bundles match field-for-field (with documented lossy fields
explicitly enumerated, not silently absorbed).

In Phase 1 of Track 1 only the SQL adapter runs — the FHIR side is
`markTestSkipped` until Track 2.

## Fixture summary

| pid  | fixture           | meds | allergies | encounters | notes | problems | vitals | reminders | labs | purpose                          |
|------|-------------------|------|-----------|------------|-------|----------|--------|-----------|------|----------------------------------|
| 9001 | `empty_chart`     | 0    | 0         | 0          | 0     | 0        | null   | 0         | 0    | minimal bundle, empty everything |
| 9002 | `simple_acute`    | 1    | 0         | 1          | 0     | 1        | null   | 0         | 0    | narrow normal acute-visit path   |

## Adding fixtures

Three additional fixtures are deferred to Track 2 because they are FHIR-side
parity witnesses with no Phase 1 consumer:

- `multi_comorbid` — multi-problem chart with chronic comorbidities
- `severe_allergies` — exercises the lossy allergy severity → criticality mapping
- `reminders_heavy` — exercises the SQL-only reminders boundary

Do not add them in Phase 1; they ship with the FHIR adapter that needs them.

## Loading

These fixtures are not auto-loaded by the existing CI pipelines (the
DualAdapterParityTest sits outside the unit/api testsuites). Tests that
consume them load them directly into the OpenEMR test database. The
fixtures assume a clean test schema and assign pids in the 9000+ range to
avoid colliding with seed data and other fixture suites.
