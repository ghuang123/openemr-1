# Clinical Co-Pilot — Langfuse Guide

**Audience:** anyone who needs to understand what the Co-Pilot emits to Langfuse, how to use it, and what we plan to add.

**Last verified:** 2026-05-01 against deploy `ff7ac0e0-711a-4120-bed8-b4a787e020a7`.

**Companion docs**

- `docs/copilot-observability.md` — operational env-var + verification reference (canonical truth for config)
- `docs/COPILOT_OBSERVABILITY_EXECUTION_PLAN.md` — phased rollout plan (Phases 0–6)
- `docs/COPILOT_SCORE_STANDARD_PLAN.md` — score taxonomy plan
- `docs/COPILOT_SESSION_RECORDING_PLAN.md` — voice/transcript persistence plan
- `docs/COPILOT_HELPFULNESS_EVAL_RESULTS.md` — golden cohort run reports

---

## 1. Quick Start

You landed on this page because you need to do one of these:

| If you want to… | Read section |
|---|---|
| Understand what we track and why | §3 |
| Find a specific trace from a doctor report or trace fragment | §5.1 |
| Read or interpret a confidence score | §5.2 |
| Filter Langfuse to find problem cases | §5.3 |
| Hook up Langfuse Sessions | §7 |
| Know what's missing and what's next | §8 |
| Configure env vars on a new environment | §9 |
| Diagnose "I don't see traces" | §10 |

---

## 2. What is Langfuse and why we use it

**Langfuse** is an open-source LLM observability platform. We use the **HIPAA tier of Langfuse Cloud** (`hipaa.cloud.langfuse.com`) to capture three streams of data per Co-Pilot request:

1. **Traces** — distributed-trace spans that record the full pipeline: session validation → evidence assembly → verification → LLM call → post-generation validation → optional fallback.
2. **Scores** — typed numeric/categorical/boolean records that quantify quality dimensions of each request (confidence, verification status, fallback usage, etc.).
3. **Trace metadata** — IDs and version stamps that make traces correlatable to logs, the database, and (eventually) the doctor's UI.

**Why Langfuse over plain logs:**

- Per-request cost + token analytics out of the box
- Trace-based filtering and search (e.g., "show me all traces with `used_fallback=true` in the last 24h")
- Score trends over time (regression detection target for our golden eval)
- HIPAA tier with signed BAA — required for real PHI

**What we deliberately do NOT send:**

- Patient PHI (name, DOB, MRN, chart text)
- Prompt or completion content
- Doctor identity (raw `userId`)

The export path is **metadata-only by design**. The single guard is `isAllowedTelemetryKey()` at `src/ClinicalCoPilot/Service/CoPilotService.php:1004-1064` — only attribute keys prefixed with `openemr.copilot.` or `gen_ai.` pass.

---

## 3. Architecture (how data gets to Langfuse)

```
[OpenEMR PHP request]
       │
       ▼
[CoPilotService::briefing() / clarify()]
       │  ├──► observability.trace() ──► OTel SDK ──► BatchSpanProcessor ──► OTLP/HTTP ──► Langfuse /api/public/otel/v1/traces
       │  └──► emitTraceScore()    ──► LangfuseScoreEmitter ──► HTTP POST ──► Langfuse /api/public/scores
       │
       ▼
[BriefingResponse / ClarifyResponse DTO]
       │  carries trace_metadata = { trace_id, request_id, workflow_session_id, ... }
       ▼
[clinical_copilot_ajax.php]
       │  serializes JSON
       ▼
[Co-Pilot panel JS] — renders, displays trace_id fragment in trust rail
```

Key implementation files:

| Concern | File |
|---|---|
| Span/event emission API | `src/ClinicalCoPilot/Observability/ObservabilityServiceInterface.php` |
| OTel implementation | `src/ClinicalCoPilot/Observability/OpenTelemetryObservabilityService.php` |
| Service factory + env wiring | `src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php` |
| Native score POST | `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php` |
| Allowlist + emission glue | `src/ClinicalCoPilot/Service/CoPilotService.php` (search `setSafeCurrentSpanAttributes`, `addSafeEvent`, `emitLangfuseTraceScores`) |

---

## 4. What we track today (full inventory)

### 4.1 Spans (the trace pipeline)

Every briefing or clarify request produces this span tree under one **root trace**:

```
clinical_copilot.briefing  (or  clinical_copilot.clarify)
├── clinical_copilot.session.validate
├── clinical_copilot.evidence.assemble
├── clinical_copilot.verification.run
├── clinical_copilot.llm.complete            ← only on non-cache, non-fallback paths
├── clinical_copilot.validation.post_generation
└── clinical_copilot.fallback.build          ← only when validator rejects LLM output
```

Session-issuance is its own one-span trace: `clinical_copilot.session.issue`.

**Span purposes (plain English):**

| Span | What it does |
|---|---|
| `session.issue` | Issues a short-lived auth token bound to user+patient |
| `session.validate` | Verifies the token+user+pid triplet is still valid |
| `evidence.assemble` | Pulls problem list, meds, allergies, vitals, labs from OpenEMR |
| `verification.run` | Runs claim-verification rules; produces `VerifiedBundle` with flags |
| `llm.complete` | HTTP call to OpenRouter (model: `google/gemini-2.0-flash:free` typically) |
| `validation.post_generation` | Runs deterministic validator on LLM text; flags violations |
| `fallback.build` | Builds the safe deterministic response when validator rejected LLM |
| `briefing` / `clarify` | Root span — wraps the whole pipeline, carries final attributes |

### 4.2 Trace metadata contract (returned in every response)

Every `BriefingResponse.trace_metadata` and `ClarifyResponse.trace_metadata` carries this contract. **Schema version: `1.0.0`**.

| Field | Type | Purpose |
|---|---|---|
| `trace_id` | string\|null | 32-hex OTel trace ID — search anchor in Langfuse, logs, support tickets |
| `trace_schema_version` | string | Currently `"1.0.0"`; bump when contract changes |
| `request_type` | string | `"briefing"` or `"clarify"` |
| `copilot_request_id` | string | 16-char hex, unique per API call (idempotency anchor) |
| `copilot_workflow_session_id` | string | 32-char hex `sha256(token \| userId \| pid)` — stable across briefing+clarify in same token lifetime |
| `parent_request_id` | string\|null | Reserved for chained turns (currently always `null`) |
| `turn_index` | int | `0` for briefing, `1` for clarify (multi-turn chaining not yet built) |
| `input_tokens` / `output_tokens` / `total_tokens` | int | Token usage from LLM |
| `latency_ms` | float | LLM call wall-clock; `0.0` on no-LLM paths |
| `model_id` | string | LLM model id (e.g. `"google/gemini-2.0-flash:free"`); `"none"` on no-LLM paths |
| `estimated_cost_usd` | float\|null | Estimated cost; `null` if pricing unknown for this model |
| `cached` | bool | Present (=true) only on cache-hit paths |
| `cache_source_trace_id` | string\|null | The trace_id of the original cached generation |

### 4.3 Native Langfuse scores (six dimensions per request)

Emitted by `emitLangfuseTraceScores()` at `src/ClinicalCoPilot/Service/CoPilotService.php:897-958`. All linked to the root trace_id.

| Score name | Type | Range | Clinical meaning |
|---|---|---|---|
| `copilot_confidence` | NUMERIC | 5..99 | Composite quality score: verification base − gap penalty − fallback penalty − action penalty |
| `copilot_confidence_normalized` | NUMERIC | 0.0..1.0 | Same divided by 100 (analytics-friendly) |
| `copilot_verification_status` | CATEGORICAL | `supported`, `supported_with_uncertainty`, `partial`, `cannot_answer` | Output of the claim-verification layer |
| `copilot_used_fallback` | BOOLEAN | 0 / 1 | Whether deterministic fallback replaced LLM output |
| `copilot_doctor_actionability` | BOOLEAN | 0 / 1 | Whether the response contains ≥1 patient question or clinician action |
| `copilot_helpfulness_band` | CATEGORICAL | `high_actionable`, `high_informational`, `moderate_actionable`, `moderate_informational`, `guarded_actionable`, `guarded_informational` | 6-bucket composite of confidence + actionability + fallback state |
| `copilot_proposal_outcome` | NUMERIC | 0.0 / 0.5 / 1.0 | **W5 — closed-loop signal.** Doctor's review of a single AI-proposed chart update: 1.0 accepted, 0.5 edited, 0.0 rejected. Emitted per proposal with `proposal_id` as discriminator so N proposals per visit produce N independent score rows. |
| `copilot_proposal_edit_distance` | NUMERIC | 0..N | **W5.** Count of fields changed between AI proposal and doctor's edited version. Only emitted when `proposal_outcome=0.5` (edited). Cheap proxy for "how much rework did the AI cause." |

**Important caveat:** These six scores are **system-judged**, not doctor-judged. They reflect what the verifier and validator concluded, not whether the doctor found the output useful. Closing this gap is the single highest-priority workstream in §8.

### 4.4 Trace attributes glossary

All keys must pass `isAllowedTelemetryKey()` (prefix `openemr.copilot.` or `gen_ai.`).

**Identity group** — for correlation across systems:

| Key | Set on | Meaning |
|---|---|---|
| `openemr.copilot.request_type` | every span | `session` / `briefing` / `clarify` |
| `openemr.copilot.request_id` | root spans | per-request anchor |
| `openemr.copilot.workflow_session_id` | root spans | stable across briefing+clarify in same token |
| `openemr.copilot.trace_schema_version` | root spans | currently `1.0.0` |
| `openemr.copilot.turn_index` | root spans | `0` briefing / `1` clarify |
| `openemr.copilot.question_length` | clarify root | char count of doctor's question |

**LLM group** — provenance + cost:

| Key | Notes |
|---|---|
| `gen_ai.system` | always `openrouter` on `llm.complete` |
| `gen_ai.request.model` / `gen_ai.response.model` | model id |
| `gen_ai.usage.input_tokens` / `output_tokens` / `prompt_tokens` / `completion_tokens` / `total_tokens` | both old and new OTel semconv names |
| `openemr.copilot.estimated_cost_usd` | derived; `null` if unknown |
| `openemr.copilot.llm_called` | boolean — `false` on `cannot_answer` and cache hits |
| `openemr.copilot.usage_details` | inline string `"input=X,output=Y,total=Z"` for human readers |

**Decision group** — what the pipeline decided:

| Key | Meaning |
|---|---|
| `openemr.copilot.verification_status` | output of verifier |
| `openemr.copilot.flag_count` | number of `ClaimFlag`s found |
| `openemr.copilot.suggested_question_count` | number of patient questions surfaced |
| `openemr.copilot.used_fallback` | did we serve deterministic fallback |
| `openemr.copilot.cache_hit` | boolean |
| `openemr.copilot.cache_source_trace_id` | lineage when cached |
| `openemr.copilot.violation_count` | post-gen validator violations |
| `openemr.copilot.clinician_action_count` | actions extracted from violations |

**Score group** — duplicates score values onto spans for span-level filtering:

| Key | Notes |
|---|---|
| `openemr.copilot.confidence_score` | same value as `copilot_confidence` score |
| `openemr.copilot.confidence_label` | human label like `"Moderate confidence"` |
| `openemr.copilot.score_definition_version` | currently `"1.0.0"` |
| `openemr.copilot.score_source` | currently `"runtime_deterministic"` |

### 4.5 Trace events (point-in-time markers)

Events are emitted on root spans. Whitelisted in `ALLOWED_EVENT_NAMES` at `CoPilotService.php:50-61`.

| Event | When |
|---|---|
| `clinical_copilot.verification_blocked` | Verifier returned `cannot_answer` before LLM was called |
| `clinical_copilot.cache_lookup` / `cache_hit` / `cache_miss` / `cache_stale_schema` | Cache lifecycle |
| `clinical_copilot.fallback_used` | Validator forced fallback after LLM call |
| `clinical_copilot.validator_violation_detected` | Any post-gen violation count > 0 |
| `clinical_copilot.briefing_generated` / `clarify_generated` | Final terminal success |
| `clinical_copilot.clarify_fallback_without_llm` | Clarify took the `cannot_answer` early-exit path |

---

## 5. How to use Langfuse

### 5.1 Find a trace

A doctor reports a problem and gives you a fragment from the trust rail (e.g., `Trace: a3f9c1`).

1. Go to Langfuse Cloud → Traces tab.
2. Search by trace_id prefix. The fragment is the **first 12 chars** of the full 32-hex trace_id.
3. Alternatively: `kubectl logs` / Railway logs → grep the request_id → find the full trace_id in `trace_metadata.trace_id`.

### 5.2 Read a confidence score

Open the trace → **Scores** tab on the trace page.

You'll see all 6 score names. Read in this order:

1. **`copilot_used_fallback`** — was this the deterministic safe path? (1 = yes, the LLM did NOT directly answer)
2. **`copilot_verification_status`** — was the chart evidence sufficient? (`cannot_answer` is the worst)
3. **`copilot_helpfulness_band`** — single-glance verdict (`high_actionable` is best)
4. **`copilot_confidence`** — raw 5–99 number (drill-in only when bands are ambiguous)

**Confidence band boundaries** (defined in `CoPilotService.php:822-829`):

| Range | Label |
|---|---|
| ≥ 85 | High confidence |
| 70–84 | Moderate confidence |
| 50–69 | Guarded |
| < 50 | Low / cannot answer |

### 5.3 Filter Langfuse to find problem cases

These queries are useful operationally:

| Goal | Filter |
|---|---|
| Find every fallback in the last 24h | `copilot_used_fallback = 1` AND time range |
| Find every `cannot_answer` | `copilot_verification_status = "cannot_answer"` |
| Find low-quality answers that didn't fall back | `copilot_used_fallback = 0` AND `copilot_confidence < 60` |
| Find specific request ID | metadata `openemr.copilot.request_id = "..."` |
| Group multi-turn from one doctor visit | metadata `openemr.copilot.workflow_session_id = "..."` |

⚠️ **Today, doctor visits are NOT grouped into Langfuse Sessions** — each briefing/clarify is its own trace. To see all turns of one visit you must filter by `workflow_session_id`. Section 7 explains the fix.

### 5.4 Cost analysis

Per trace: `openemr.copilot.estimated_cost_usd` attribute on the root span.

To aggregate, use Langfuse's built-in cost view (Traces → Cost). For now, since `workflow_session_id` is not Langfuse's `sessionId`, per-visit cost requires a custom query. After §7 fixes are shipped, Langfuse's session view aggregates this automatically.

### 5.5 Recommended day-to-day workflow

| Frequency | What to check |
|---|---|
| Daily | Fallback rate, error count, p95 latency on `clinical_copilot.briefing` |
| Per deploy | Run `scripts/doctor_value_eval.py` golden cohort; compare scores to last run |
| Per incident | Trace ID from user → trace page → Scores tab → events tab |
| Weekly | Trend: are confidence scores drifting? are `cannot_answer` rates growing? |

---

## 6. The closed-loop story (current state)

A "closed loop" means: AI produces output → doctor judges it → judgment is stored and used to improve future output.

**What the loop looks like today:**

```
   ┌──────────────────────────────────────┐
   │  Co-Pilot generates briefing/answer  │
   └─────────────┬────────────────────────┘
                 │
                 ▼
   ┌──────────────────────────────────────┐
   │  System judges itself                │
   │  (verifier + validator → 6 scores)   │
   └─────────────┬────────────────────────┘
                 │
                 ▼
   ┌──────────────────────────────────────┐
   │  Doctor reads output                 │
   │  (and... does what? we don't know)   │
   └──────────────────────────────────────┘
                 ▲
                 │
              [GAP — no feedback collected]
                 │
                 ▼
   ┌──────────────────────────────────────┐
   │  We tune prompts / rules             │
   │  (based on system self-judgment only)│
   └──────────────────────────────────────┘
```

**Five missing instrumentation points** that turn this into a real closed loop:

1. **Doctor thumbs-up/down on clarify answers** — single highest-value signal we don't have. Would emit a `copilot_clarify_doctor_rating` Langfuse score linked by trace_id.
2. **`question_source` attribute** on clarify spans — distinguishes `typed | preset_chip | verifier_suggested` so we can measure which entry-points produce useful answers.
3. **Click tracking on verifier-suggested questions** — connects "verifier flagged a gap" → "doctor asked about it." Currently the patient-questions card is a static `<ul>` with no click handler.
4. **Session recording persistence** — captures what was actually said in the visit so post-hoc we can ask "did the AI's pre-visit briefing predict the visit's reality?" Currently zero backend persistence.
5. **Per-action accept/reject/flag buttons** on the clinician-actions card — converts `copilot_doctor_actionability` from estimated to measured.

These five are the focus of the Tier 2 implementation plan (see `docs/TaskQueue.md` once written).

---

## 7. Langfuse Sessions — why and how

**What a Langfuse Session is:** a first-class platform feature that groups multiple traces under one timeline view. You set the attribute `langfuse.session.id` on a span, and Langfuse automatically aggregates all traces with that ID into a session page with cost rollups, score rollups, and a session timeline.

Reference: https://langfuse.com/docs/observability/features/sessions

**What we have:** `openemr.copilot.workflow_session_id`, computed correctly as `sha256(token | userId | pid)`, stable across the briefing+clarify of one visit.

**What's missing:** Langfuse doesn't recognize our custom key. It needs the literal key `langfuse.session.id` (or the exact alias `session.id`).

### 7.1 The integration (small)

Three changes:

1. **Extend the allowlist** at `src/ClinicalCoPilot/Service/CoPilotService.php:1062` to also accept `langfuse.*` (or specifically `langfuse.session.id` + `langfuse.user.id`).

2. **Set the attribute on root spans** (`briefing`, `clarify`) — add `'langfuse.session.id' => $workflowSessionId` to the attribute map at `CoPilotService.php:414-419` (briefing) and `:671-678` (clarify).

3. **(Optional)** Set `langfuse.user.id` to a pseudonym `sha256(userId . salt)` — enables Langfuse Users view (cost-by-user, traces-by-user) without sending raw OpenEMR user IDs.

### 7.2 What integrating Sessions buys us

- **Session replay view** — full briefing → clarify → clarify timeline for one patient visit in one Langfuse page (no manual filter required)
- **Session-level scores** — attach a post-visit score (e.g., "doctor accepted N of M actions") to the session itself, not to one trace
- **Session-level cost aggregation** — per-visit Co-Pilot cost without writing custom queries
- **Public share links** — share a session for case review or teaching
- **Annotation queues** — assign full sessions (not individual traces) to human reviewers

### 7.3 Gotchas

- **HIPAA tier is hard prerequisite.** A stable session ID across a real visit becomes a durable handle to the visit. Even though the ID is a hash, sessions accumulate cost/score/replay data. Combined with internal logs that map `workflowSessionId → pid`, the Langfuse session page becomes PHI-adjacent. **Only enable on `hipaa.cloud.langfuse.com`.**
- **Sessions never expire** in Langfuse. Our app-layer token expires (5 min) but the Langfuse session handle persists. This is fine for read-only analytics.
- **`sessionId` 200-char limit** — our 32-char hex is well within.
- **Child spans don't auto-inherit `sessionId`** without OTel Baggage; this is OK because Langfuse maps sessions from the root span only.

### 7.4 Recommendation: integrate now

Two-line code change + one allowlist change. Immediate UI value. Already on HIPAA tier in production. **No reason to defer.**

Defer the `langfuse.user.id` decision until we agree on the pseudonymization scheme.

---

## 8. Gaps and roadmap

This is a high-level map. The detailed checkbox list lives in `docs/TaskQueue.md`.

### Tier 1 — Safety + quick wins (this week)

| Gap | Effort | Reason |
|---|---|---|
| **PHI canary tests** for `isAllowedTelemetryKey()` | S | The single PHI guard is untested |
| **Langfuse Sessions wiring** | S | 2 lines + 1 allowlist entry |
| **Score idempotency keys** in `LangfuseScoreEmitter` | S | Currently retries duplicate scores |
| **LLM `finish_reason`** captured | S | Can't distinguish `stop` vs `length` truncation today |

### Tier 2 — Closed-loop MVP (next 1–2 weeks)

| Gap | Effort | Reason |
|---|---|---|
| **Doctor thumbs-up/down on clarify answers** + emit as Langfuse score | M | Single highest-value signal we don't have |
| **`question_source` attribute** on clarify | S | Funnel analysis of question entry-points |
| **Per-action Accept/Dismiss/Flag** on clinician-actions card + score emission | M | Converts `doctor_actionability` from estimated to measured |
| **CI golden eval + baseline + regression gate** | S-M | Locks in current A-rank, blocks silent regressions |
| **Emit eval scores to Langfuse** (separate score family `doctor_eval_*`) | S | Closes autoresearch loop: deploy → eval → score → trend |

### Tier 3 — Score governance + UX polish

| Gap | Effort |
|---|---|
| **Langfuse `ScoreConfig`** objects for all 6 score names | S |
| **Trust rail split** — clinical zone visible, operational metadata behind disclosure | S |
| **"N chart gaps found"** plain-language count in trust rail | S |
| **Make suggested-follow-up chip interactive** (currently a read-only paragraph) | S |
| **Published score taxonomy doc** (band boundaries, score families, what each means) | S |

### Tier 4 — Sessions persistence + long-term

| Gap | Effort |
|---|---|
| **Session recording persistence MVP** (`copilot_session` + `copilot_transcript_event` tables, `session_record_event` AJAX action) | L |
| **Insight review actions** as Langfuse scores | M |
| **Frontend lifecycle events** (panel_open, generate_clicked, render_complete, error_shown) | M |
| **Multi-turn clarify chaining** (`turn_index > 1`, `parent_request_id`) | S-M |
| **Langfuse alerts** (zero-observation, fallback spike, cost anomaly) | M |
| **Persist briefing across session expiry** | M |
| **Annotation queue** / human-review workflow | L |
| **Langfuse Datasets** integration for replayable golden cohort evals | L |
| **Prompt versioning** linked to Langfuse Prompt Management | M |

---

## 9. Configuration cheatsheet

Required env vars on the `openemr` container:

```env
COPILOT_LANGFUSE_ENABLED=1
LANGFUSE_HOST=https://hipaa.cloud.langfuse.com   # or us.cloud / cloud / self-host
LANGFUSE_PUBLIC_KEY=pk-lf-...
LANGFUSE_SECRET_KEY=sk-lf-...
COPILOT_OBSERVABILITY_SERVICE_NAME=openemr-clinical-copilot
COPILOT_OBSERVABILITY_ENVIRONMENT=production    # or staging / development
COPILOT_LANGFUSE_TIMEOUT_SECONDS=5
```

Optional tuning:

```env
LANGFUSE_OTEL_ENDPOINT=...                       # override host-derived OTLP URL
LANGFUSE_SCORES_ENDPOINT=.../api/public/scores   # override score URL
COPILOT_OTEL_BATCH_SCHEDULE_DELAY_MS=5000
COPILOT_OTEL_BATCH_MAX_QUEUE_SIZE=2048
COPILOT_OTEL_BATCH_MAX_EXPORT_BATCH_SIZE=512
COPILOT_OTEL_BATCH_EXPORT_TIMEOUT_MS=30000
```

**Posture matrix:**

| Posture | `LANGFUSE_HOST` | When |
|---|---|---|
| HIPAA Cloud | `https://hipaa.cloud.langfuse.com` | Real PHI, signed BAA |
| US Cloud | `https://us.cloud.langfuse.com` | Synthetic data only |
| EU Cloud | `https://cloud.langfuse.com` | Synthetic data only |
| Self-host | `http://langfuse-web:3000` | Air-gapped / no-cloud |

If `COPILOT_LANGFUSE_ENABLED` is unset/false, the factory returns a `NullObservabilityService` and emits no traces or scores. Fail-safe by default.

---

## 10. Troubleshooting / runbook

### Symptom: "I don't see my trace in Langfuse"

Check in order:

1. Is `COPILOT_LANGFUSE_ENABLED=1` on the container? (`echo $COPILOT_LANGFUSE_ENABLED`)
2. Are `LANGFUSE_PUBLIC_KEY` / `LANGFUSE_SECRET_KEY` set and matched to the host? (mismatched keys = silent 401)
3. Did the response carry a `trace_metadata.trace_id`? If `null`, observability is disabled.
4. PHP error log: any `Langfuse` warnings? `OtelPsrLogWriter` bridges OTel SDK errors there.
5. Is the trace empty (no child spans)? Phase 1 known issue — see §8 zero-observation alert task.

### Symptom: "Trace shows but scores don't"

1. Score emission requires a non-null `traceId`. If trace is `null`, scores aren't emitted.
2. `LangfuseScoreEmitter` POSTs to `/api/public/scores`. Look for HTTP failures in the log.
3. **Until idempotency keys ship**, retried requests create duplicate scores. If you see two `copilot_confidence` records on one trace, that's why.

### Symptom: "Confidence score doesn't match what I expected"

The score is computed deterministically, NOT by an LLM:

```
base = verification_status_base   (e.g., supported=92, partial=70, cannot_answer=15)
- (4 × flag_count, capped at 24)
- (18 if used_fallback)
- (3 × clinician_action_count, capped at 12)
= final, clamped to [5, 99]
```

Source: `src/ClinicalCoPilot/Service/CoPilotService.php:822-829` (band boundaries).

### Symptom: "Trace shell with no child spans" (zero-observation)

Known Phase 1 reliability issue. Until alerts ship: search Langfuse for traces where `flag_count` and `total_tokens` are both unset on the root span — those are shells. Re-running usually succeeds (OTel batch processor recovers).

### Symptom: "PHI in Langfuse"

This should be impossible due to the allowlist guard. If you see chart text, patient names, or note content:

1. **Stop** — set `COPILOT_LANGFUSE_ENABLED=0` immediately.
2. Open an incident per `docs/INCIDENT_RESPONSE.md`.
3. Check whether the allowlist guard at `CoPilotService.php:1004-1064` was bypassed by a refactor. Add a regression test that fails CI if any forbidden key prefix is allowed.
4. Purge affected traces via Langfuse API.

---

## 11. Appendix — file index

For new contributors, the canonical reads to understand the system end-to-end:

1. `src/ClinicalCoPilot/Service/CoPilotService.php` — the orchestrator; spans/scores/events are emitted here
2. `src/ClinicalCoPilot/Observability/OpenTelemetryObservabilityService.php` — how spans actually emit
3. `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php` — how scores actually POST
4. `src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php` — env-var → service wiring
5. `src/ClinicalCoPilot/Dto/BriefingResponse.php` and `ClarifyResponse.php` — the response contract
6. `templates/patient/copilot/panel.html.twig` — UI; trust rail rendering at the `_renderTraceMeta` JS function
7. `interface/patient_file/summary/clinical_copilot_ajax.php` — the HTTP boundary
8. `scripts/doctor_value_eval.py` — golden cohort eval runner
