# Clinical Co-Pilot Session Recording Plan (Persisted + Human-in-the-Loop)

## Objective

Design a persisted session-recording mode so transcript-derived insights are retained, reviewable, and traceable back to chart updates.

## Current Behavior (Gap)

- Transcript and auto-insight cards are browser-side only.
- Insights are easy to lose in scroll noise.
- No deterministic persistence path back into OpenEMR workflow.

## Target Behavior

- Persist transcript events and generated insight cards per session.
- Link each insight to a review action: accepted, edited, dismissed.
- Track whether accepted insights were applied to chart fields.

## Proposed Architecture

### 1) Session Domain Model

- `session_id` (uuid)
- `pid`, `user_id`, `started_at_utc`, `ended_at_utc`
- `mode` (`transient` | `persisted`)
- `status` (`active` | `completed` | `abandoned`)

### 2) Persisted Tables (new)

- `copilot_session`
- `copilot_transcript_event`
  - `event_type` (`interim`, `final`, `insight_generated`)
  - `content`
  - `source_timestamp`
- `copilot_insight_review`
  - `insight_id`
  - `review_status` (`accepted`, `edited`, `dismissed`)
  - `reviewed_by`, `reviewed_at_utc`
  - `applied_to_chart` boolean

### 3) API Endpoints

- `POST /clinical_copilot_ajax.php?action=session_record_start`
- `POST /clinical_copilot_ajax.php?action=session_record_event`
- `POST /clinical_copilot_ajax.php?action=session_record_review`
- `POST /clinical_copilot_ajax.php?action=session_record_close`

### 4) UI Flow

- Add "Persist session" toggle at recording start.
- Insights render in a dedicated review rail (not inline-only).
- Each insight has Accept/Edit/Dismiss controls.
- Accepted insights can pre-fill chart update prompts.

## Human-in-the-Loop Requirements

- No auto-write into chart from transcript insight.
- Every insight requires explicit clinician confirmation.
- Review actions are audit logged with timestamp and user.
- Dismissed insights remain visible in audit history.

## Telemetry Requirements

- `openemr.copilot.recording.persisted` (bool)
- `openemr.copilot.recording.event_count`
- `openemr.copilot.insight.accept_rate`
- `openemr.copilot.insight.apply_rate`
- `openemr.copilot.insight.time_to_review_ms`

## Delivery Phases

### Phase 1 (MVP)

- Persist session + transcript events.
- Render persisted transcript on panel reload.
- Manual review status for each insight.

### Phase 2

- Chart-field linkage for accepted insights.
- Operator dashboard metrics for review/apply rates.
- Escalation queue for repeated dismissed insights.

### Phase 3

- Facility-level analytics and workflow optimization.
- Optional summarization over reviewed (accepted) insights only.

## Acceptance Criteria

- Refreshing the browser does not lose persisted session transcript.
- Every generated insight has explicit review state.
- No chart write occurs without user confirmation.
- Insight-to-chart application events are queryable and auditable.
