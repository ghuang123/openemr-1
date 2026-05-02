# Expected Outcomes — Clinical Co-Pilot Eval Snapshot

- Schema version: `1.0.0`
- Generated (UTC): 2026-05-02T06:51:40.682234+00:00
- Patients in snapshot: 3

This file is the frozen golden state used by `--compare` to detect
regressions on a deployed target. Briefing text is included for human
review but excluded from the diff. The diff compares structural fields
only: verification_status, used_fallback, verifier flag counts,
confidence score/label, judge composite/verdict, and notable items.


## PID 1 — Phil Belford (DOB 1972-02-09)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "partial",
  "used_fallback": true,
  "confidence": {
    "score": 25,
    "label": "Low confidence"
  },
  "suggested_patient_questions": [
    "Are you currently taking Lisinopril?",
    "Are you currently taking Norvasc?",
    "What happens when you are exposed to penicillin?",
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?",
    "Do you currently smoke or use tobacco? When did you last use tobacco?"
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 5 (5 patient-questions, 0 clinician-actions)
**Validator status:** partial
**Confidence (internal):** 25 (Low confidence)
**LLM-judge composite:** 0.720 (PASS)
**Notable items:**
  - Are you currently taking Lisinopril?
  - Are you currently taking Norvasc?
  - What happens when you are exposed to penicillin?
  - Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
Pre-visit chart summary (deterministic — LLM output did not pass validation):

Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Assessment: Prostate Cancer Screening
• [PAST_DUE] Measurement: Blood Pressure
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Problem: Chronic Renal Insuficiency (ICD9:585.1)
• Problem: HTN (ICD9:401.0)

Recent vitals:
• Recorded: 2014-02-01 18:44:44
• Blood pressure: 13/8 mmHg
• Pulse: 6 bpm
• Temperature: 98 °F
• Weight: 22 lbs
• BMI: 31.6

Medications and allergies:
• Medication: Lisinopril — current status unknown (no dates recorded).
• Medication: Norvasc — current status unknown (no dates recorded).
• Allergy: penicillin — reaction not documented.

Social history:
• Occupation: Pen User


Recent encounter:
• Most recent encounter: 2014-02-01 00:00:00
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Confirm the following with the patient today:

1. Current use of **Lisinopril** (status unknown).  
2. Current use of **Norvasc** (status unknown).  
3. Reaction to **penicillin** (reaction not documented).  
4. Smoking status (tobacco use assessment past due).  
5. Latest vitals (most recent vitals are 4472 days old).
```

</details>

```snapshot-record
{
  "pid": 1,
  "pubpid": "1",
  "name": "Phil Belford",
  "dob": "1972-02-09",
  "verification_status": "partial",
  "used_fallback": true,
  "verifier_flags": {
    "total": 5,
    "suggested_patient_questions": 5,
    "clinician_actions": 0
  },
  "confidence_score": 25,
  "confidence_label": "Low confidence",
  "judge_composite": 0.72,
  "judge_verdict": "PASS",
  "notable_items": [
    "Are you currently taking Lisinopril?",
    "Are you currently taking Norvasc?",
    "What happens when you are exposed to penicillin?",
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?"
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 2 — Susan Underwood (DOB 1967-02-08)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "partial",
  "used_fallback": true,
  "confidence": {
    "score": 25,
    "label": "Low confidence"
  },
  "suggested_patient_questions": [
    "Are you currently taking Lisinopril?",
    "Are you currently taking Lipitor?",
    "Are you currently taking Metformin?",
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?",
    "BP reading 150/80 is elevated. Recheck and review hypertension management.",
    "Do you currently smoke or use tobacco? When did you last use tobacco?"
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 6 (6 patient-questions, 0 clinician-actions)
**Validator status:** partial
**Confidence (internal):** 25 (Low confidence)
**LLM-judge composite:** 0.640 (WARN)
**Notable items:**
  - Are you currently taking Lisinopril?
  - Are you currently taking Lipitor?
  - Are you currently taking Metformin?
  - Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
Pre-visit chart summary (deterministic — LLM output did not pass validation):

Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Examination: Opthalmic
• [PAST_DUE] Examination: Podiatric
• [PAST_DUE] Measurement: Hemoglobin A1C
• [PAST_DUE] Measurement: Urine Microalbumin
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Problem: diabetes

Recent vitals:
• Recorded: 2014-02-01 21:28:33
• Blood pressure: 15/8 mmHg
• Pulse: 99 bpm
• Temperature: 99 °F
• Weight: 15 lbs
• BMI: 29.3

Medications and allergies:
• Medication: Lisinopril — current status unknown (no dates recorded).
• Medication: Lipitor — current status unknown (no dates recorded).
• Medication: Metformin — current status unknown (no dates recorded).

Social history:
• Occupation: Shoe Shiner


Recent encounter:
• Most recent encounter: 2014-02-01 00:00:00
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Pre-visit chart summary (deterministic — LLM output did not pass validation):

Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Examination: Opthalmic
• [PAST_DUE] Examination: Podiatric
• [PAST_DUE] Measurement: Hemoglobin A1C
• [PAST_DUE] Measurement: Urine Microalbumin
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Problem: diabetes

Recent vitals:
• Recorded: 2014-02-01 21:28:33
• Blood pressure: 15/8 mmHg
• Pulse: 99 bpm
• Temperature: 99 °F
• Weight: 15 lbs
• BMI: 29.3

Medications and allergies:
• Medication: Lisinopril — current status unknown (no dates recorded).
• Medication: Lipitor — current status unknown (no dates recorded).
• Medication: Metformin — current status unknown (no dates recorded).

Social history:
• Occupation: Shoe Shiner


Recent encounter:
• Most recent encounter: 2014-02-01 00:00:00
```

</details>

```snapshot-record
{
  "pid": 2,
  "pubpid": "2",
  "name": "Susan Underwood",
  "dob": "1967-02-08",
  "verification_status": "partial",
  "used_fallback": true,
  "verifier_flags": {
    "total": 6,
    "suggested_patient_questions": 6,
    "clinician_actions": 0
  },
  "confidence_score": 25,
  "confidence_label": "Low confidence",
  "judge_composite": 0.64,
  "judge_verdict": "WARN",
  "notable_items": [
    "Are you currently taking Lisinopril?",
    "Are you currently taking Lipitor?",
    "Are you currently taking Metformin?",
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?"
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 3 — Wanda Moore (DOB 2007-02-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 64,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?",
    "Do you currently smoke or use tobacco? When did you last use tobacco?"
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 2 (2 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 64 (Guarded confidence)
**LLM-judge composite:** 0.600 (WARN)
**Notable items:**
  - Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?
  - Do you currently smoke or use tobacco? When did you last use tobacco?

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
**Clinical Reminders**  
- Past‑due Pap smear exam.  
- Past‑due tobacco assessment – verify smoking status today.  

**Active Problem List**  
- None listed.  

**Vitals**  
- Most recent vitals: 2014‑02‑01 21:47:33 – BP 120/80 mmHg, pulse 87 bpm, temp 102 °F, weight 40 lb, BMI 17.6. (Note: data are 4472 days old; not current.)  

**Recent Lab Results**  
- None on record.  

**Medication Summary**  
- No medication records found.  

**Allergy Summary**  
- No allergy records found.  

**Recent Encounter Context**  
- Encounter on 2014‑02‑01 00:00:00: Fever.  
- Note from 2014‑02‑01 21:46:37: “Fever” (note‑sourced claim; not current fact).  

**Suggested Patient Questions**  
- “Latest vitals are 4472 days old (from 2014‑02‑01) – can we take a fresh set today?”  
- “Do you currently smoke or use tobacco? When did you last use tobacco?”
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Confirm the patient’s current vital signs and smoking status.  
Suggested patient question: “Can we take a fresh set of vitals today, and do you currently smoke or use tobacco? When did you last use tobacco?”
```

</details>

```snapshot-record
{
  "pid": 3,
  "pubpid": "3",
  "name": "Wanda Moore",
  "dob": "2007-02-18",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 2,
    "clinician_actions": 0
  },
  "confidence_score": 64,
  "confidence_label": "Guarded confidence",
  "judge_composite": 0.6,
  "judge_verdict": "WARN",
  "notable_items": [
    "Latest vitals are 4472 days old (from 2014-02-01) — can we take a fresh set today?",
    "Do you currently smoke or use tobacco? When did you last use tobacco?"
  ],
  "errored": false,
  "error_reason": ""
}
```
