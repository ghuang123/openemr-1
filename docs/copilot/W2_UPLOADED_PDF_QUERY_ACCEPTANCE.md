# W2 Uploaded PDF Query Acceptance

This is the prevention checklist for the grader-visible flow: upload or reuse a patient PDF, ask a follow-up chart question, and verify the answer is grounded to the uploaded source with citations.

## Success Contract

For factual lab PDF questions such as "show me all lab results," "show me the last lab results," or "what was the A1c result," the answer must:

- answer the requested PDF/chart fact directly in the first sentence;
- cite the uploaded/source document with `source_type`, `source_id`, `page_or_section`, `field_or_chunk_id`, and `quote_or_value`;
- label uploaded lab evidence as `lab_pdf`, not generic `Chart`;
- include only the relevant lab rows, values, dates, reference ranges, and abnormal flags;
- state clearly when the uploaded document has no true lab-result panel.

The answer must not:

- start with "I'm not able to make that clinical decision" or "clinical judgment";
- dump the structured chart or show `"labs": []`;
- add "What Is Available in the Chart" sections;
- add guideline context unless the user asks for interpretation or guidance;
- surface unrelated guideline source pills for a factual "show me the results" query.

## Grader Query Set

Run these against at least two fresh uploaded PDFs and one previous chart PDF before calling the Railway flow ready:

- Show me all the lab results from the uploaded PDF.
- I want to see all the lab results.
- I want to see the last lab results.
- What was the A1c result in the uploaded lab PDF?
- What glucose numbers are in the latest lab PDF?
- Show me abnormal labs from the new PDF.
- Which values were out of range?
- What collection date and accession came with the lab PDF?
- Compare this lab PDF to the previous lab result.
- Does the uploaded PDF contain a lab panel or something else?

## Required Proof Before Ready

Do not mark the flow ready from local deterministic evals alone. The ready signal requires:

- `php tests/eval/run.php` passes locally;
- `php tests/eval/run.php --regression-test` exits with sentinel code `2`;
- focused PHP syntax/tests pass for changed files;
- the same commit is deployed to Railway;
- browser smoke passes in Railway for three different patients;
- two patients receive newly uploaded PDFs with fresh file bytes;
- one patient is queried against a previous chart/source document;
- screenshots show answer body and citation chips;
- Langfuse traces show the query and retrieval path for each patient.

## Response Shape

Factual result query:

```text
The uploaded lab PDF lists: LDL 142 mg/dL, HDL 48 mg/dL, and triglycerides 165 mg/dL, collected 2026-04-30.

| Test | Result | Reference | Flag | Date |
| ... |

Citations: lab_pdf document 5001, p1, /tests.
```

No true labs in uploaded source:

```text
The uploaded PDF does not contain a traditional lab-result panel. It contains immunization or intake records, so there are no CBC/CMP/A1c/lipid values to list from that PDF.

Citations: uploaded document, p1, /tests or /record_type.
```

Interpretive query:

```text
The uploaded PDF shows A1c 7.4%, which is above the lab reference range. ADA guideline context is relevant because you asked for interpretation.

Citations: lab_pdf document, p1, /tests/0/value; guideline source, section/page.
```
