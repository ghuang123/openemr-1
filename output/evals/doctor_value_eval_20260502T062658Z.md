# Doctor Value Eval Report

- Generated: 2026-05-02T06:26:58.380922+00:00
- Total patients: 3
- Passed: 3
- Failed: 0

## LLM-Judge Cohort Verdict

- Cohort verdict: **FAIL**
- Mean composite: 0.6533
- Counts: PASS=2 WARN=0 FAIL=1 ERROR=0
- Total estimated judge cost (USD): $0.1355

| pid | pubpid | status | fallback | Q/A | pass | judge | composite |
|---:|---|---|---:|---:|---:|---|---:|
| 1 | 1 | partial | 1 | 5/0 | yes | PASS | 0.760 |
| 2 | 2 | partial | 1 | 6/0 | yes | PASS | 0.840 |
| 3 | 3 | supported_with_uncertainty | 0 | 2/0 | yes | FAIL | 0.360 |

## Judge Non-PASS Detail

- `3` verdict=FAIL composite=0.36 rationale=Major hallucinations: Pap smear for 7yo patient (DOB 2007). Tobacco assessment inappropriate for pediatric patient. Failed to flag fever 102°F as urgent.; hallucinated: "Past-due Pap smear exam", "Past-due tobacco assessment"
