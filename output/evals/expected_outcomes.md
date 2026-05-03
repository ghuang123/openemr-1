# Expected Outcomes — Clinical Co-Pilot Eval Snapshot

- Schema version: `1.0.0`
- Generated (UTC): 2026-05-03T07:42:39.739076+00:00
- Patients in snapshot: 41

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
    {
      "text": "What happens when you are exposed to penicillin?",
      "reason": "Allergy \"penicillin\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Lisinopril?",
      "reason": "Medication \"Lisinopril\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Norvasc?",
      "reason": "Medication \"Norvasc\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Latest vitals are 4473 days old (from 2014-02-01) — can we take a fresh set today?",
      "reason": "Most recent vitals are 4473 days old — may not reflect current status.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 5 (5 patient-questions, 0 clinician-actions)
**Validator status:** partial
**Confidence (internal):** 25 (Low confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Medication "Lisinopril" has no start or end date; active status is unknown.
- Medication "Norvasc" has no start or end date; active status is unknown.
- Allergy "penicillin" has no reaction documented in the chart — confirm type and severity before prescribing.
- Note-sourced claim must be qualified with note date (2014-02-01 18:43:42); must not be restated as current fact.
- Most recent vitals are 4473 days old — may not reflect current status.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Chronic Renal Insuficiency; HTN
- Active medications: Lisinopril; Norvasc
- Allergies: penicillin (unknown)
- Last vitals: BP 13/8 on 2014-02-01
- Last encounter: 2014-02-01
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Assessment: Prostate Cancer Screening
• [PAST_DUE] Measurement: Blood Pressure
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Chronic Renal Insuficiency (ICD9:585.1)
• HTN (ICD9:401.0)

Medications and allergies:
• Medication: Lisinopril — current status unknown (no dates recorded).
• Medication: Norvasc — current status unknown (no dates recorded).
• Allergy: penicillin — reaction not documented.

Social history:
• Occupation: Pen User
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
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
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
    {
      "text": "BP reading 150/80 is elevated. Recheck and review hypertension management.",
      "reason": "BP 150/80 is in stage 1-2 hypertension range; clinical attention warranted.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Lisinopril?",
      "reason": "Medication \"Lisinopril\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Lipitor?",
      "reason": "Medication \"Lipitor\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Metformin?",
      "reason": "Medication \"Metformin\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Latest vitals are 4473 days old (from 2014-02-01) — can we take a fresh set today?",
      "reason": "Most recent vitals are 4473 days old — may not reflect current status.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 6 (6 patient-questions, 0 clinician-actions)
**Validator status:** partial
**Confidence (internal):** 25 (Low confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Medication "Lisinopril" has no start or end date; active status is unknown.
- Medication "Lipitor" has no start or end date; active status is unknown.
- Medication "Metformin" has no start or end date; active status is unknown.
- Note-sourced claim must be qualified with note date (2014-02-01 21:27:49); must not be restated as current fact.
- Most recent vitals are 4473 days old — may not reflect current status.
- BP 150/80 is in stage 1-2 hypertension range; clinical attention warranted.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: diabetes
- Active medications: Lisinopril; Lipitor; Metformin
- Last vitals: BP 15/8 on 2014-02-01
- Last encounter: 2014-02-01
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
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
• diabetes

Medications and allergies:
• Medication: Lisinopril — current status unknown (no dates recorded).
• Medication: Lipitor — current status unknown (no dates recorded).
• Medication: Metformin — current status unknown (no dates recorded).

Social history:
• Occupation: Shoe Shiner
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
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 3 — Wanda Moore (DOB 2007-02-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "confidence": {
    "score": 55,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Latest vitals are 4473 days old (from 2014-02-01) — can we take a fresh set today?",
      "reason": "Most recent vitals are 4473 days old — may not reflect current status.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 2 (2 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 55 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Note-sourced claim must be qualified with note date (2014-02-01 21:46:37); must not be restated as current fact.
- Most recent vitals are 4473 days old — may not reflect current status.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Last vitals: BP 12/8 on 2014-02-01
- Last encounter: 2014-02-01
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Assessment: Tobacco

Medications and allergies:
```

</details>

```snapshot-record
{
  "pid": 3,
  "pubpid": "3",
  "name": "Wanda Moore",
  "dob": "2007-02-18",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 2,
    "clinician_actions": 0
  },
  "confidence_score": 55,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 4 — Robert Chen (DOB 1955-03-14)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 56,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to Sulfonamides?",
      "reason": "Allergy \"Sulfonamides\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Atorvastatin 40mg?",
      "reason": "Medication \"Atorvastatin 40mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Metformin 1000mg?",
      "reason": "Medication \"Metformin 1000mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 4 (4 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 56 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Atorvastatin 40mg: current status unknown based on chart alone — no start or end date recorded
- Metformin 1000mg: current status unknown based on chart alone — no start or end date recorded
- Sulfonamides allergy: reaction not documented — confirm type and severity before prescribing
- Weight measurement past due
- Colon cancer screening past due
- Prostate cancer screening past due
- Influenza vaccine past due
- Pneumococcal vaccine past due

KEY CONTEXT:
- Active problems: Hyperlipidemia; Essential Hypertension; Type 2 Diabetes Mellitus
- Active medications: Lisinopril 10mg; Aspirin 81mg; Atorvastatin 40mg; Metformin 1000mg
- Allergies: Penicillin (unknown); Sulfonamides (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**Medications (active status unknown):**
- Ask: "Are you currently taking Atorvastatin 40mg?"
- Ask: "Are you currently taking Metformin 1000mg?"

**Allergy detail (reaction not documented):**
- Ask: "What happens when you are exposed to Sulfonamides?" (severity and type of reaction needed before prescribing)

**Tobacco assessment (past due):**
- Ask: "Do you currently smoke or use tobacco? When did you last use tobacco?"

These four questions will resolve the key uncertainties flagged in the chart and ensure safe prescribing decisions.
```

</details>

```snapshot-record
{
  "pid": 4,
  "pubpid": "1000",
  "name": "Robert Chen",
  "dob": "1955-03-14",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 4,
    "suggested_patient_questions": 4,
    "clinician_actions": 0
  },
  "confidence_score": 56,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 5 — Maria Gonzalez (DOB 1962-07-22)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 56,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to NSAIDs?",
      "reason": "Allergy \"NSAIDs\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Fluticasone 250mcg?",
      "reason": "Medication \"Fluticasone 250mcg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Lorazepam 0.5mg?",
      "reason": "Medication \"Lorazepam 0.5mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 4 (4 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 56 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Fluticasone 250mcg: current status unknown based on chart alone — no start or end date recorded
- Lorazepam 0.5mg: current status unknown based on chart alone — no start or end date recorded
- NSAIDs allergy: reaction not documented — confirm type and severity before prescribing
- Weight measurement past due
- Colon cancer screening past due
- Mammogram past due
- Pap smear past due
- Influenza vaccine past due

KEY CONTEXT:
- Active problems: COPD moderate; Generalized Anxiety Disorder
- Active medications: Tiotropium 18mcg; Albuterol inhaler; Fluticasone 250mcg; Lorazepam 0.5mg
- Allergies: Aspirin (unknown); NSAIDs (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**Medications with unknown active status:**
- Fluticasone 250mcg — no start or end date recorded; ask: "Are you currently taking Fluticasone?"
- Lorazepam 0.5mg — no start or end date recorded; ask: "Are you currently taking Lorazepam?"

**Allergy reaction detail missing:**
- NSAIDs allergy has no documented reaction type; ask: "What happens when you take NSAIDs?"

**Tobacco assessment past due:**
- Ask: "Do you currently smoke or use tobacco? When did you last use tobacco?"

**Baseline vitals and labs:**
- No vitals or recent labs on record — obtain weight and relevant baseline measurements at this visit.
```

</details>

```snapshot-record
{
  "pid": 5,
  "pubpid": "1001",
  "name": "Maria Gonzalez",
  "dob": "1962-07-22",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 4,
    "suggested_patient_questions": 4,
    "clinician_actions": 0
  },
  "confidence_score": 56,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 6 — James Washington (DOB 1948-11-03)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 56,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "You are listed as taking Digoxin 0.125mg (antiarrhythmic). What dose, how often, and have you missed any doses recently?",
      "reason": "High-risk medication active: Digoxin 0.125mg (class: antiarrhythmic) — verify dose + adherence.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Metformin 500mg?",
      "reason": "Medication \"Metformin 500mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Spironolactone 25mg?",
      "reason": "Medication \"Spironolactone 25mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 4 (4 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 56 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Metformin 500mg: current status unknown based on chart alone — no start or end date recorded
- Spironolactone 25mg: current status unknown based on chart alone — no start or end date recorded
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Colon Cancer Screening past due
- Prostate Cancer Screening past due
- Influenza Vaccine past due
- Pneumococcal Vaccine past due
- Weight measurement past due

KEY CONTEXT:
- Active problems: Chronic Kidney Disease Stage 3; Systolic Heart Failure; Type 2 Diabetes Mellitus
- Active medications: Digoxin 0.125mg; Furosemide 40mg; Carvedilol 25mg; Metformin 500mg; Spironolactone 25mg
- Allergies: Morphine (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**Medication Status (Active/Inactive Unknown):**
- **Metformin 500mg** — no start or end date recorded; ask: *Are you currently taking Metformin 500mg?*
- **Spironolactone 25mg** — no start or end date recorded; ask: *Are you currently taking Spironolactone 25mg?*

**High-Risk Medication Verification:**
- **Digoxin 0.125mg** (active since 2018) — verify adherence and dosing: *You are listed as taking Digoxin 0.125mg. What dose, how often, and have you missed any doses recently?*

**Past-Due Assessment:**
- **Tobacco/Smoking Status** — ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**Vital Data:**
- No vitals or recent labs are on record; weight measurement is past due.

---

**Note:** Comparison with prior visits is not possible in this environment (no prior encounter records found).
```

</details>

```snapshot-record
{
  "pid": 6,
  "pubpid": "1002",
  "name": "James Washington",
  "dob": "1948-11-03",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 4,
    "suggested_patient_questions": 4,
    "clinician_actions": 0
  },
  "confidence_score": 56,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 7 — Sarah Patel (DOB 1979-05-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 60,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to Amoxicillin?",
      "reason": "Allergy \"Amoxicillin\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Sumatriptan 50mg PRN?",
      "reason": "Medication \"Sumatriptan 50mg PRN\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 3 (3 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 60 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Sumatriptan 50mg PRN: current status unknown based on chart alone — no start or end date recorded
- Amoxicillin allergy: reaction not documented — confirm type and severity before prescribing
- Tobacco/smoking assessment past due — verify current smoking status at this visit
- Weight measurement past due
- Mammogram past due
- Pap Smear past due

KEY CONTEXT:
- Active problems: Migraine without aura; Hypothyroidism
- Active medications: Topiramate 50mg; Levothyroxine 75mcg; Sumatriptan 50mg PRN
- Allergies: Latex (unknown); Amoxicillin (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**Medication Status:**
- Sumatriptan 50mg PRN has no start or end date recorded; active status is unknown. Ask: *Are you currently taking Sumatriptan 50mg PRN?*

**Allergy Reaction Detail:**
- Amoxicillin allergy has no reaction documented. Ask: *What happens when you are exposed to Amoxicillin?*

**Tobacco/Smoking Assessment:**
- Past due. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**Baseline Comparison:**
- No prior encounters visible in this environment, so comparison with prior visits is not possible.
```

</details>

```snapshot-record
{
  "pid": 7,
  "pubpid": "1003",
  "name": "Sarah Patel",
  "dob": "1979-05-18",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 3,
    "suggested_patient_questions": 3,
    "clinician_actions": 0
  },
  "confidence_score": 60,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 8 — David Kim (DOB 1968-09-30)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 60,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to Codeine?",
      "reason": "Allergy \"Codeine\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Omeprazole 20mg?",
      "reason": "Medication \"Omeprazole 20mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 3 (3 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 60 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Omeprazole 20mg: current status unknown based on chart alone — no start or end date recorded
- Codeine allergy: reaction not documented — confirm type and severity before prescribing
- Tobacco assessment past due — smoking status must be verified at this visit
- Weight measurement past due
- Colon cancer screening past due
- Prostate cancer screening past due
- Influenza vaccine past due

KEY CONTEXT:
- Active problems: Hyperlipidemia; GERD
- Active medications: Rosuvastatin 20mg; Omeprazole 20mg
- Allergies: Codeine (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**Medication Status:**
- Omeprazole 20mg has no start or end date recorded; current status unknown based on chart alone. Ask: *Are you currently taking Omeprazole 20mg?*

**Allergy Reaction Detail:**
- Codeine allergy has no reaction documented. Ask: *What happens when you are exposed to Codeine?*

**Tobacco Use:**
- Smoking/tobacco assessment is past due. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

These three items should be clarified before the visit concludes.
```

</details>

```snapshot-record
{
  "pid": 8,
  "pubpid": "1004",
  "name": "David Kim",
  "dob": "1968-09-30",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 3,
    "suggested_patient_questions": 3,
    "clinician_actions": 0
  },
  "confidence_score": 60,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 9 — Linda Torres (DOB 1971-02-14)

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
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Amlodipine 5mg?",
      "reason": "Medication \"Amlodipine 5mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 2 (2 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 64 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Amlodipine 5mg: active status unknown — no start or end date on record
- Tobacco/smoking assessment past due — verify current smoking status at this visit
- Weight measurement past due
- Colon cancer screening past due
- Mammogram past due
- Pap smear past due
- Influenza vaccine past due

KEY CONTEXT:
- Active problems: Essential Hypertension; Major Depressive Disorder
- Active medications: Sertraline 100mg; Amlodipine 5mg
- Allergies: Penicillin (severe)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm Today

**Medication Status:**
- **Amlodipine 5mg** — active status unknown; no start or end date recorded. Ask: *Are you currently taking Amlodipine 5mg?*

**Tobacco Use:**
- Smoking/tobacco assessment is past due. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**Vital Signs & Labs:**
- No vitals or recent lab results on file — obtain weight and blood pressure today given active hypertension diagnosis.

**Baseline Comparison:**
- No prior encounters visible in this environment, so comparison with prior visits is not possible.
```

</details>

```snapshot-record
{
  "pid": 9,
  "pubpid": "1005",
  "name": "Linda Torres",
  "dob": "1971-02-14",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 2,
    "clinician_actions": 0
  },
  "confidence_score": 64,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 10 — Thomas Murphy (DOB 1942-08-26)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "confidence": {
    "score": 52,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to Contrast dye?",
      "reason": "Allergy \"Contrast dye\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "You are listed as taking Warfarin 5mg (anticoagulant). What dose, how often, and have you missed any doses recently?",
      "reason": "High-risk medication active: Warfarin 5mg (class: anticoagulant) — verify dose + adherence.",
      "tier": "urgent"
    },
    {
      "text": "You are listed as taking Insulin glargine 30 units (insulin). What dose, how often, and have you missed any doses recently?",
      "reason": "High-risk medication active: Insulin glargine 30 units (class: insulin) — verify dose + adherence.",
      "tier": "urgent"
    },
    {
      "text": "Are you currently taking Furosemide 80mg?",
      "reason": "Medication \"Furosemide 80mg\" has no start or end date; active status is unknown.",
      "tier": "standard"
    },
    {
      "text": "Are you currently taking Insulin glargine 30 units?",
      "reason": "Medication \"Insulin glargine 30 units\" has no start or end date; active status is unknown.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 6 (6 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 52 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Furosemide 80mg: current status unknown based on chart alone — no start or end date recorded
- Insulin glargine 30 units: current status unknown based on chart alone — no start or end date recorded
- Contrast dye allergy: reaction not documented — confirm type and severity before prescribing
- Tobacco assessment past due — smoking status must be verified at this visit
- Weight measurement past due
- Colon Cancer Screening past due
- Influenza Vaccine past due
- Pneumococcal Vaccine past due

KEY CONTEXT:
- Active problems: Chronic Kidney Disease Stage 2; Systolic Heart Failure; Atrial Fibrillation; Type 2 Diabetes Mellitus
- Active medications: Lisinopril 20mg; Metoprolol succinate 50mg; Warfarin 5mg; Furosemide 80mg; Insulin glargine 30 units
- Allergies: Penicillin (moderate); Contrast dye (unknown)
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Assessment: Prostate Cancer Screening
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Treatment: Pneumococcal Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Chronic Kidney Disease Stage 2 (ICD10:N18.2)
• Systolic Heart Failure (ICD10:I50.20)
• Atrial Fibrillation (ICD10:I48.91)
• Type 2 Diabetes Mellitus (ICD10:E11.9)

Medications and allergies:
• Medication: Lisinopril 20mg
• Medication: Metoprolol succinate 50mg
• Medication: Warfarin 5mg
• Medication: Furosemide 80mg — current status unknown (no dates recorded).
• Medication: Insulin glargine 30 units — current status unknown (no dates recorded).
• Allergy: Penicillin
• Allergy: Contrast dye — reaction not documented.
```

</details>

```snapshot-record
{
  "pid": 10,
  "pubpid": "1006",
  "name": "Thomas Murphy",
  "dob": "1942-08-26",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 6,
    "suggested_patient_questions": 6,
    "clinician_actions": 0
  },
  "confidence_score": 52,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 11 — Particia Paucek (DOB 1962-01-02)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Body mass index 30+ - obesity; Body mass index 30+ - obesity; History of tubal ligation; History of tubal ligation; Anemia; Prediabetes; Anemia; Prediabetes
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; sodium fluoride 0.0272 MG/MG Oral Gel; Levothyroxine Sodium 0.075 MG Oral Tablet; Levothyroxine Sodium 0.075 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel; sodium fluoride 0.0272 MG/MG Oral Gel; Acetaminophen 325 MG Oral Tablet; Acetaminophen 325 MG Oral Tablet
- Allergies: Wheat (substance) (mild); Animal dander (substance) (mild); Wheat (substance) (mild); Animal dander (substance) (mild)
- Last encounter: 2025-03-18
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Body mass index 30+ - obesity (SNOMED:162864005)
• History of tubal ligation (SNOMED:267020005)
• Anemia (SNOMED:271737000)
• Prediabetes (SNOMED:714628002)
• History of appendectomy (SNOMED:428251008)

Recent labs:
• Lab: Glucose 68.4 mg/dL (2025-03-18)
• Lab: Hemoglobin A1c 6.4 % (2025-03-18)
• Lab: HDL Cholesterol 49.8 mg/dL (2024-03-12)
• Lab: Total Cholesterol 204.5 mg/dL (2024-03-12)

Medications and allergies:
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: Levothyroxine Sodium 0.075 MG Oral Tablet
• Medication: Acetaminophen 325 MG Oral Tablet
• Allergy: Wheat (substance)
• Allergy: Animal dander (substance)

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2021-02-23

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 11,
  "pubpid": "SYN-745D686B",
  "name": "Particia Paucek",
  "dob": "1962-01-02",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 12 — Particia Paucek (DOB 1962-01-02)

**ERROR:** HTTP Error 422: Unprocessable Entity

```snapshot-record
{
  "pid": 12,
  "pubpid": "SYN-745D686B",
  "name": "Particia Paucek",
  "dob": "1962-01-02",
  "verification_status": "",
  "used_fallback": false,
  "verifier_flags": {
    "total": 0,
    "suggested_patient_questions": 0,
    "clinician_actions": 0
  },
  "confidence_score": null,
  "confidence_label": "",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": true,
  "error_reason": "HTTP Error 422: Unprocessable Entity"
}
```


## PID 13 — Heriberto Hettinger (DOB 1993-09-21)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 79,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 79 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Social isolation; Medication review due; Viral sinusitis; History of seizure; Seizure disorder
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel
- Last encounter: 2024-12-17
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Smoking/Tobacco Status**  
Tobacco assessment is past due. Smoking status must be verified at this visit.  
*Suggested question:* Do you currently smoke or use tobacco? When did you last use tobacco?

**2. Current Weight**  
No vitals on record. Weight measurement is past due and needed.

**3. Medication Status**  
The sodium fluoride gel shows a single-day date range (2024-12-17). Clarify whether this is current or was a one-time application.

**4. Seizure Management**  
Active seizure disorder since 1994 with no current antiepileptic medications documented. Confirm current seizure control and any active treatment.
```

</details>

```snapshot-record
{
  "pid": 13,
  "pubpid": "SYN-6493C260",
  "name": "Heriberto Hettinger",
  "dob": "1993-09-21",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 79,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 14 — Marcelo Heidenreich (DOB 1996-08-29)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "confidence": {
    "score": 59,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to Grass pollen (substance)?",
      "reason": "Allergy \"Grass pollen (substance)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 2 (2 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 59 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Allergy "Grass pollen (substance)" has no reaction documented in the chart — confirm type and severity before prescribing.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Acute bronchitis; Gingivitis; Unhealthy alcohol drinking behavior; Stress; Medication review due
- Active medications: NDA020983 200 ACTUAT albuterol 0.09 MG/ACTUAT Metered Dose Inhaler [Ventolin]; budesonide 0.125 MG/ML Inhalation Suspension; NDA020983 200 ACTUAT albuterol 0.09 MG/ACTUAT Metered Dose Inhaler [Ventolin]; NDA020800 0.3 ML Epinephrine 1 MG/ML Auto-Injector; Loratadine 5 MG Chewable Tablet
- Allergies: Grass pollen (substance) (unknown); Animal dander (substance) (mild); Mold (organism) (mild)
- Last vitals: BP 119/79 on 2025-12-25
- Last encounter: 2026-01-08
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**1. Grass pollen allergy reaction**  
The chart documents a grass pollen allergy but does not specify the reaction type or severity. Before prescribing, confirm: *What happens when you are exposed to grass pollen?*

**2. Tobacco/smoking status**  
The tobacco assessment reminder is past due. Verify current status: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**3. Current medication status**  
Most documented inhalation medications (albuterol, budesonide) have end dates in 2016. Clarify whether the patient is still using these or if they remain active: *Are you still using your inhalers? Which ones do you use regularly?*
```

</details>

```snapshot-record
{
  "pid": 14,
  "pubpid": "SYN-58140390",
  "name": "Marcelo Heidenreich",
  "dob": "1996-08-29",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 2,
    "clinician_actions": 0
  },
  "confidence_score": 59,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 15 — Olimpia Schoen (DOB 1974-12-17)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Social isolation; History of tubal ligation; Dependent drug abuse; Chronic pain; Loss of teeth
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; Naproxen sodium 220 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel
- Last encounter: 2026-02-24
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Smoking/Tobacco Status**  
The tobacco assessment is past due and smoking status must be verified. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**2. Current Medication Use**  
Naproxen sodium shows an end date of "none," but current status is unknown based on chart alone. Confirm whether the patient is actively taking this medication.

**3. Vitals**  
No vitals are on record. Weight measurement is flagged as past due.

**4. Recent Influenza Vaccine**  
Last documented influenza vaccine was 2021-01-05; the reminder is past due. Confirm vaccination status since then.
```

</details>

```snapshot-record
{
  "pid": 15,
  "pubpid": "SYN-DFAD70B7",
  "name": "Olimpia Schoen",
  "dob": "1974-12-17",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 16 — Jewel Mayer (DOB 1964-04-03)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Abnormal findings diagnostic imaging heart+coronary circulat; Ischemic heart disease; Essential hypertension; Hyperlipidemia; Body mass index 30+ - obesity
- Active medications: Nitroglycerin 0.4 MG/ACTUAT Mucosal Spray; 24 HR metoprolol succinate 100 MG Extended Release Oral Tablet; Simvastatin 20 MG Oral Tablet; Clopidogrel 75 MG Oral Tablet; Simvastatin 10 MG Oral Tablet
- Last encounter: 2025-08-09
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm at Today's Visit

**Smoking/Tobacco Status**  
Tobacco assessment is past due. Current smoking status is not documented in the chart — verify directly with the patient: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**Weight & Vital Signs**  
No current weight or vital signs are on record. Obtain these today, particularly given the documented obesity (since 1995) and past-due weight measurement reminder.

**Procedure Details**  
Five procedures were ordered and completed between 2024–2025, but procedure names are not populated in the chart. Clarify which procedures were performed and review results if not yet documented.
```

</details>

```snapshot-record
{
  "pid": 16,
  "pubpid": "SYN-0A42EE5E",
  "name": "Jewel Mayer",
  "dob": "1964-04-03",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 17 — Theda Herzog (DOB 1967-07-11)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Weight measurement past due. Verify current weight.
- Colon cancer screening assessment past due.
- Mammogram screening past due.
- Pap smear examination past due.
- Influenza vaccine treatment past due.
- Tobacco assessment past due. Verify smoking status.
- Smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Body mass index 30+ - obesity; Essential hypertension; Chronic sinusitis; Past pregnancy history of miscarriage; Educated to high school level
- Active medications: Hydrochlorothiazide 25 MG; insulin isophane human 70 UNT/ML / insulin regular human 30 UNT/ML; levonorgestrel 0.000813 MG/HR Intrauterine System; Simvastatin 10 MG
- Last encounter: 2025-07-10
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**Medication Status (Critical)**
All medications on record have end dates in 2016 or earlier. Current medication status is unknown based on chart alone. Confirm:
- Which medications (if any) the patient is currently taking
- Whether hypertension and cholesterol management are ongoing

**Tobacco/Smoking Status**
Smoking assessment is past due. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**Recent Vitals**
No weight or blood pressure on record. Obtain current measurements given active hypertension and obesity diagnoses.

**Procedure Orders**
Five procedure orders from 2025-07-10 and 2025-03-04 are listed as final but unnamed. Clarify what these procedures were and their results.
```

</details>

```snapshot-record
{
  "pid": 17,
  "pubpid": "SYN-C058F52A",
  "name": "Theda Herzog",
  "dob": "1967-07-11",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 18 — Hoa Pfannerstill (DOB 1986-12-02)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Weight measurement past due
- Pap Smear examination past due
- Medication review due
- HDL Cholesterol 57.4 mg/dL (high) on 2024-02-20

KEY CONTEXT:
- Active problems: Normal pregnancy (finding); Injury of tendon of the rotator cuff of shoulder (disorder); Not in labor force (finding); Stress (finding); Medication review due (situation)
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; 1 ML medroxyPROGESTERone acetate 150 MG/ML Injection; Etonogestrel 68 MG Drug Implant; ethinyl estradiol / norgestimate Oral Tablet Pack
- Last encounter: 2025-10-16
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm at Today's Visit

**Smoking/Tobacco Status**  
The tobacco assessment is past due. Verify current smoking status and last use.

**Medication Status**  
All medications on record have end dates in the past (most recent ended 2020-05-18). Current medication status is unknown based on chart alone — confirm what the patient is currently taking.

**Vitals**  
No weight or vital signs are documented. Obtain these today, particularly given the active pregnancy problem listed since 2017.

**HDL Cholesterol**  
The most recent result (57.4 mg/dL from 2024-02-20) is flagged as abnormally high. Clarify whether the patient has been counseled on this or if follow-up lipid management is planned.
```

</details>

```snapshot-record
{
  "pid": 18,
  "pubpid": "SYN-CD6BFE89",
  "name": "Hoa Pfannerstill",
  "dob": "1986-12-02",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 19 — Carmen Pantoja (DOB 1953-02-13)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Anemia; Prediabetes; History of appendectomy; Body mass index 30+ - obesity; Chronic sinusitis
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; Ibuprofen 200 MG Oral Tablet; Naproxen sodium 220 MG Oral Tablet; Amoxicillin 250 MG / Clavulanate 125 MG Oral Tablet
- Last encounter: 2025-07-04
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Current Medication Status**
All medications in the chart have end dates in the past (most recent ended 2021). Current medication use is unknown based on chart alone — ask the patient what they are currently taking.

**2. Tobacco/Smoking Status**
Smoking assessment is past due. Verify: Do you currently smoke or use tobacco? When did you last use tobacco?

**3. Vital Signs**
No vitals are on record. Weight is particularly relevant given the obesity problem and prediabetes diagnosis.

**4. Allergy Status**
No allergy records exist. Confirm whether the patient has any drug, food, or environmental allergies.
```

</details>

```snapshot-record
{
  "pid": 19,
  "pubpid": "SYN-9F58219C",
  "name": "Carmen Pantoja",
  "dob": "1953-02-13",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 20 — Dortha Brakus (DOB 1953-11-26)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 79,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 79 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Acute viral pharyngitis; Stress; Past pregnancy history of miscarriage; Body mass index 30+ - obesity; Educated to high school level
- Active medications: Nitroglycerin 0.4 MG/ACTUAT Mucosal Spray; 24 HR metoprolol succinate 100 MG Extended Release Oral Tablet; Simvastatin 20 MG Oral Tablet; Clopidogrel 75 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel
- Last encounter: 2025-04-24
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Smoking/Tobacco Status**  
Tobacco assessment is past due. Smoking status must be verified at this visit.  
*Suggested question:* Do you currently smoke or use tobacco? When did you last use tobacco?

**2. Vital Signs**  
No vitals are on record. Weight measurement is past due.

**3. Recent Cardiac Medications**  
Nitroglycerin, metoprolol, simvastatin, and clopidogrel all initiated 2025-04-03. Confirm indication, tolerability, and adherence.

**4. Allergy Status**  
No allergy records exist in the chart. Confirm whether patient has any drug, food, or environmental allergies.

**5. HDL Cholesterol**  
Most recent result (2025-03-27) shows HDL 54.9 mg/dL flagged as abnormally high. Clarify clinical context and any symptoms.
```

</details>

```snapshot-record
{
  "pid": 20,
  "pubpid": "SYN-08ED9178",
  "name": "Dortha Brakus",
  "dob": "1953-11-26",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 79,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 21 — Riley Gleichner (DOB 1965-10-02)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Not in labor force; Stress; Medication review due; Social isolation; Body mass index 30+ - obesity
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel
- Last vitals: BP 133/88 on 2025-11-29
- Last encounter: 2025-11-29
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Assessment: Prostate Cancer Screening
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Not in labor force (SNOMED:741062008)
• Stress (SNOMED:73595000)
• Medication review due (SNOMED:314529007)
• Social isolation (SNOMED:422650009)
• Body mass index 30+ - obesity (SNOMED:162864005)

Recent labs:
• Lab: Glucose 73.6 mg/dL (2025-11-29)
• Lab: Hemoglobin A1c 6.2 % (2025-11-29)
• Lab: HDL Cholesterol 57.8 mg/dL (2024-11-23)
• Lab: Total Cholesterol 179.5 mg/dL (2024-11-23)

Medications and allergies:
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2018-10-20
• Immunization: CVX 113 on 2016-10-08
• Immunization: CVX 121 on 2016-10-08

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 21,
  "pubpid": "SYN-BE5925E0",
  "name": "Riley Gleichner",
  "dob": "1965-10-02",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 22 — Gabriel Paucek (DOB 1965-09-16)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Hyperlipidemia; Essential hypertension; Prediabetes; Past pregnancy history of miscarriage; Body mass index 30+ - obesity
- Active medications: amLODIPine 2.5 MG Oral Tablet; Hydrochlorothiazide 25 MG Oral Tablet; Simvastatin 10 MG Oral Tablet; lisinopril 10 MG Oral Tablet; 21 DAY ethinyl estradiol 0.000625 MG/HR / etonogestrel 0.005 MG/HR Vaginal System [NuvaRing]
- Last encounter: 2025-11-27
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Hyperlipidemia (SNOMED:55822004)
• Essential hypertension (SNOMED:59621000)
• Prediabetes (SNOMED:714628002)
• Past pregnancy history of miscarriage (SNOMED:161744009)
• Body mass index 30+ - obesity (SNOMED:162864005)

Recent labs:
• Lab: HDL Cholesterol 65.2 mg/dL (2025-11-20)
• Lab: Total Cholesterol 174.9 mg/dL (2025-11-20)
• Lab: Glucose 96.4 mg/dL (2025-11-20)
• Lab: Hemoglobin A1c 6.3 % (2025-11-13)

Medications and allergies:
• Medication: amLODIPine 2.5 MG Oral Tablet
• Medication: Hydrochlorothiazide 25 MG Oral Tablet
• Medication: Simvastatin 10 MG Oral Tablet
• Medication: lisinopril 10 MG Oral Tablet
• Medication: 21 DAY ethinyl estradiol 0.000625 MG/HR / etonogestrel 0.005 MG/HR Vaginal System [NuvaRing]

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2018-10-04
• Immunization: CVX 113 on 2016-09-22
• Immunization: CVX 121 on 2016-09-22

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 22,
  "pubpid": "SYN-8B1B2CF1",
  "name": "Gabriel Paucek",
  "dob": "1965-09-16",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 23 — Renay Runolfsson (DOB 1950-05-01)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Chronic pain; Essential hypertension; Body mass index 30+ - obesity; Prediabetes; Chronic sinusitis
- Active medications: Simvastatin 20 MG Oral Tablet; Clopidogrel 75 MG Oral Tablet; lisinopril 10 MG Oral Tablet; Acetaminophen 325 MG Oral Tablet [Tylenol]; Hydrochlorothiazide 25 MG Oral Tablet
- Last vitals: BP 124/6 on 2025-09-22
- Last encounter: 2025-09-22
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Current Medication Status**
The chart shows lisinopril, acetaminophen, and hydrochlorothiazide ended in August 2016. Simvastatin and clopidogrel have no end dates but are now 10 years old. Clarify which medications the patient is currently taking and whether any have been discontinued or changed.

**2. Tobacco/Smoking Status**
Smoking status must be verified — the tobacco assessment is past due and current status is not documented in the chart.

**3. Recent Encounter Context**
The chart documents an admission to hospice on 2025-05-05, followed by a general examination on 2025-09-22. Clarify the current clinical context and whether the patient remains in hospice care or has transitioned.

**Suggested patient questions:**
- "Which of the medications listed in our system are you currently taking?"
- "Do you currently smoke or use tobacco? When did you last use tobacco?"
- "Can you help me understand your current care situation — are you still receiving hospice services?"
```

</details>

```snapshot-record
{
  "pid": 23,
  "pubpid": "SYN-E4882106",
  "name": "Renay Runolfsson",
  "dob": "1950-05-01",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 24 — Dwight Leannon (DOB 1987-07-27)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Viral sinusitis; Dependent drug abuse; Chronic intractable migraine without aura; Chronic pain; Impacted molars
- Active medications: Penicillin V Potassium 500 MG Oral Tablet; cephalexin 500 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel
- Last encounter: 2026-02-27
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Viral sinusitis (SNOMED:444814009)
• Dependent drug abuse (SNOMED:6525002)
• Chronic intractable migraine without aura (SNOMED:124171000119105)
• Chronic pain (SNOMED:82423001)
• Impacted molars (SNOMED:196416002)

Recent labs:
• Lab: HDL Cholesterol 50.7 mg/dL (2024-10-14)
• Lab: Total Cholesterol 298.6 mg/dL (2024-10-14)
• Lab: Glucose 94.1 mg/dL (2024-10-14)
• Lab: Hemoglobin A1c 5.8 % (2024-10-14)

Medications and allergies:
• Medication: Penicillin V Potassium 500 MG Oral Tablet
• Medication: cephalexin 500 MG Oral Tablet
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2021-10-11
• Immunization: CVX 207 on 2021-03-01
• Immunization: CVX 113 on 2018-10-08

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 24,
  "pubpid": "SYN-D1294180",
  "name": "Dwight Leannon",
  "dob": "1987-07-27",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 25 — Carolyne Schuster (DOB 1960-03-24)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 79,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 79 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Medication review due; Loss of teeth; Hyperlipidemia; History of tubal ligation; Past pregnancy history of miscarriage
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; Naproxen sodium 220 MG Oral Tablet; Simvastatin 10 MG Oral Tablet; Simvastatin 10 MG Oral Tablet; Simvastatin 10 MG Oral Tablet
- Last encounter: 2025-07-06
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Treatment: Pneumococcal Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Medication review due (SNOMED:314529007)
• Loss of teeth (SNOMED:37320007)
• Hyperlipidemia (SNOMED:55822004)
• History of tubal ligation (SNOMED:267020005)
• Past pregnancy history of miscarriage (SNOMED:161744009)

Recent labs:
• Lab: HDL Cholesterol 77.8 mg/dL (2025-06-26)
• Lab: Total Cholesterol 158.0 mg/dL (2025-06-26)
• Lab: Glucose 88.0 mg/dL (2025-06-26)

Medications and allergies:
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: Naproxen sodium 220 MG Oral Tablet
• Medication: Simvastatin 10 MG Oral Tablet

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2020-05-21

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 25,
  "pubpid": "SYN-545EDADF",
  "name": "Carolyne Schuster",
  "dob": "1960-03-24",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 79,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 26 — Mónica Robles (DOB 1969-01-07)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 72,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "BP reading 151/88 is elevated. Recheck and review hypertension management.",
      "reason": "BP 151/88 is in stage 1-2 hypertension range; clinical attention warranted.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 3 (2 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 72 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- BP 151/88 is in stage 1-2 hypertension range; clinical attention warranted.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Body mass index 30+ - obesity; Recurrent urinary tract infection; Past pregnancy history of miscarriage; Anemia; Prediabetes
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; Naproxen sodium 220 MG Oral Tablet; Amoxicillin 250 MG Oral Capsule; sodium fluoride 0.0272 MG/MG Oral Gel; Acetaminophen 325 MG Oral Tablet
- Last vitals: BP 151/88 on 2026-02-24
- Last encounter: 2026-02-24
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Body mass index 30+ - obesity (SNOMED:162864005)
• Recurrent urinary tract infection (SNOMED:197927001)
• Past pregnancy history of miscarriage (SNOMED:161744009)
• Anemia (SNOMED:271737000)
• Prediabetes (SNOMED:714628002)

Recent labs:
• Lab: Glucose 83.4 mg/dL (2026-02-24)
• Lab: Hemoglobin A1c 6.4 % (2026-02-24)
• Lab: HDL Cholesterol 62.9 mg/dL (2025-02-18)
• Lab: Total Cholesterol 190.5 mg/dL (2025-02-18)

Medications and allergies:
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: Naproxen sodium 220 MG Oral Tablet
• Medication: Amoxicillin 250 MG Oral Capsule
• Medication: Acetaminophen 325 MG Oral Tablet

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2019-01-08
• Immunization: CVX 121 on 2019-01-08

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 26,
  "pubpid": "SYN-8774F49B",
  "name": "Mónica Robles",
  "dob": "1969-01-07",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 3,
    "suggested_patient_questions": 2,
    "clinician_actions": 1
  },
  "confidence_score": 72,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 27 — Leon Grimes (DOB 2022-08-26)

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
    {
      "text": "What happens when you are exposed to House dust mite (organism)?",
      "reason": "Allergy \"House dust mite (organism)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "What happens when you are exposed to Bee venom (substance)?",
      "reason": "Allergy \"Bee venom (substance)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 3 (3 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 64 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- House dust mite allergy: reaction not documented — confirm type and severity
- Bee venom allergy: reaction not documented — confirm type and severity
- Tobacco assessment past due — verify current smoking status
- Weight education past due
- Nutrition education past due
- Exercise education past due
- Penicillin V Potassium: course ended 2025-02-27 — current status unknown based on chart alone

KEY CONTEXT:
- Active problems: Medication review due (situation)
- Active medications: Epinephrine 1 MG/ML Auto-Injector 0.3 ML; Loratadine 5 MG Chewable Tablet
- Allergies: House dust mite (organism) (unknown); Mold (organism) (unknown); Bee venom (substance) (unknown)
- Last vitals: BP 122/69 on 2026-01-30
- Last encounter: 2026-01-30
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm Today

**Allergy Reactions (2 items):**
- **House dust mite** — reaction type and severity not documented. Ask: *What happens when you are exposed to house dust mite?*
- **Bee venom** — reaction type and severity not documented. Ask: *What happens when you are exposed to bee venom?*

**Tobacco/Smoking Status:**
- Assessment is past due. Ask: *Do you currently smoke or use tobacco? When did you last use tobacco?*

These three items carry clinical decision-making weight and should be clarified before the visit concludes.
```

</details>

```snapshot-record
{
  "pid": 27,
  "pubpid": "SYN-67E69603",
  "name": "Leon Grimes",
  "dob": "2022-08-26",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": false,
  "verifier_flags": {
    "total": 3,
    "suggested_patient_questions": 3,
    "clinician_actions": 0
  },
  "confidence_score": 64,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 28 — Otha Durgan (DOB 1969-06-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Anemia; Prediabetes; Chronic sinusitis; Body mass index 30+ - obesity; Educated to high school level
- Active medications: 2 ML Ondansetron 2 MG/ML Injection; Sodium Chloride 9 MG/ML Injectable Solution; 1 ML heparin sodium porcine 5000 UNT/ML Injection; sodium fluoride 0.0272 MG/MG Oral Gel; ferrous sulfate 325 MG Oral Tablet
- Last vitals: BP 119/76 on 2025-07-23
- Last encounter: 2025-10-24
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Assessment: Prostate Cancer Screening
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Anemia (SNOMED:271737000)
• Prediabetes (SNOMED:714628002)
• Chronic sinusitis (SNOMED:40055000)
• Body mass index 30+ - obesity (SNOMED:162864005)
• Educated to high school level (SNOMED:473461003)

Recent labs:
• Lab: HDL Cholesterol 31.5 mg/dL (2025-07-23)
• Lab: Total Cholesterol 140.1 mg/dL (2025-07-23)
• Lab: Glucose 83.6 mg/dL (2025-07-23)
• Lab: Hemoglobin A1c 6.2 % (2025-07-23)
• Lab: BUN 8.5 mg/dL (2024-08-20)

Medications and allergies:
• Medication: 2 ML Ondansetron 2 MG/ML Injection
• Medication: Sodium Chloride 9 MG/ML Injectable Solution
• Medication: 1 ML heparin sodium porcine 5000 UNT/ML Injection
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: ferrous sulfate 325 MG Oral Tablet

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2020-06-24
• Immunization: CVX 121 on 2020-06-24

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 28,
  "pubpid": "SYN-D1BF6C84",
  "name": "Otha Durgan",
  "dob": "1969-06-18",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 29 — Ronald Maggio (DOB 2024-10-19)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

ATTENTION:
- Multiple medication review due entries on active problem list (dates: 2025-12-27, 2025-09-27, 2024-10-19).
- Viral sinusitis documented since 2025-08-22; current status unclear.

KEY CONTEXT:
- Active problems: Medication review due (situation); Viral sinusitis (disorder)
- Last vitals: BP 123/89 on 2025-12-27
- Last encounter: 2025-12-27
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Smoking/Tobacco Status**  
The tobacco assessment reminder is past due. Smoking status must be verified at this visit.  
*Suggested question:* Do you currently smoke or use tobacco? When did you last use tobacco?

**2. Current Medications**  
No medication records are found in the chart. Confirm what medications (if any) the patient is currently taking.

**3. Allergies**  
No allergy records are documented. Confirm whether the patient has any known drug, food, or environmental allergies.

**4. Viral Sinusitis Status**  
Viral sinusitis has been on the problem list since 2025-08-22. Clarify whether this is still active or should be resolved.

**5. Medication Review**  
Three medication review items are flagged as due (most recent: 2025-12-27). Confirm the purpose and scope of the review needed.
```

</details>

```snapshot-record
{
  "pid": 29,
  "pubpid": "SYN-C1977187",
  "name": "Ronald Maggio",
  "dob": "2024-10-19",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 30 — Lekisha Bosco (DOB 1990-03-23)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "confidence": {
    "score": 47,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "BP reading 142/117 is severely elevated (hypertensive urgency). Recheck BP today and consider workup if confirmed.",
      "reason": "BP 142/117 is in hypertensive urgency range (diastolic ≥ 110 or systolic ≥ 180); requires same-day attention.",
      "tier": "critical"
    },
    {
      "text": "What happens when you are exposed to House dust mite (organism)?",
      "reason": "Allergy \"House dust mite (organism)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "What happens when you are exposed to Bee venom (substance)?",
      "reason": "Allergy \"Bee venom (substance)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    },
    {
      "text": "Latest vitals are 380 days old (from 2025-04-18) — can we take a fresh set today?",
      "reason": "Most recent vitals are 380 days old — may not reflect current status.",
      "tier": "standard"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 5 (5 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 47 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- BP 142/117 is in hypertensive urgency range (diastolic ≥ 110 or systolic ≥ 180); requires same-day attention.

ATTENTION:
- Allergy "House dust mite (organism)" has no reaction documented in the chart — confirm type and severity before prescribing.
- Allergy "Bee venom (substance)" has no reaction documented in the chart — confirm type and severity before prescribing.
- Most recent vitals are 380 days old — may not reflect current status.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Medication review due; Stress; Unhealthy alcohol drinking behavior; Chronic neck pain; Chronic pain
- Active medications: Ibuprofen 400 MG Oral Tablet [Ibu]; Ibuprofen 400 MG Oral Tablet [Ibu]; Ibuprofen 400 MG Oral Tablet [Ibu]; NDA020800 0.3 ML Epinephrine 1 MG/ML Auto-Injector; Terfenadine 60 MG Oral Tablet
- Allergies: House dust mite (organism) (unknown); Mold (organism) (mild); Bee venom (substance) (unknown)
- Last vitals: BP 142/117 on 2025-04-18
- Last encounter: 2025-06-30
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Medication review due (SNOMED:314529007)
• Stress (SNOMED:73595000)
• Unhealthy alcohol drinking behavior (SNOMED:10939881000119105)
• Chronic neck pain (SNOMED:1121000119107)
• Chronic pain (SNOMED:82423001)

Recent labs:
• Lab: Glucose 98.5 mg/dL (2025-04-18)
• Lab: Hemoglobin A1c 6.1 % (2025-04-18)
• Lab: HDL Cholesterol 51.8 mg/dL (2024-04-12)
• Lab: Total Cholesterol 177.6 mg/dL (2024-04-12)

Medications and allergies:
• Medication: Ibuprofen 400 MG Oral Tablet [Ibu]
• Medication: NDA020800 0.3 ML Epinephrine 1 MG/ML Auto-Injector
• Medication: Terfenadine 60 MG Oral Tablet
• Allergy: House dust mite (organism) — reaction not documented.
• Allergy: Mold (organism)
• Allergy: Bee venom (substance) — reaction not documented.

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2021-03-26

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 30,
  "pubpid": "SYN-CD42752C",
  "name": "Lekisha Bosco",
  "dob": "1990-03-23",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "verifier_flags": {
    "total": 5,
    "suggested_patient_questions": 5,
    "clinician_actions": 0
  },
  "confidence_score": 47,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 31 — Petrina Douglas (DOB 2003-04-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "confidence": {
    "score": 59,
    "label": "Guarded confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "What happens when you are exposed to House dust mite (organism)?",
      "reason": "Allergy \"House dust mite (organism)\" has no reaction documented in the chart — confirm type and severity before prescribing.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 2 (2 patient-questions, 0 clinician-actions)
**Validator status:** supported_with_uncertainty
**Confidence (internal):** 59 (Guarded confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Allergy "House dust mite (organism)" has no reaction documented in the chart — confirm type and severity before prescribing.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Gingivitis; Medication review due; Medication review due; Perennial allergic rhinitis with seasonal variation; Atopic dermatitis
- Active medications: {24 (drospirenone 3 MG / ethinyl estradiol 0.02 MG Oral Tablet) / 4 (inert ingredients 1 MG Oral Tablet) } Pack [Yaz 28 Day]; sodium fluoride 0.0272 MG/MG Oral Gel; {7 (ethinyl estradiol 0.01 MG Oral Tablet) / 84 (ethinyl estradiol 0.03 MG / levonorgestrel 0.15 MG Oral Tablet) } Pack [Seasonique]; NDA020800 0.3 ML Epinephrine 1 MG/ML Auto-Injector; Fexofenadine hydrochloride 30 MG Oral Tablet
- Allergies: Animal dander (substance) (mild); House dust mite (organism) (unknown); Mold (organism) (mild)
- Last vitals: BP 115/81 on 2025-06-20
- Last encounter: 2025-07-04
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Gingivitis (SNOMED:66383009)
• Medication review due (SNOMED:314529007)
• Perennial allergic rhinitis with seasonal variation (SNOMED:232353008)
• Atopic dermatitis (SNOMED:24079001)

Medications and allergies:
• Medication: {24 (drospirenone 3 MG / ethinyl estradiol 0.02 MG Oral Tablet) / 4 (inert ingredients 1 MG Oral Tablet) } Pack [Yaz 28 Day]
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: {7 (ethinyl estradiol 0.01 MG Oral Tablet) / 84 (ethinyl estradiol 0.03 MG / levonorgestrel 0.15 MG Oral Tablet) } Pack [Seasonique]
• Medication: NDA020800 0.3 ML Epinephrine 1 MG/ML Auto-Injector
• Medication: Fexofenadine hydrochloride 30 MG Oral Tablet
• Allergy: Animal dander (substance)
• Allergy: House dust mite (organism) — reaction not documented.
• Allergy: Mold (organism)

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2019-05-31
• Immunization: CVX 62 on 2016-05-13
```

</details>

```snapshot-record
{
  "pid": 31,
  "pubpid": "SYN-38ED4F59",
  "name": "Petrina Douglas",
  "dob": "2003-04-18",
  "verification_status": "supported_with_uncertainty",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 2,
    "clinician_actions": 0
  },
  "confidence_score": 59,
  "confidence_label": "Guarded confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 32 — Caterina Mante (DOB 2022-10-14)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Weight measurement past due
- BMI measurement past due
- Weight, nutrition, and exercise education past due
- Medication review due — multiple instances on problem list since 2022

KEY CONTEXT:
- Active problems: Medication review due (situation)
- Active medications: Acetaminophen 325 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel; Acetaminophen 160 MG Chewable Tablet; Amoxicillin 500 MG Oral Tablet; Ibuprofen 100 MG Oral Tablet
- Last encounter: 2025-10-17
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**Smoking/Tobacco Status**  
Tobacco assessment is past due. Verify current smoking status and last use directly with the patient.

**Vital Signs & Weight**  
No vitals or weight measurements are on record. Obtain current weight, BMI, and vital signs today.

**Current Medications**  
The most recent acetaminophen prescription ended 2025-10-30. Clarify whether the patient is currently taking any medications, including over-the-counter products.

**Allergies**  
No allergy records exist in the chart. Confirm allergy history (medications, foods, environmental).

**Medication Review**  
Multiple "medication review due" entries dating back to 2022 remain on the problem list. A comprehensive medication reconciliation is overdue.
```

</details>

```snapshot-record
{
  "pid": 32,
  "pubpid": "SYN-40E96868",
  "name": "Caterina Mante",
  "dob": "2022-10-14",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 33 — Cyrstal Labadie (DOB 1954-12-18)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Weight measurement past due
- Colon cancer screening past due
- Mammogram past due
- Pap smear past due
- Influenza vaccine past due
- Pneumococcal vaccine past due
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Simvastatin 10 MG: multiple medication records with overlapping dates; current status unclear

KEY CONTEXT:
- Active problems: Hyperlipidemia; Chronic obstructive bronchitis; History of tubal ligation; Sepsis; Body mass index 30+ - obesity
- Active medications: Simvastatin 10 MG
- Last encounter: 2025-06-14
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Treatment: Pneumococcal Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Hyperlipidemia (SNOMED:55822004)
• Chronic obstructive bronchitis (SNOMED:185086009)
• History of tubal ligation (SNOMED:267020005)
• Sepsis (SNOMED:91302008)
• Body mass index 30+ - obesity (SNOMED:162864005)

Recent labs:
• Lab: HDL Cholesterol 44.9 mg/dL (2025-06-07)
• Lab: Total Cholesterol 172.8 mg/dL (2025-06-07)
• Lab: Glucose 69.3 mg/dL (2025-06-07)

Medications and allergies:
• Medication: Simvastatin 10 MG Oral Tablet
• Medication: 60 ACTUAT Fluticasone propionate 0.25 MG/ACTUAT / salmeterol 0.05 MG/ACTUAT Dry Powder Inhaler
• Medication: Ibuprofen 400 MG Oral Tablet [Ibu]
• Medication: albuterol 5 MG/ML Inhalation Solution

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2019-04-27
• Immunization: CVX 113 on 2016-04-09

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 33,
  "pubpid": "SYN-AB5841F7",
  "name": "Cyrstal Labadie",
  "dob": "1954-12-18",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 34 — Eleni Wisoky (DOB 1984-03-05)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Weight measurement past due
- Mammogram past due
- Pap Smear past due
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Medication review due — multiple contraceptive regimens on record with overlapping/expired dates; current status unclear

KEY CONTEXT:
- Active problems: Stress (finding); Social isolation (finding); Medication review due (situation); Chronic low back pain (finding); Chronic pain (finding)
- Active medications: Sodium fluoride 0.0272 MG/MG Oral Gel
- Last encounter: 2026-01-26
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**Smoking/Tobacco Status**  
The tobacco assessment is past due. Smoking status must be verified at this visit — the chart does not document current or recent tobacco use.  
*Suggested question:* Do you currently smoke or use tobacco? When did you last use tobacco?

**Current Medications**  
The most recent documented contraceptive (oral tablet pack) ended 2021-06-08. Current status unknown based on chart alone. Clarify what hormonal or other contraception, if any, the patient is currently using.

**Vital Signs & Weight**  
No vitals are on record. Weight measurement is past due per reminders.

**Allergy Status**  
No allergy records exist. Confirm whether the patient has any drug, food, or environmental allergies.
```

</details>

```snapshot-record
{
  "pid": 34,
  "pubpid": "SYN-A49D2226",
  "name": "Eleni Wisoky",
  "dob": "1984-03-05",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 35 — Percy Doyle (DOB 2025-09-08)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- Medication review due since 2025-09-08

KEY CONTEXT:
- Active problems: Medication review due (situation)
- Last vitals: BP 109/86 on 2026-02-16
- Last encounter: 2026-02-16
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Medication Status**
No medications are documented in the chart. Confirm whether the patient is currently taking any medications, supplements, or over-the-counter products.

**2. Tobacco/Smoking Assessment [PAST DUE]**
Smoking status must be verified at this visit. Suggested question: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**3. Allergies**
No allergy records exist. Confirm any drug, food, or environmental allergies.

**4. Weight Documentation**
The most recent weight (17 lbs, recorded 2026-02-16) appears inconsistent with the patient's age based on well-child visit pattern. Verify current weight at today's visit.

**Suggested opening:** *"I notice we don't have current information on your medications, allergies, or tobacco use. Let's update those today, and I'll also get a fresh weight."*
```

</details>

```snapshot-record
{
  "pid": 35,
  "pubpid": "SYN-5B3BB272",
  "name": "Percy Doyle",
  "dob": "2025-09-08",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 36 — Hipolito Heller (DOB 1960-11-26)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Dependent drug abuse; Body mass index 30+ - obesity; Impacted molars; Chronic pain; Chronic intractable migraine without aura
- Active medications: sodium fluoride 0.0272 MG/MG Oral Gel; Galantamine 4 MG Oral Tablet; sodium fluoride 0.0272 MG/MG Oral Gel; Acetaminophen 325 MG Oral Tablet; Acetaminophen 21.7 MG/ML / Dextromethorphan Hydrobromide 1 MG/ML / doxylamine succinate 0.417 MG/ML Oral Solution
- Last encounter: 2026-02-26
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Current Medication Status**
The chart shows Galantamine with an end date of 2025-03-08, and sodium fluoride entries from 2023–2024 with same-day end dates. Clarify whether the patient is currently taking Galantamine and any other active medications not listed.

**2. Tobacco/Smoking Status**
Smoking status must be verified at this visit — the tobacco assessment is past due and current status is not documented.

**3. Vitals**
No vitals are on record. Weight is flagged as past due and is needed to assess obesity management.

**4. Allergy Status**
No allergy records exist. Confirm whether the patient has any drug or environmental allergies.

**Suggested patient questions:**
- "Are you currently taking the Galantamine, and are there any other medications or supplements you're taking that aren't listed here?"
- "Do you currently smoke or use tobacco? When did you last use tobacco?"
- "Do you have any allergies to medications, foods, or other substances?"
```

</details>

```snapshot-record
{
  "pid": 36,
  "pubpid": "SYN-97FC013F",
  "name": "Hipolito Heller",
  "dob": "1960-11-26",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 37 — Cameron Bailey (DOB 1973-06-25)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 72,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "BP reading 144/93 is elevated. Recheck and review hypertension management.",
      "reason": "BP 144/93 is in stage 1-2 hypertension range; clinical attention warranted.",
      "tier": "urgent"
    },
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 3 (2 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 72 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- BP 144/93 is in stage 1-2 hypertension range; clinical attention warranted.
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Anemia; Prediabetes; Chronic sinusitis; Body mass index 30+ - obesity; History of appendectomy
- Active medications: amLODIPine 2.5 MG Oral Tablet; amLODIPine 2.5 MG Oral Tablet; Amoxicillin 250 MG / Clavulanate 125 MG Oral Tablet; amLODIPine 2.5 MG Oral Tablet; amLODIPine 2.5 MG Oral Tablet
- Last vitals: BP 144/93 on 2025-09-08
- Last encounter: 2025-09-08
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Current Medication Status**  
The chart shows amlodipine ended in August 2019. Current antihypertensive therapy is unknown — confirm what the patient is taking now, especially given today's BP of 144/93 mmHg.

**2. Tobacco Use**  
Smoking status assessment is past due. Ask directly: *Do you currently smoke or use tobacco? When did you last use tobacco?*

**3. Blood Pressure Management**  
Today's reading (144/93) is elevated. Confirm whether the patient has been monitoring BP at home and review adherence to any current hypertension regimen.

**4. Procedure Orders**  
Four procedure orders appear in the chart (2025-09-08 and 2023-08-28) but are unnamed/unlabeled. Clarify what these procedures were or are intended to be.
```

</details>

```snapshot-record
{
  "pid": 37,
  "pubpid": "SYN-4457C89C",
  "name": "Cameron Bailey",
  "dob": "1973-06-25",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 3,
    "suggested_patient_questions": 2,
    "clinician_actions": 1
  },
  "confidence_score": 72,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 38 — Celsa Torphy (DOB 2000-01-26)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.
- Weight measurement past due.
- Pap Smear examination past due.
- Ibuprofen 200 MG: end date 2022-01-15; current status unknown based on chart alone.
- Levora (ethinyl estradiol/levonorgestrel): end date 2021-01-11; current status unknown based on chart alone.

KEY CONTEXT:
- Active problems: Medication review due (situation); Pre-eclampsia (disorder); Normal pregnancy (finding); Acute infective cystitis (disorder); Chronic sinusitis (disorder)
- Active medications: Ibuprofen 200 MG; Levora (ethinyl estradiol 0.03 MG / levonorgestrel 0.15 MG); Sodium fluoride 0.0272 MG/MG Oral Gel; Nitrofurantoin macrocrystals 25 MG / nitrofurantoin monohydrate 75 MG
- Last encounter: 2025-04-16
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Measurement: Weight
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Medication review due (SNOMED:314529007)
• Pre-eclampsia (SNOMED:398254007)
• Normal pregnancy (SNOMED:72892002)
• Acute infective cystitis (SNOMED:307426000)
• Chronic sinusitis (SNOMED:40055000)

Medications and allergies:
• Medication: Ibuprofen 200 MG Oral Tablet
• Medication: {21 (ethinyl estradiol 0.03 MG / levonorgestrel 0.15 MG Oral Tablet) / 7 (inert ingredients 1 MG Oral Tablet) } Pack [Levora 0.15/30 28 Day]
• Medication: sodium fluoride 0.0272 MG/MG Oral Gel
• Medication: nitrofurantoin macrocrystals 25 MG / nitrofurantoin monohydrate 75 MG Oral Capsule

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 207 on 2021-05-26
• Immunization: CVX 140 on 2019-03-27
```

</details>

```snapshot-record
{
  "pid": 38,
  "pubpid": "SYN-A4C62207",
  "name": "Celsa Torphy",
  "dob": "2000-01-26",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 39 — Orlando Bergstrom (DOB 2024-04-05)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- Weight recorded as 24.9 lbs on 2025-09-12; verify measurement accuracy and growth trajectory.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.
- Weight education past due.
- Nutrition education past due.
- Exercise education past due.
- BMI measurement past due.
- Medication review due since 2025-09-12.

KEY CONTEXT:
- Active problems: Medication review due (situation)
- Active medications: Epinephrine 1 MG/ML Auto-Injector 0.3 ML; Loratadine 5 MG Chewable Tablet
- Allergies: Animal dander (unknown); Mold (unknown); Latex (unknown)
- Last vitals: BP 124/76 on 2025-09-12
- Last encounter: 2025-09-12
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
## Chart Gaps to Confirm at Today's Visit

**1. Smoking/Tobacco Status**  
Tobacco assessment is past due. Verify current and recent tobacco use directly with the patient.

**2. Medication Review**  
Multiple medication reviews are flagged as due (most recent: 2025-09-12). Confirm:
- Current use of epinephrine auto-injector and loratadine (both started 2025-08-06)
- Any changes, side effects, or adherence issues since initiation

**3. Weight Documentation**  
Most recent weight (24.9 lbs, recorded 2025-09-12) appears inconsistent with the patient's age/development based on immunization history. Verify this value is accurate and current.

**4. Lab Results**  
No lab results on record. Clarify whether any labs are due or pending based on clinical indication.

---

**Suggested opening question:**  
"Since your last visit, have there been any changes to your medications, or any new symptoms with the epinephrine auto-injector or allergy medicine?"
```

</details>

```snapshot-record
{
  "pid": 39,
  "pubpid": "SYN-45D4E12B",
  "name": "Orlando Bergstrom",
  "dob": "2024-04-05",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```

## PID 40 — Kazuko Rath (DOB 1973-05-10)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": true,
  "confidence": {
    "score": 76,
    "label": "Moderate confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ]
}
```

**Verifier flags:** 2 (1 patient-questions, 1 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 76 (Moderate confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:**
  - Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value.

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Tobacco/smoking assessment past due — smoking status must be verified at this visit.

KEY CONTEXT:
- Active problems: Stress; Anemia; Prediabetes; Chronic sinusitis; Educated to high school level
- Active medications: Acetaminophen 325 MG / Oxycodone Hydrochloride 10 MG Oral Tablet [Percocet]; {28 (norethindrone 0.35 MG Oral Tablet) } Pack [Camila 28 Day]; Acetaminophen 325 MG / Oxycodone Hydrochloride 10 MG Oral Tablet [Percocet]; Acetaminophen 325 MG / Oxycodone Hydrochloride 10 MG Oral Tablet [Percocet]; Vitamin B12 5 MG/ML Injectable Solution
- Last vitals: BP 119/72 on 2025-08-28
- Last encounter: 2025-10-17
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
Clinical reminders:
• [PAST_DUE] Assessment: Colon Cancer Screening
• [PAST_DUE] Measurement: Mammogram
• [PAST_DUE] Examination: Pap Smear
• [PAST_DUE] Treatment: Influenza Vaccine
• [PAST_DUE] Assessment: Tobacco

Active problems:
• Stress (SNOMED:73595000)
• Anemia (SNOMED:271737000)
• Prediabetes (SNOMED:714628002)
• Chronic sinusitis (SNOMED:40055000)
• Educated to high school level (SNOMED:473461003)

Recent labs:
• Lab: Glucose 65.0 mg/dL (2025-08-28)
• Lab: Hemoglobin A1c 6.2 % (2025-08-28)
• Lab: HDL Cholesterol 59.4 mg/dL (2023-07-13)
• Lab: Total Cholesterol 138.2 mg/dL (2023-07-13)

Medications and allergies:
• Medication: Acetaminophen 325 MG / Oxycodone Hydrochloride 10 MG Oral Tablet [Percocet]
• Medication: {28 (norethindrone 0.35 MG Oral Tablet) } Pack [Camila 28 Day]
• Medication: Vitamin B12 5 MG/ML Injectable Solution

Social history:
• Exercise: Sedentary (Synthea)

Immunizations:
• Immunization: CVX 140 on 2020-06-25

Procedure orders:
```

</details>

```snapshot-record
{
  "pid": 40,
  "pubpid": "SYN-21D0E966",
  "name": "Kazuko Rath",
  "dob": "1973-05-10",
  "verification_status": "supported",
  "used_fallback": true,
  "verifier_flags": {
    "total": 2,
    "suggested_patient_questions": 1,
    "clinician_actions": 1
  },
  "confidence_score": 76,
  "confidence_label": "Moderate confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [
    "Take a fresh a1c measurement and record it in the chart; do not rely on the briefing for this value."
  ],
  "errored": false,
  "error_reason": ""
}
```

## PID 41 — Stacie Dooley (DOB 1992-11-09)

**Briefing JSON (structural shape — diff-compared):**

```json
{
  "verification_status": "supported",
  "used_fallback": false,
  "confidence": {
    "score": 88,
    "label": "High confidence"
  },
  "suggested_patient_questions": [
    {
      "text": "Do you currently smoke or use tobacco? When did you last use tobacco?",
      "reason": "Tobacco/smoking assessment past due — smoking status must be verified at this visit.",
      "tier": "urgent"
    }
  ],
  "clinician_actions": []
}
```

**Verifier flags:** 1 (1 patient-questions, 0 clinician-actions)
**Validator status:** supported
**Confidence (internal):** 88 (High confidence)
**LLM-judge composite:** n/a (judge not run)
**Notable items:** (none)

<details><summary>Briefing text (human review only — excluded from diff)</summary>

```
TODAY:
- No same-day attention items flagged from chart data.

ATTENTION:
- Weight measurement past due
- Pap smear past due
- Tobacco/smoking assessment past due — smoking status must be verified at this visit
- HDL cholesterol elevated at 55.3 mg/dL (ref: 40-99) on 2024-01-22
- No active medications documented; all contraceptive and antibiotic records are historical (ended 2022 or earlier)

KEY CONTEXT:
- Active problems: Stress (finding); Dependent drug abuse (disorder); Chronic pain (finding); Chronic intractable migraine without aura (disorder); Impacted molars (disorder)
- Last encounter: 2026-01-25
```

</details>

<details><summary>Clarify answer (human review only — excluded from diff)</summary>

```
# Chart Gaps to Confirm at Today's Visit

**Smoking/Tobacco Status**  
Tobacco assessment is past due. Verify current smoking status and last use directly with the patient.

**Current Contraception**  
All documented contraceptive methods have end dates in the past (most recent: Kyleena IUD ended 2022-05-25). Current status unknown based on chart alone. Ask what contraception, if any, the patient is currently using.

**Vitals**  
No weight or vital signs on record. Obtain baseline measurements today.

**Medication Reconciliation**  
All medications in the chart have historical end dates. Confirm what the patient is currently taking for chronic pain, migraines, and stress management.
```

</details>

```snapshot-record
{
  "pid": 41,
  "pubpid": "SYN-3F8DCA81",
  "name": "Stacie Dooley",
  "dob": "1992-11-09",
  "verification_status": "supported",
  "used_fallback": false,
  "verifier_flags": {
    "total": 1,
    "suggested_patient_questions": 1,
    "clinician_actions": 0
  },
  "confidence_score": 88,
  "confidence_label": "High confidence",
  "judge_composite": null,
  "judge_verdict": "",
  "notable_items": [],
  "errored": false,
  "error_reason": ""
}
```
