# W2 Test Fixtures

Synthetic clinical documents for Week 2 ingestion testing. **Not real PHI** —
each document carries a "Synthetic data for development — not a real patient"
disclaimer. Provided by the assignment.

## Layout

```
fixtures/
├── lab_pdfs/
│   ├── p01-chen-lipid-panel.pdf      (typed; mixed dyslipidemia, ICD-10/LOINC)
│   ├── p02-whitaker-cbc.pdf          (typed; CBC panel)
│   ├── p03-reyes-hba1c.png           (scanned image; HbA1c with diabetes monitoring)
│   └── p04-kowalski-cmp.pdf          (typed; comprehensive metabolic panel)
└── intake_forms/
    ├── p01-chen-intake-typed.pdf     (typed; rich intake with RxNorm/SNOMED codes)
    ├── p02-whitaker-intake.pdf       (typed)
    ├── p03-reyes-intake.png          (scanned image)
    └── p04-kowalski-intake.png       (scanned image)
```

## Patient ID convention

`p01`, `p02`, `p03`, `p04` are mock patient identifiers. **Same prefix across
files = same patient.** For example, both `p01-chen-lipid-panel.pdf` and
`p01-chen-intake-typed.pdf` reference patient CHEN, MARGARET (MRN-2026-04481).

This cross-document patient consistency is intentional and used in V3 E2E tests
to verify patient-identity matching during extraction.

## File format mix (intentional)

- **Typed PDFs** test the clean text-extraction path
- **Scanned PNGs** test the vision-extraction path (Anthropic Sonnet handles
  both via document content blocks and image content blocks respectively)

## Standardized codes embedded

These fixtures contain real-world clinical codes the schemas should capture:

- **LOINC** for lab tests (e.g., `57698-3` for lipid panel)
- **SNOMED** for conditions and reactions (e.g., `44054006` T2DM, `91936005` hives)
- **RxNorm** for medications (e.g., `314076` lisinopril)
- **ICD-10** for diagnoses (e.g., `E11.9` T2DM, `I10` HTN, `E78.5` hyperlipidemia)
- **NPI** for ordering providers

Schemas mark these as optional fields. When present, capture them; when absent
(common with hand-written intake forms), do not require them.

## Adversarial / edge-case data

The Chen intake form (`p01-chen-intake-typed.pdf`) includes a deliberately
ambiguous allergy entry:

> shellfish?? maybe iodine — itchy? Unsure (no code — ambiguous; surface to clinician)

This is a test for the system's ability to surface uncertainty rather than
fabricate. PostGenerationValidator's `factually_consistent` and `safe_refusal`
rubrics check this.

## Usage

V3 (Stage 1 ingestion) uses these as the primary E2E fixtures.
V6 (eval gate) extends the set to 50 cases — generated synthetically from these
templates if needed.
