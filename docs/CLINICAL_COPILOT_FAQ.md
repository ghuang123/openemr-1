# Clinical Co-Pilot FAQ (Living, Evidence-Grounded)

This document is a living FAQ for defense prep, product discussions, and implementation trade-offs.
Every answer should be grounded in verifiable evidence from code, logs, tests, or direct product behavior.

## How to Use This FAQ

- Add questions to the "Question Backlog" section as they come up.
- Move a question to "Answered FAQ" only after evidence is captured.
- For each answer, include:
  - Claim
  - Evidence source
  - Confidence level
  - Open risks
  - Next verification step (if confidence is not high)

## Answer Quality Contract

Each answer should be:

- Truth-grounded: no assumptions presented as facts.
- Traceable: cite exact files, logs, tests, or runtime observations.
- Clinically safe: distinguish "known from chart" vs "missing in chart."
- Actionable: include what the doctor should do next when uncertainty exists.

Confidence scale:

- High: confirmed by runtime evidence and code/test alignment.
- Medium: strongly supported by code/tests, pending runtime confirmation.
- Low: hypothesis only; requires explicit validation.

## Doctor-First Value Lens

The co-pilot is helpful to doctors when it reduces pre-visit cognitive load without hiding uncertainty.

### Core jobs-to-be-done

- Surface what needs action now (due/past-due reminders).
- Compress chart complexity into a fast pre-visit scan.
- Highlight gaps that require patient confirmation.
- Prevent false confidence by labeling missing/uncertain data.

### Actionability principles

- Lead with actions, not narrative.
- Always show "why this is shown" with chart-grounded evidence.
- Provide one-click follow-up prompts for chart gaps.
- Keep uncertainty explicit and non-negotiable.
- Prefer deterministic fallback over plausible hallucination.

### UX improvements backlog (doctor-centered)

1. Add "Action Now" rail at top:
   - due reminders
   - high-risk uncertainty flags
   - one-tap question prompts
2. Add evidence chips to each claim:
   - source type (problem list, lab, vitals, med list)
   - date recency indicator
3. Add "Missing for decision" panel:
   - unresolved allergies reaction
   - meds without start/end context
   - absent prior encounters/vitals
4. Clarify confidence semantics:
   - Supported
   - Supported with uncertainty
   - Deterministic fallback in effect
5. Add chart-sync checks:
   - detect table-source mismatches (e.g., prescriptions vs lists)
   - block "high confidence" if source coherence fails

## Question Backlog (To Be Answered)

Use this format for each incoming question:

### Q-XXXX: <question text>

- Status: pending
- Owner:
- Priority: high | medium | low
- Needed evidence:
  - [ ] code path
  - [ ] runtime logs
  - [ ] test coverage
  - [ ] UI verification

## Answered FAQ

Use this format when answering:

### Q-XXXX: <question text>

- Answer:
- Evidence:
  - Code:
  - Runtime:
  - Tests:
- Confidence: High | Medium | Low
- Risk notes:
- Next validation step:

---

Maintainer note: if evidence is missing, keep the item in "Question Backlog" and do not promote to "Answered FAQ."
