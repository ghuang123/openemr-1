# Clinical Co-Pilot Golden Standard (Happy/Sad Paths)

This document defines how we verify that Clinical Co-Pilot is useful, safe, and consistently formatted.
It is grounded in current implementation behavior.

## 1) What Was Actually Tested

Current verified checks in this session:

- Isolated ClinicalCoPilot tests: `117/117` pass.
- Isolated Twig compilation tests: `281/281` pass.
- Docker DB spot checks for Synthea data cleanliness:
  - medications/problems/allergies title fields populated
  - encounter reasons populated
  - expected uncertainty present for some allergy reactions

Notes:

- Local Docker snapshot currently contains Synthea patients but not Jane/John.
- This means Jane/John runtime validation must be done against Railway (or a reseeded local DB including golden patients).

## 2) Current Agent Flow (Ground Truth)

Backend sequence (from `CoPilotService`):

1. Validate short-lived session token.
2. Assemble evidence bundle from chart tables.
3. Run deterministic verification rules.
4. Generate LLM response with chart data block.
5. Run post-generation validator rules.
6. If violations exist, use deterministic fallback text.
7. Return DTO fields for UI rendering.

UI sequence (from `panel.html.twig`):

1. Render trust rail (`verification_status`, `used_fallback`).
2. Render briefing body into section cards.
3. Render suggested patient questions.
4. Render clinician actions.
5. Allow follow-up clarify question and render answer + trust badge.

## 3) Happy Path Definitions

### HP-1: Supported

Expected:

- `verification_status` is `supported`.
- `used_fallback` is `false`.
- Briefing cards render with readable sectioned bullets/paragraphs.
- Follow-up answer renders with trust badge and no formatter artifacts.

### HP-2: Supported with uncertainty

Expected:

- `verification_status` is `supported_with_uncertainty`.
- Uncertainty is explicit (missing reaction/date context not hidden).
- Suggested patient questions are populated and clinically specific.
- UI remains fully readable and structured.

### HP-3: Deterministic fallback still useful

Expected:

- `used_fallback` is `true` and fallback badge is visible.
- Fallback includes meaningful sections (reminders/problems/vitals/labs/meds/allergies where available).
- No blank body / no malformed markdown artifacts.

## 4) Sad Path Definitions

### SP-1: Cannot answer (thin evidence)

Expected:

- API returns controlled 422 error (`ERR_EVIDENCE_TOO_THIN`).
- UI shows safe error state, no crash.

### SP-2: Session expired/invalid

Expected:

- API returns 401 with `expired`.
- UI transitions to expired state and allows renew.

### SP-3: CSRF invalid

Expected:

- API returns 403 (`ERR_CSRF_INVALID`).
- UI shows clear retry path.

### SP-4: Provider failure

Expected:

- API returns 503 (`ERR_PROVIDER_UNAVAILABLE`) or generic internal error.
- UI shows non-silent error and retry path.

## 5) Golden Standard Acceptance Criteria

A release is considered golden when:

1. ClinicalCoPilot isolated tests pass.
2. Twig isolated tests pass.
3. Happy paths HP-1 to HP-3 pass on target environment.
4. Sad paths SP-1 to SP-4 pass with safe UX behavior.
5. Formatting quality checks pass:
   - no duplicated bullets in action lists
   - no empty section cards
   - normalized bullets/spacing in briefing cards
6. Runtime usefulness checks pass:
   - trust badge present
   - action list populated when uncertainty exists
   - fallback content is still actionable

## 6) Follow-Up Question Section — What It Is and Why It Exists

There are two different "question/action" channels:

- `suggested_patient_questions`:
  - produced from verifier flags (pre-LLM)
  - purpose: prompt the physician to close chart gaps safely
- `clinician_actions`:
  - produced from validator violations (post-LLM)
  - purpose: chart-update actions when model output exposed uncertainty or unsafe phrasing

Clarify flow:

- physician asks a follow-up question
- same evidence pipeline runs
- answer is validated and can fallback
- response includes trust badge and optional suggested question

Value proposition:

- Not a chatbot flourish; it is the mechanism that converts uncertainty into next-step clinical questions.

## 7) Iteration Loop (Per Change)

For each change to prompts/validator/UI formatting:

1. Run isolated tests (ClinicalCoPilot + Twig).
2. Execute happy/sad scenario checks.
3. Record pass/fail in a run log with evidence.
4. If failures occur:
   - classify as data-shape, generation-shape, or rendering-shape issue
   - patch smallest layer that fixes it (prefer formatter/normalizer before model changes)
5. Re-run same suite until green.

## 8) Commands

Run isolated ClinicalCoPilot tests:

`docker compose exec -T openemr bash -lc "cd /var/www/localhost/htdocs/openemr && composer phpunit-isolated -- --filter ClinicalCoPilot"`

Run Twig isolated tests:

`docker compose exec -T openemr bash -lc "cd /var/www/localhost/htdocs/openemr && composer phpunit-isolated -- --filter Twig"`

---

Use this as the release gate reference before declaring UI/helpfulness "done."
