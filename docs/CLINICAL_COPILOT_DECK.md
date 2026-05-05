# Clinical Co-Pilot Deck + Speaker Notes

## Slide 1 — What We Built

- Clinical Co-Pilot for OpenEMR pre-visit support
- Goal: accurate, actionable, doctor-first summaries
- Principle: truth-first and uncertainty-visible

Speaker notes:
- We reduce chart-review friction, not clinician autonomy.
- The assistant is helpful only when it is trustworthy.
- Every response is either evidence-backed or explicitly constrained.

## Slide 2 — Problem We Solved

- Fragmented chart data slows pre-visit prep
- Important gaps are easy to miss
- Existing AI tools can overstate certainty

Speaker notes:
- This is a workflow reliability problem before it is an AI problem.
- Missing medication timing/allergy reaction details are common.
- Doctors need concise next actions, not generic summaries.

## Slide 3 — Architecture Decision

- Single-agent guarded pipeline
- session -> evidence -> verification -> llm -> validation -> response
- No multi-agent orchestration in production flow

Speaker notes:
- We chose single-agent for determinism and auditability.
- Fewer moving parts means fewer hidden failure paths.
- This keeps incident triage and compliance simpler.

## Slide 4 — State and Session

- Patient-scoped session token (`CoPilotSessionManager`)
- Short-lived token to prevent context bleed
- Response cache keyed by pid + evidence hash + prompt version

Speaker notes:
- Session scope ensures patient isolation.
- Cache protects latency/cost without changing truth source.
- Prompt versioning gives reproducible behavior for review.

## Slide 5 — LLM Strategy

- Anthropic Messages API with model configurability via `COPILOT_MODEL`
- Verification + post-generation validation gate every model output
- Safety does not depend on the model — the guards are deterministic

Speaker notes:
- We picked Anthropic for the BAA-eligible production path and tool-forcing structured output.
- Model can be swapped via env var; verification and validation guards stay constant.
- The deterministic guards keep behaviour reproducible across model versions.

## Slide 6 — Tooling and Data

- `EvidenceAssembler` pulls chart facts
- `VerificationLayer` flags deterministic gaps
- `PostGenerationValidator` blocks unsafe outputs

Speaker notes:
- We do not let the model define clinical truth.
- Clarify uses the same guarded path as briefing.
- Action prompts come from verified chart opportunities.

## Slide 7 — Observability

- Langfuse + OpenTelemetry tracing enabled
- Captured: model, tokens, latency, fallback, confidence
- Trace contract remains metadata-only

Speaker notes:
- We can debug outcomes without storing prompt PHI in traces.
- `trace_id` links runtime behavior to eval evidence.
- We now emit `total_tokens` and generation metadata.

## Slide 8 — Evaluation Approach

- Automated doctor-value loop across all patients
- Happy/sad-path checks for briefing + clarify
- Evidence exports in `output/evals/`

Speaker notes:
- We measure usefulness and safety, not just “response exists.”
- Latest local full run is 40/40 passing with updated criteria.
- Railway cohort probes are stored as timestamped evidence files.

## Slide 9 — Verification + Confidence

- Verification statuses: supported/uncertain/partial/cannot_answer
- Confidence signal: score + label + rationale
- Escalation triggers: fallback, cannot_answer, uncertainty

Speaker notes:
- Confidence is deterministic and evidence-informed.
- Lower confidence should change clinician behavior toward confirmation.
- The UI trust rail makes this visible at a glance.

## Slide 10 — Failure Modes and Security

- Safe degradation path through deterministic fallback
- Validator protects against unsafe or fabricated assertions
- API keys via environment variables and traceable operations

Speaker notes:
- Fail-safe beats silent failure in clinical tooling.
- Injection/unsafe claims are handled in validation rules.
- Runtime telemetry supports fast incident response.

## Slide 11 — Current Truth (Deployment)

- Railway has seeded Synthea cohort active
- Live cohort probes and full local eval completed
- Remaining tuning area: reduce fallback frequency on specific records

Speaker notes:
- We are grounding claims in run artifacts, not assumptions.
- Runtime behavior is measurable and reproducible.
- Quality work now focuses on targeted false-positive validator tuning.

## Slide 12 — Next Steps

- Finalize golden cohort pass criteria on Railway
- Complete analytics dashboard implementation from spec
- Implement persisted session-recording + HITL review loop
- Publish final Gauntlet status update with evidence links

Speaker notes:
- We keep priorities in this order: doctor value, truth, safety.
- Each next step is tied to measurable telemetry or eval criteria.
- This is now an execution phase, not an architecture debate.
