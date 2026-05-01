# Clinical Co-Pilot Analytics Dashboard Spec

## Goal

Provide a doctor/operator dashboard that turns existing Co-Pilot telemetry into actionable quality and reliability signals.

## Data Sources

- `trace_metadata` from `BriefingResponse` and `ClarifyResponse`
  - `input_tokens`
  - `output_tokens`
  - `total_tokens`
  - `latency_ms`
  - `model_id`
  - `estimated_cost_usd`
  - `trace_id`
- Span attributes emitted by `CoPilotService`
  - `openemr.copilot.request_type`
  - `openemr.copilot.used_fallback`
  - `openemr.copilot.llm_called`
  - `openemr.copilot.confidence_score`
  - `openemr.copilot.usage_details`
  - `openemr.copilot.generation_type`
  - `gen_ai.usage.input_tokens`
  - `gen_ai.usage.output_tokens`
  - `gen_ai.usage.total_tokens`
  - `gen_ai.request.model`
  - `gen_ai.response.model`

## MVP (Now)

### Reliability Panel

- Briefing success rate
- Clarify success rate
- Fallback rate (`used_fallback=true`)
- Verification status distribution
- Top runtime errors (5xx and exceptions)

### Quality Panel

- Confidence score distribution (0-100 buckets)
- Mean confidence by verification status
- Follow-up usefulness proxies:
  - `% with suggested_patient_questions > 0`
  - `% with clinician_actions > 0`

### Cost/Performance Panel

- Tokens per request (`input`, `output`, `total`)
- P50/P95 latency by request type
- Estimated cost trend (`estimated_cost_usd`; expected 0 for `:free` models)
- Model usage mix over time

## V2 (Near-Term)

- Cohort comparison (Jane/John/Synthea tagged views)
- Drift alerts:
  - sudden fallback spikes
  - sudden confidence drop
  - token/latency outliers
- Prompt version comparison dashboard
- "Doctor value" scorecard from eval artifacts in `output/evals/`

## V3 (Scale)

- Facility/site segmentation
- Per-clinician aggregate quality (de-identified)
- Human-in-the-loop review queue for:
  - low confidence
  - cannot_answer
  - repeated fallback
- Session recording insight linkage (transcript insight -> chart update completion status)

## Operational Definitions

- **Success:** non-error API response with non-empty briefing/answer.
- **Fallback Event:** response where `used_fallback=true`.
- **High-Risk Response:** `verification_status=cannot_answer` or confidence `< 50`.
- **Cost-Trackable Request:** request with non-null `trace_id` and token fields.

## Acceptance Criteria

- Dashboard can answer in under 60 seconds:
  - "Is quality degrading today?"
  - "Are doctors seeing too many fallback briefings?"
  - "What is token and latency cost by model?"
- Every chart row is trace-linkable via `trace_id`.
- No PHI content is required for dashboard metrics.
