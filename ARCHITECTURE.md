# Clinical Co-Pilot — Architecture

## Summary

This document defines the MVP architecture for the Clinical Co-Pilot described in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:1), using the constraints established in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:1).

The architecture is intentionally narrow:

- one physician,
- one open patient chart,
- briefing auto-generated on chart open (manual re-invoke available as fallback),
- same-session follow-up clarification (manual or automatic),
- rule-based in-visit auto-insight when a voice session is active,
- and human-in-the-loop post-visit chart updates after doctor review of AI proposals.

The architecture is not designed around general clinical question answering, population workflows, or autonomous write actions. Its job is to produce chart-grounded answers useful in the pre-visit window and during the visit, and to route AI-proposed chart updates through explicit doctor approval — without bypassing OpenEMR permissions, overstating data quality, or creating a new PHI logging problem.

## MVP Scope

### In scope

- Embedded launch from within the OpenEMR chart workflow for the currently open patient.
- Auto-generated pre-visit briefing on chart open; manual re-invoke as fallback.
- Same-session follow-up clarification about a flagged medication, allergy, encounter, or note-derived statement (manual or automatically triggered).
- In-visit auto-insight: rule-based lexical question detection in a live voice session automatically triggers the existing clarify pathway without additional physician input.
- In-visit voice scribe: persisted recording, STT transcription, AI-generated insight cards reviewed per-card by the doctor (Accept / Edit / Dismiss).
- Post-visit summary: after the session ends, the doctor triggers one LLM call that reads accepted insights + transcript + chart context and produces a structured set of proposed chart updates.
- Human-in-the-loop chart write-back: each proposal is reviewed individually (Accept / Edit / Reject) before `PostVisitChartWriter` writes to OpenEMR tables. Every approved write produces an encrypted audit row in `copilot_chart_audit` via `ChartWriteAuditService`.
- Read-only chart access for all pre-visit and in-visit flows; structured write-back only post-visit and only after explicit per-proposal doctor approval.
- Deterministic verification rules that downgrade incomplete evidence to uncertainty.

### Deferred

- Autonomous chart write-back without per-field approval — the architecture requires human sign-off on every proposed change before it touches the record.
- Schedule context pre-fetch before chart open.
- Multi-patient or batch workflows.
- External records, CCDA document reasoning, or HIE integration.
- Diagnostic suggestions, treatment recommendations, or autonomous clinical decision support.
- Voice-scribe encounter-form fill (Phase 2/3) — same transcript pipeline, but writing structured encounter fields (CC, HPI, ROS, vitals, plan); deferred pending the per-field authorization and evaluation surface that flow requires.

Schedule context pre-fetch remains a valid future extension from [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:241), but it is intentionally deferred from the committed MVP architecture. Supporting it now would add a second entry point, a second patient-context establishment path, and a broader authorization and evaluation surface before the core chart-open trust flow is stable.

## Architecture Drivers

The architecture is constrained by six facts already established in the repo:

1. The agent must operate as a user proxy, not an AI superuser. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:247)
2. Missing temporal fields in `lists.begdate` and `lists.enddate` make medication status uncertain by default. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:311)
3. Allergy details such as `lists.reaction` may be empty and must not be inferred. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:332)
4. Free-text encounter notes may be stale or copy-forward and must be date-qualified. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:346)
5. Existing OpenEMR logging defaults can retain PHI too aggressively, so agent observability must avoid prompt and payload capture. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:376), [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:446), [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:470)
6. Any external LLM path that receives PHI requires a signed BAA-governed deployment posture; without that, real-patient deployment must default to a local or self-hosted model path. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:441)

These are not implementation details. They are the reason the architecture centers on narrow scope, minimal data movement, deterministic verification, explicit uncertainty, and a model deployment posture that is conditional on PHI handling rules rather than assumed by default.

## Three Problems We're Solving

Every architectural decision traces to one of three real pain points that physicians using OpenEMR experience today. If a capability doesn't address one of these, it doesn't belong in the system.

### Problem 1 — The chart is split; the doctor has 90 seconds

Before entering the exam room, a physician needs to know: what changed since the last visit, what in the chart is uncertain, and what to ask the patient first. To answer that today, they open the Medications tab, the Allergies tab, the Encounters tab, and the Notes tab separately, then mentally combine them — in under two minutes, while the patient is already waiting.

**What we built:** a single pre-visit briefing that auto-generates when the chart opens and synthesizes across all chart sections into one ranked, uncertainty-aware answer. The physician doesn't navigate to multiple tabs. The question "what do I need to know right now?" is answered before they even click anything.

**Architecture consequence:** the briefing fires automatically on session establishment (not on a button press). The evidence assembler pulls all 12 slices at once; the verifier applies rules before the model runs; the output is ranked by urgency tier. Every step is code-determined, not model-determined — so a physician with a 90-second window gets the same evidence coverage every time, not whatever the model decided to emphasize.

### Problem 2 — OpenEMR's search and navigation require precision the workflow doesn't support

OpenEMR's patient search requires exact name formatting — a full-name search against a partial-name index fails silently or returns no results. During a visit, questions come up mid-conversation that require navigating away from the current view: switching to the lab tab, the med list, the allergy panel. Every navigation breaks eye contact with the patient.

**What we built:** the Co-Pilot never asks the doctor to search for a patient. It inherits the active `pid` from whichever chart is already open — there is no name input, no ambiguous match, no search failure. During the visit, auto-insight detects clinical questions spoken aloud and surfaces chart-grounded answers in the panel without any tab switch or typing. After the visit, one click generates a structured post-visit summary; each proposed chart update is reviewed in a single card-based UI rather than navigating to each individual chart section.

**Architecture consequence:** the session token is bound to `userId + pid` before any chart read. Name-based resolution is architecturally absent — not discouraged, absent. The AUDIT.md finding (§2.1) that names are not unique identifiers is the specific reason `pid` is the only patient identity the system accepts.

### Problem 3 — OpenEMR is fragile in ways that destroy physician trust

The existing system has well-documented reliability issues: screens freeze on insurance field entry, prescription errors throw cryptic validation failures, and the session cookie design makes the application vulnerable to session hijacking in ways that are difficult for clinicians to diagnose. When the tool fails during a patient visit, the physician either loses time debugging or falls back to memory — neither is acceptable.

**What we built:** the Co-Pilot is fail-safe at every layer. `LoggingSafetyGate` blocks boot rather than starting in an unsafe state. The post-generation validator catches unsafe LLM output before it reaches the doctor — the fallback path is a safe deterministic response, not a blank screen. If the LLM times out (45-second hard cap), the doctor gets a structured response. If the session token expires mid-visit, the panel shows a clear notice without freezing the recording. If Langfuse is unreachable, a `NullObservabilityService` is injected and everything continues silently. The most likely failure mode is "slightly degraded confidence score," not a crashed workflow.

**Architecture consequence:** every system boundary has a named failure mode and a defined safe default. The `LoggingSafetyGate` means a misconfigured logging setting doesn't silently expose PHI — it blocks the Co-Pilot and shows an admin-actionable error. The deterministic fallback means the doctor always gets a response; whether it came from the LLM or from the verifier directly is indicated by the trust rail badge.

## Why Not an Agentic Chatbot

The Co-Pilot is a multi-turn conversational system — but it is not an agentic chatbot with open-ended tool selection. That distinction is deliberate and has clinical safety consequences.

An agentic system lets the model decide which tools to call and in what order. That design is powerful for open-ended tasks. In a clinical context it creates three unacceptable risks:

**1. Non-deterministic evidence boundary.** If the model decides which chart sections to retrieve, it can skip the allergy lookup while answering a medication question, or skip the labs while answering a vitals question. The verifier must see the full picture before any synthesis — the model must not decide what evidence to collect. In our pipeline, the evidence assembler runs before the model is called, and the set of slices is fixed by code.

**2. Unauditable access patterns.** HIPAA requires that every PHI access be explainable after the fact. "The agent decided to look at this patient's labs" is not an explanation a compliance officer can review. Our pipeline commits to a specific, code-determined set of evidence reads before any model call, making every access pattern deterministic and auditable regardless of the model's behavior.

**3. Trust destruction from confident wrong answers.** A physician who receives one confident wrong answer — the wrong medication status, a dismissed allergy — stops trusting the system. An agentic loop can produce intermediate reasoning states that look plausible but aren't chart-grounded. Our verifier runs before the model; the validator runs after. The model cannot produce a response that contradicts the verifier's evidence without the validator catching it and routing to the safe fallback.

**What "multi-turn" means here.** The system does support multi-turn conversation — briefing followed by follow-up clarification questions. That capability exists because USERS.md identifies a specific need: "the physician may immediately ask 'why is that uncertain?' or 'which med are you talking about?'" Multi-turn is scoped to one patient, one session, and one evidence context. It is not open-ended Q&A. Every clarify call re-runs the full evidence assembly and verification pipeline against the same `pid` — the model cannot "remember" a previous turn in a way that bypasses the evidence layer.

**The rule:** every capability in the system must trace to a specific user problem in USERS.md. Multi-turn conversation traces to the clarification use case. Auto-insight traces to the mid-visit question detection use case. Post-visit proposals trace to the chart-update friction use case. If a proposed capability cannot point to a USERS.md use case, it does not belong in the system regardless of what is technically possible.

## Core Decisions

### 1. Embedded within the chart workflow

The MVP launches from within the OpenEMR chart workflow, not as a separate dashboard and not as a detached sidecar application. This keeps the physician in the same workflow moment defined in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:56), reduces context-establishment bugs, and makes patient identity pinning easier to reason about.

This does not require a specific front-end container to be chosen in this document. The key architectural rule is that the launch surface is bound to the active chart context managed by OpenEMR, not to an independently selected patient in a separate application shell.

### 2. OpenEMR owns auth and authorization

OpenEMR remains the system of record for identity, session, and authorization. The AI layer never grants access on its own, never performs independent permission evaluation, and never receives superuser-level direct database credentials.

Every request to the co-pilot backend must be tied to the logged-in OpenEMR user and the currently active patient context. If OpenEMR would deny the user access to a patient or chart section, the co-pilot must deny access too.

### 3. Data reads via OpenEMR's application layer

Patient reads are server-side within the OpenEMR trust boundary. All SQL is issued through OpenEMR's `QueryUtils` abstraction, which enforces the same connection and audit rules as the rest of the platform. Direct database credentials are never exposed to the AI layer.

> **MVP deviation from original FHIR-first intent:** The evidence assembler uses `QueryUtils` (raw SQL) rather than FHIR service interfaces. The FHIR service layer in the current OpenEMR schema does not cleanly expose the uncertainty-driving fields the verifier needs (e.g. `lists.begdate`, `lists.enddate`, `lists.reaction`). Switching to FHIR would require significant field-mapping work against a schema that was not fully initialized in this environment. The SQL path is tightly scoped to a single `pid`, read-only, and runs inside the same trust boundary as the rest of OpenEMR.

If lower-level access is added in future, it must remain encapsulated behind OpenEMR-owned server-side code rather than exposed to the model-facing layer.

The FHIR deviation is **time-boxed** and tracked in the FHIR Migration Plan section below — it is not a permanent architectural choice.

### 4. Verification is deterministic before it is generative

The model does not get to decide what counts as sufficient evidence. The verification layer does.

Before model generation, the backend computes a structured evidence bundle for the current patient and applies rule-based checks to determine:

- which claims are supported,
- which claims are uncertain,
- which claims require date qualification,
- and which patient questions should be suggested because the chart does not resolve the gap.

The LLM’s role is synthesis and phrasing, not evidence adjudication.

### 5. Single-agent, single-shot pipeline — not multi-agent or ReAct

The co-pilot is a deterministic pipeline, not a ReAct loop or multi-agent system. Each request follows a fixed sequence: validate → assemble → verify → synthesize → validate output → respond. There is no autonomous tool selection, no iterative planning, and no agent spawning additional agents.

This is a deliberate constraint. ReAct loops allow a model to decide which tools to call and in what order — useful for open-ended tasks, but unsafe in a clinical context where the evidence boundary and data sources must be fully determined by code, not inferred by the model. The single-shot pipeline keeps the model's role strictly bounded to phrasing.

### 6. LLM selection: Anthropic direct with local fallback option

The synthesis layer calls the Anthropic Messages API directly via `AnthropicClient`. The choice of model is controlled entirely by the `COPILOT_MODEL` environment variable — no code change required to swap models.

**Primary model (code default):** `claude-sonnet-4-6` — strong clinical reasoning, follows verification constraints well
**Local path:** set `COPILOT_LLM_BASE_URL` to any OpenAI-compatible endpoint (e.g., Ollama) — the same client interface runs against a local model; the Anthropic-specific client is swapped for the OpenRouter-compatible client

> **Migration note:** the codebase previously routed through OpenRouter. As of commit `db1ede54c`, the default path is Anthropic direct via `ANTHROPIC_API_KEY`. `OpenRouterClient` remains in the codebase for local/Ollama development paths and is selected when `COPILOT_LLM_BASE_URL` is set. For any real-PHI deployment, use Anthropic direct with a signed BAA — OpenRouter does not offer a BAA.

Key constraints on the model:
- Max output: 800 tokens (enforced by the API call, not by the model)
- Hard timeout: 45 seconds per request
- Temperature: 0.2 (low, for deterministic clinical phrasing)
- Structured output: not required — the model returns prose; the post-generation validator checks it with regex rules
- Context window: total input is typically under 3,000 tokens (evidence bundle + system prompt); well within any model's window

**Rationale for Anthropic direct over a routing layer:** a direct API integration eliminates an intermediary from the PHI egress path and makes the BAA chain simpler — Anthropic offers a BAA; OpenRouter does not. The model can still be swapped via `COPILOT_MODEL` without a code change, and local Ollama models remain available via `COPILOT_LLM_BASE_URL`.

### 7. Observability from day one, metadata only

The system records operational traces from the start, but only at metadata level. Observability exists to debug latency, tool failures, auth denials, and verifier behavior, not to store a second copy of the chart.

Allowed trace fields include:

- `user_id`
- `pid`
- request type
- endpoint called
- start and end timestamps
- latency
- verifier result and flag count
- input and output token counts
- model ID
- high-level status (`ok`, `partial`, `denied`, `error`)

> **Cost estimate:** `estimateCostUsd()` runs on every span and emits `openemr.copilot.estimated_cost_usd` as an OTel attribute. Returns 0.0 for `:free`-suffix models; returns `null` for paid models where per-token pricing is not yet wired. Token counts are always recorded.

**Observability backend:** Langfuse, with three deployment postures sharing one code path:

- **Langfuse Cloud (regular tier, `cloud.langfuse.com`)** — current demo posture. Synthetic data only; no BAA needed.
- **Langfuse Cloud HIPAA tier (`hipaa.cloud.langfuse.com`)** — production posture once a BAA is in place. Real PHI permitted; SOC 2 Type II + ISO 27001 + annual pen test included on Pro / Enterprise plans.
- **Self-hosted (compose file in `docker/development-easy/docker-compose.langfuse.yml`)** — documented alternative for air-gapped or no-cloud-allowed environments. Postgres + Clickhouse + Redis + MinIO + Langfuse web/worker.

Switching between postures is an env-var change (`LANGFUSE_HOST`, `LANGFUSE_PUBLIC_KEY`, `LANGFUSE_SECRET_KEY`, `LANGFUSE_OTEL_ENDPOINT`) plus, for the HIPAA tier, a signed BAA. The Co-Pilot's verifier, validator, prompt registry, and trace contract do not change. Tracing is controlled by `COPILOT_LANGFUSE_ENABLED`; when disabled, a `NullObservabilityService` is injected — the same trace calls in the code succeed silently with no network calls or side effects.

The trace must not persist:

- raw chart content
- raw prompts
- raw model outputs
- or full API / SQL payload bodies

### 8. Clinician-first panel UX (April 2026 update)

The co-pilot panel is now optimized for physician workflow speed rather than developer observability controls.

The chart-open flow is:

- open panel,
- auto-establish co-pilot session,
- auto-generate briefing,
- and render the result in sectioned clinical cards.

Design updates:

- briefing generation is automatically triggered once session creation succeeds (manual "Generate Briefing" remains as fallback),
- trace display controls are removed from the physician panel (trace metadata still exists server-side for operations),
- copy and regenerate footer controls are removed to reduce non-clinical UI noise,
- follow-up is guided by preset clinical prompt chips plus free-text input,
- session transcript remains visible during recording but no longer includes "Ask AI about this" shortcut injection,
- and the session recording path now requires an explicit clinician consent-confirmation popup before recording starts.

This preserves the same backend trust boundaries while reducing panel friction and accidental misuse.

## FHIR Strategy (DORMANT for hackathon, infrastructure ready for v2)

> **Status:** the FHIR adapter, hybrid orchestrator, and SMART-on-FHIR
> outbound client are all implemented behind feature flags. The default
> production posture for the hackathon demo is `COPILOT_EVIDENCE_SOURCE=sql`
> (the only adapter exercised end-to-end). FHIR/Hybrid land off-by-default.
> See `docs/COPILOT_FHIR_CAPABILITY_MATRIX.md` for the canonical "what we
> promise" / "what we don't" boundary.

What is built and dormant:

- `EvidenceSourceInterface` (Phase 1) plus `EvidenceSourceFactory` selection by `COPILOT_EVIDENCE_SOURCE` env var (`sql | fhir | hybrid`, with safe fallback-with-warning on unknown).
- `FhirEvidenceSource` (Track 2) — Patient, Condition, AllergyIntolerance, Observation (laboratory) read mappers + lossy-field registry.
- `HybridEvidenceSource` (Track 5) — FHIR for the 4 supported resources, SQL carve-out for clinical reminders (the rule engine has no FHIR equivalent).
- `SmartFhirClient` (Track 3) — outbound SMART-on-FHIR client; sandbox-first against SMART Health IT; full OAuth + JWKS-verified id_token (S3).
- `KnownLossyFields` registry — explicit acknowledgement of where SQL→FHIR is not bijective (e.g., 8 OpenEMR allergy severity values collapse to 3 FHIR criticality codes).
- `DualAdapterParityTest` — integration test that pins parity on registered fields, with lossy fields explicitly excluded.

What stays SQL by design:

- All chart writes (`PostVisitChartWriter`). The four resources Co-Pilot writes (Condition, AllergyIntolerance, MedicationRequest, Observation) all have empty `insertOpenEMRRecord()` stubs in upstream OpenEMR's `FhirServiceBaseEmptyTrait`.
- Clinical reminders. OpenEMR's rule engine has no FHIR mapping; reminders are sourced locally regardless of the evidence-source flag.
- Encounter notes / SOAP. Migration to `DocumentReference` is high drift risk and not USCDI-core priority for v1.

## FHIR Migration Plan

The MVP deliberately uses raw SQL via `QueryUtils` because the OpenEMR FHIR
layer does not expose the uncertainty-driving fields the verifier requires
(`lists.begdate`, `lists.enddate`, `lists.reaction`). This deviation is
time-boxed and tracked, not permanent.

### Triggers to start migration

- OpenEMR FHIR layer surfaces the three uncertainty fields via standard
  extensions, **or**
- Acquisition due-diligence requires standards-based interop, **or**
- A second clinical site asks for FHIR-based integration.

### Phased plan

| Phase | Work | Effort | Owner |
|---|---|---|---|
| 1 | Field-mapping audit: every evidence field used today vs. FHIR equivalent | 1 week | Backend lead |
| 2 | Add OpenEMR FHIR extensions for `begdate`, `enddate`, `reaction` | 2 weeks | Backend lead + upstream coordination |
| 3 | Implement `EvidenceAssembler`-via-FHIR behind a `COPILOT_EVIDENCE_BACKEND=fhir\|sql` feature flag; run both backends in parallel and diff outputs for 30 days | 2 weeks | Backend lead |
| 4 | Cutover: flip default to FHIR; remove SQL backend after 60 days clean | 1 week | Backend lead |

### Rollback

Feature-flag flip; SQL backend retained for one full release cycle after
cutover.

### Why this is documented now

The architecture's defensibility depends on naming this deviation
explicitly and committing to a path back to the standard. The verifier and
post-generation validator are backend-agnostic, so migration changes the
data layer without changing safety properties.

## API Surface

All co-pilot actions are handled by a single AJAX endpoint (`clinical_copilot_ajax.php`) using OpenEMR session credentials rather than REST bearer tokens, with a `POST` field `action` routing to the correct handler. The endpoint is gated on a valid OpenEMR session before the `action` switch is reached.

| Action | Flow | Purpose |
|--------|------|---------|
| `session` | All | Issue a short-lived HMAC-signed co-pilot token bound to `userId + pid`. TTL: 900s default (configurable via `COPILOT_SESSION_TTL_SECONDS`). |
| `briefing` | Pre-visit | Generate or return a cached pre-visit briefing. Requires valid token. |
| `briefing_stream` | Pre-visit | Streaming variant of briefing — same pipeline, SSE output. |
| `clarify` | In-visit | Answer a same-session follow-up question. Requires valid token + same `pid`. |
| `session_record_start` | Voice scribe | Start a persisted voice session; returns `session_id` + feature flags. |
| `session_record_event` | Voice scribe | Append a transcript chunk or insight payload to `copilot_transcript_event`. Also computes transcript quality delta when `event_type = transcript_correction`. |
| `session_record_close` | Voice scribe | Close the session; emits session-level review counters to Langfuse. |
| `summarize_visit` | Post-visit | Fetch accepted insights for the session, call `PostVisitSummaryAgent`, return a `ProposalSet` of structured chart-update proposals. |
| `proposal_review` | Post-visit | Record doctor's Accept / Edit / Reject decision for one proposal into `copilot_proposal_review`; emit `copilot_proposal_outcome` and `copilot_proposal_edit_distance` Langfuse scores. |
| `record_action_edit` | Closed-loop | Persist one doctor edit-delta into `copilot_doctor_edits` via `DoctorEditService`; emit `copilot_doctor_edit_outcome` + `copilot_doctor_edit_distance` Langfuse scores. |
| `langfuse_health` | Ops | Lightweight health-check; confirms Langfuse credentials are reachable. |

## Pipeline overview (May 2026)

The end-to-end pipeline now runs through these layers per request, in order:

1. **Auth + session bind** — REST/AJAX gate; HMAC co-pilot token bound to `userId + pid`.
2. **Evidence assembly** — 12 evidence slices fetched via `EvidenceSourceInterface` (default SQL adapter; FHIR/Hybrid adapters dormant behind `COPILOT_EVIDENCE_SOURCE` flag).
3. **Token-budget allocator** — `TokenBudgetAllocator` runs the registered slices (`SliceRegistry`) through 9 per-slice compressors against a configurable target. Critical slices (medications, problems, allergies) are non-droppable; Normal slices drop first under pressure. Allocator is wired into both briefing and clarify paths.
4. **Verification layer** — deterministic rules (see §Verification Rules) emit `ClaimFlag` objects with one of three urgency tiers (`critical | urgent | standard`).
5. **LLM synthesis** — only the verified, budgeted bundle reaches the model; system prompt is static and version-stamped (`PromptRegistry::VERSION`).
6. **JSON-schema briefing output (S12, feature-flagged)** — under `COPILOT_BRIEFING_JSON_SCHEMA_ENABLED`, `BriefingResponse.structured` carries a 3-section payload (`today`, `attention`, `key_context`) with per-item `tier`, `source_flag_kind`, and `source_record_id`. Free-prose path remains the source of truth for backward compatibility.
7. **Post-generation validator** — 13 rules; violations route to deterministic fallback or surface `clinicianActions`.
8. **Color tiers (S11)** — `ClaimFlagKind::tier()` drives panel color (red / amber / blue-teal) and ordering for both patient questions and clinician actions. The wire boundary is the JSON tier string consumed by panel JS.
9. **Edit-delta capture (S2/S7)** — when a clinician accepts/edits/discards any AI-drafted item, `DoctorEditService` persists encrypted ai_draft + doctor_final into `copilot_doctor_edits` and emits two Langfuse scores (see §Closed-Loop Feedback).
10. **Trace emission** — metadata-only OTel span + Langfuse trace with stamped `prompt_version`, `model_id`, `trace_schema_version`.

This ordering is fixed by code, not chosen by the model; the model never sees raw chart data and never decides what counts as evidence.

## Logical Components

The MVP architecture has six logical components.

### 1. Embedded chart UI

This is the physician-facing entry point inside OpenEMR. Its responsibilities are:

- launch the co-pilot for the currently open chart,
- send the active patient context and request type to the backend,
- render the briefing or follow-up answer,
- accept physician follow-up questions via typed text or browser-native voice dictation,
- and reset or invalidate the session if the user changes patients.

Voice input is provided through the Web Speech API (Chrome/Edge). This is a browser-side feature only: audio is transcribed locally by the browser runtime before any text reaches the backend. The physician clicks a **Start Session** button to begin recording; a live timer and scrolling transcript appear in the panel. The Start Session button and transcript area are hidden in browsers that do not support the API so the fallback experience is identical to the text-only path.

**Auto-insight (in-visit):** while a voice session is active, each finalized speech segment is tested by a client-side rule-based question detector. The detector applies three interrogative-marker checks — trailing `?`, question-word prefix (`what`, `where`, `why`, `how`, `is`, `are`, etc.), and inverted subject-auxiliary order (`Is she still on…`) — to classify the segment as a question using lexical heuristics (shallow NLP pattern matching). If a question is detected and no clarify call is already in flight, the panel automatically fires the existing `clarify` endpoint with the detected question. The answer appears in the clarify log with an "Auto-Insight" badge distinguishing it from manually submitted questions. A checkbox toggle lets the physician disable auto-insight without stopping the session.

The UI is thin. It must not contain medical reasoning, permission logic, or direct data fetching from arbitrary clinical tables. Voice dictation is input composition only — it fills the clarification textarea and does not bypass any backend validation or authorization step.

### 2. OpenEMR context and access adapter

This layer sits inside the OpenEMR trust boundary and is responsible for:

- binding requests to the logged-in user session,
- confirming the active patient context,
- enforcing existing access semantics,
- calling service-layer / FHIR interfaces,
- and, if necessary, calling tightly scoped helper endpoints for missing uncertainty fields.

This component is the guardrail that prevents the AI backend from becoming an alternate, less safe access path into the chart.

### 3. Evidence assembler

This component gathers the minimal structured data needed for the MVP workflow.
The current build pulls **12 evidence slices**, registered in
`SliceRegistry` with default token shares that sum to 1.0 and three priority
tiers (Critical, High, Normal):

| Slice | Tier | Source |
|---|---|---|
| `medications` | Critical | `lists` (`type = 'medication'`) |
| `problems` | Critical | `lists` (`type = 'medical_problem'`) |
| `allergies` | Critical | `lists` (`type = 'allergy'`) |
| `labs` | High | `procedure_result` joined to `procedure_report` / `procedure_order` |
| `vitals` | High | `form_vitals` joined to `forms` |
| `reminders` | High | OpenEMR rule engine via `test_rules_clinic()` |
| `social_history` | High | structured social-history columns (Phase 1, S9) |
| `notes` | Normal | `form_soap` and free-text encounter notes (date-qualified) |
| `encounters` | Normal | `form_encounter` (up to 5 most recent) |
| `procedures` | Normal | structured procedure orders (Phase 1, S9) |
| `immunizations` | Normal | immunization records (Phase 1, S9) |
| `family_history` | Normal | structured family-history columns (Phase 1, S9) |

Patient demographics for the current chart are resolved alongside slice
fetch. `EvidenceBundle` carries `patientAgeYears` (integer, nullable) and
`patientSex` (string, nullable) derived from `patient_data`. These are
included in the chart data block sent to the model and drive an
age-appropriateness constraint in the system prompt (v1.6.0): the model
is instructed to adjust clinical language and screening-reminder framing
to the patient's age and sex rather than applying generic population
defaults. Output is an immutable `EvidenceBundle` keyed to one `pid`, with a
plain-array `assemble()` accessor for tests and lightweight consumers.

The evidence layer has been generalized through `EvidenceSourceInterface`
(SQL adapter, FHIR adapter, Hybrid adapter) selected by
`COPILOT_EVIDENCE_SOURCE`. The SQL adapter is the default and the only
adapter exercised in the current build; FHIR/Hybrid are infrastructure-ready
and dormant (see §FHIR Strategy below).

### 3a. Token budget allocator

`TokenBudgetAllocator` (`src/ClinicalCoPilot/Evidence/Budget/`) sits
between assembly and verification. It runs each registered slice through a
slice-specific compressor (9 compressors live today: Allergy,
FamilyHistory, Immunization, Labs, Medication, Notes, Problem, Vitals, Null
passthrough) and produces a `BudgetedEvidenceBundle` plus a `BudgetReport`.

Hard invariants enforced by `TokenBudgetAllocatorEvalTest` against the
`MultiComorbidGeriatricFixture` at four budget tiers (8000 / 4000 / 2000 /
1000):

- Severe allergies (`Penicillin`, `Sulfa drugs`) are retained at every tier.
- High-risk medications (warfarin, insulin, oxycodone) are retained at every tier.
- Active problem count ≥ 12 (no silent drop).
- `consumed <= budget` after compression.
- `heuristicVersion === TokenCounter::VERSION` (stamped onto the report so
  Langfuse traces know which counter the budget was scored against).

The allocator is wired into both the briefing and clarify paths.

### 3b. Briefing cache

A `BriefingCache` layer sits between the service and the evidence assembler. Briefings are keyed by `SHA-256(evidenceBundle) + promptVersion`. On a re-request where the evidence hash matches a cached entry (i.e., nothing in the chart changed), the cached briefing is returned without re-running the LLM. TTL is 3600 seconds for full evidence, 900 seconds for thin evidence. Clarify calls are never cached — each clarify re-assembles evidence fresh to ensure answers reflect the latest chart state.

### 4. Verification layer

This component applies deterministic rules to the evidence object before any LLM synthesis happens.

Examples:

- If `begdate` and `enddate` are null, medication status becomes `unknown`, not `active`.
- If `reaction` is empty, the allergy becomes `reaction_not_documented`, not a guessed reaction.
- If a claim depends on note text, the note date must be attached to the claim and the claim must be phrased as dated context, not current fact.
- If no prior visible encounter exists, “what changed since last visit” must degrade to “comparison limited in this environment.”
- If evidence is missing or too thin, the output must include uncertainty plus a suggested patient question.

This layer determines whether the final response is `supported`, `supported_with_uncertainty`, `partial`, or `cannot_answer`.

### 5. LLM synthesis layer

The LLM receives only the verified evidence bundle and the narrow task instruction for the current workflow step:

- create a short pre-visit briefing, or
- answer one clarification question about a flagged chart item.

It does not get broad autonomy, open-ended retrieval powers, or authority to manufacture missing clinical facts. The system prompt for this layer should be explicitly chart-grounded and should instruct the model to preserve uncertainty language generated by the verifier.

## Runtime Topology and Trust Boundaries

The logical component model above maps to three runtime zones.

### 1. Browser zone

The embedded chart UI runs in the physician's browser inside the OpenEMR chart workflow.

This zone may:

- launch the co-pilot,
- display responses,
- hold a short-lived co-pilot interaction state,
- and observe chart-context changes exposed by the OpenEMR shell.

This zone must not:

- send raw OpenEMR session IDs to the AI backend,
- perform direct clinical-table reads,
- or perform its own permission evaluation.

### 2. OpenEMR trust boundary

The OpenEMR context and access adapter, helper endpoints, evidence assembler, and verification layer run server-side inside the OpenEMR trust boundary.

This zone is responsible for:

- validating the logged-in session server-side,
- binding the request to `user_id` and `pid`,
- enforcing OpenEMR access semantics,
- reading chart data,
- constructing the minimal evidence bundle,
- checking logging-safety preconditions,
- and validating model output before it is shown.

For MVP, this is the zone that owns all patient-context truth.

### 3. Model zone

The LLM synthesis layer may run as:

- a local or self-hosted model inside the same deployment boundary, or
- an external hosted model path governed by BAA constraints.

This zone must receive only the verified evidence bundle and narrow task instruction for the current workflow step. It must not receive raw session credentials or unrestricted chart access.

### Session validation mechanism

The browser must not forward a reusable OpenEMR session credential to the model-facing backend. Because OpenEMR's clinical session cookie is intentionally JavaScript-readable, the architecture requires session validation to happen through an OpenEMR-owned server-side mechanism rather than by trusting a client-forwarded session identifier. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:141)

The implemented mechanism is:

- the embedded UI sends the `pid` and the current OpenEMR REST bearer token to `POST /api/copilot/session`,
- the OpenEMR auth layer validates the REST session before the controller runs,
- the controller calls `CoPilotSessionManager::issue(userId, pid)`, which computes `HMAC-SHA256(userId:pid:expiresAt, COPILOT_SESSION_KEY)` and returns `hmac.base64(payload)` as the co-pilot token,
- the token is stored in browser memory (not in a cookie), valid for 15 minutes (900s, default; configurable via `COPILOT_SESSION_TTL_SECONDS` env var, valid range 60–7200s),
- every subsequent `/briefing` and `/clarify` request presents the token alongside the `pid`,
- and `CoPilotSessionManager::validate()` re-checks the HMAC, expiry, and that the token's bound `pid` matches the request's `pid` before any chart read.

The raw OpenEMR session identifier (`PHPSESSID`) is never forwarded to the co-pilot endpoints.

### Evidence bundle definition

The evidence bundle is the minimal verified payload that leaves the OpenEMR adapter layer for model synthesis.

By default, it should exclude direct patient identifiers such as:

- full patient name,
- date of birth,
- MRN,
- SSN,
- address,
- phone number,
- and any other identifier not required for the phrasing task.

The bundle may retain `pid` and internal evidence references inside the OpenEMR trust boundary, but the model-facing payload should be patient-neutral by default and should contain only the clinical facts and uncertainty markers needed to generate the current briefing or clarification response.

### Startup and launch safety assertions

Before the co-pilot is made available in an environment, `LoggingSafetyGate::check()` runs at controller construction time. It inspects the live OpenEMR global configuration and blocks the co-pilot from booting if the current logging posture would record agent-read payloads unsafely. If it finds a violation, the controller sets a `bootError` and all endpoints return a 503 with an admin-actionable message — the co-pilot never serves a request in a known-unsafe posture.

The gate checks exactly two things: SQL SELECT query audit logging (`audit_events_query` — if enabled, all evidence-assembly queries are written verbatim to the audit log) and full API payload logging (`api_log_option = 2` — if enabled, the evidence bundle and LLM responses would be captured in the API log). Both are PHI exposure risks; either one blocks boot.

> **Railway / Docker deployment:** `copilot-start.sh` proactively sets both globals to safe values (`audit_events_query = 0`, `api_log_option = 1`) on every boot, immediately after post-install. OpenEMR's shipped defaults are unsafe (`audit_events_query = 1`, `api_log_option = 2`); without this override the gate would block the Co-Pilot on every fresh deploy.

Credential presence (`COPILOT_SESSION_KEY`, `ANTHROPIC_API_KEY`) is checked separately in the controller constructor before the gate runs — a missing key causes an immediate `bootError` with a distinct admin message.

## Test Strategy

The test suite has two layers, both runnable without a database or Docker.

**Isolated unit tests** (`tests/Tests/Isolated/ClinicalCoPilot/`) cover individual classes — `VerificationLayer`, `PostGenerationValidator`, `EvidenceBundle`, and `BriefingCache` — with direct constructor injection and no network calls.

**Product-level evals** (`tests/Tests/Isolated/ClinicalCoPilot/ProductLevelEvalTest.php`) exercise the full evidence → verification → LLM → post-validation pipeline with fixture data. They test four dimensions: source grounding (no hallucinated facts), uncertainty preservation (null-date medications must not appear active), out-of-scope guard (no diagnoses or treatment plans), and pipeline integrity (mock LLM, cache hit/miss, fallback path, PII exclusion from chart block).

Tests tagged `#[Group('live')]` make real LLM calls via the Anthropic API and are excluded from CI unless `ANTHROPIC_API_KEY` is set in the environment.

```bash
# Run all isolated tests (no Docker required)
composer phpunit-isolated

# Run live evals against the real LLM
composer phpunit -- --group live
```

## Request Flows

### Flow A: chart-open pre-visit briefing

1. The physician opens a patient chart in OpenEMR.
2. The physician manually invokes the co-pilot from within the chart workflow.
3. The embedded UI sends the request with the current chart context.
4. The OpenEMR adapter validates session, user, and patient context.
5. The evidence assembler fetches the minimal chart data for that `pid`.
6. The verification layer evaluates evidence quality and builds a structured briefing input.
7. The LLM turns the verified input into a short briefing.
8. A post-generation validator checks the output against verifier state.
9. The UI displays the briefing only if the output passes validation; otherwise the system regenerates or falls back to a safer deterministic rendering path.
10. The trace records metadata only.

### Flow B: same-session clarification (manual)

1. The physician asks a follow-up question about a flagged chart item.
2. The UI sends the question in the context of the same bound patient session.
3. The backend verifies that the patient context still matches the active chart.
4. The evidence assembler retrieves the minimal supporting fields for the specific question.
5. The verification layer determines whether the answer is supported, partial, or unavailable.
6. The LLM returns a direct chart-grounded answer with explicit missing-data language when required.
7. A post-generation validator checks the answer against verifier state and active patient context.
8. The UI displays the answer or, if context no longer matches, invalidates the thread and requires re-entry from the current chart.

### Flow C: in-visit auto-insight (rule-based, voice-triggered)

1. The physician starts a voice session from within the co-pilot panel (manually, while in the room with the patient).
2. The Web Speech API transcribes speech in the browser in real time; no audio leaves the browser runtime.
3. Each finalized speech segment is passed to the client-side question detector.
4. The detector applies three lexical heuristic checks (interrogative marker prefix, trailing `?`, inverted subject-auxiliary pattern). If the segment passes any check and is at least 8 characters, it is classified as a question.
5. If a question is detected, no auto-insight call is already in flight, and the physician has not disabled auto-insight, the UI fires a `clarify` request to the existing endpoint — identical to Flow B from step 2 onward.
6. The answer is appended to the clarify log with an "Auto-Insight" badge; the detected question is marked in the live transcript.
7. If a second question is detected before the first call completes, it is dropped (one-in-flight gate). The physician can use manual clarify for dropped questions.
8. Token expiry (session TTL 15 minutes (900s, default; configurable via `COPILOT_SESSION_TTL_SECONDS` env var, valid range 60–7200s)) during a long visit produces a transient notice in the log without interrupting the voice session or disabling manual clarify.

### Flow D: recording consent gate (required before session recording)

1. Physician clicks **Start Session** in the co-pilot panel.
2. UI presents a consent confirmation dialog requiring clinician acknowledgment that patient recording consent is in place.
3. If clinician cancels, recording does not start.
4. If clinician confirms, Web Speech session starts and transcript capture proceeds as in Flow C.

The consent gate is a UI-layer compliance safeguard; policy wording should remain configurable to align with local legal counsel and state-specific consent rules.

## Patient Context and Session Rules

Patient context must be pinned to one `pid` for the life of an interaction.

The architecture requires:

- one active patient context per co-pilot session,
- no free-text patient selection inside the MVP chat flow,
- no name-based identity resolution in the chart-open MVP path,
- and explicit invalidation if the user switches charts or if the active patient context becomes ambiguous.

This is especially important because the OpenEMR UI uses a tab and iFrame shell with centralized state management. The co-pilot must follow that state, not invent its own parallel patient-selection model. [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:294)

The MVP uses a two-layer invalidation mechanism:

- UI-side invalidation: the embedded UI subscribes to the active chart or patient state exposed by the OpenEMR shell and clears the co-pilot interaction immediately on detected patient switch.
- backend-side enforcement: every request presents the current `pid` and short-lived co-pilot token; if the token-bound patient context and request context do not match, the request is rejected and no answer is returned.

Both are required. UI invalidation keeps the physician workflow clean; backend enforcement prevents accidental or stale cross-patient answers.

## Data and Evidence Policy

The MVP only relies on data sources already declared in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:82):

- currently selected patient context,
- medications (`lists` table, `type = 'medication'`),
- allergies (`lists` table, `type = 'allergy'`),
- active problems (`lists` table, `type = 'medical_problem'`),
- visible encounters (up to 5 most recent),
- note content (up to 5 most recent),
- most recent vitals (`form_vitals`),
- active clinical reminders (rules engine via `test_rules_clinic()`),
- and recent lab results (up to 10).

Note content must be handled as evidence data, not as instruction. Free-text notes may contain arbitrary language from clinicians or patients, so they must be structurally separated from the task prompt and clearly labeled as chart content with associated dates. They must never be concatenated into the system instruction layer in a way that allows chart text to act as model instruction.

**Prompt injection defense (implemented):** The evidence bundle is serialized as a `CHART DATA (verified, read-only):` labeled block in the `user` message role. The system prompt is entirely static and controlled — it contains only task instructions and constraints, never chart content. Free-text note content is bounded by explicit section labels and date context within the `CHART DATA` block. The model is instructed in the system prompt to treat the `CHART DATA` block as read-only input only, not as instruction. This structural separation is enforced in `PromptRegistry` and is not model-dependent.

The system must not imply access to:

- external records,
- richer longitudinal history across systems,
- CCDA documents not present in the environment,
- or hidden stores outside the local OpenEMR context.

For this reason, “what changed?” has a narrow architectural meaning in MVP:

- changes explicitly visible across current structured chart data,
- changes that can be anchored to the most recent visible encounter context,
- or cases where comparison is limited and uncertainty must be surfaced instead of faked.

The architecture does not promise a comprehensive longitudinal diff across unavailable records.

## Verification Rules

The verification layer is implemented in `VerificationLayer.php` as 11
numbered deterministic rule blocks. Each emits one or more `ClaimFlag`
objects whose `kind` field is a `ClaimFlagKind` enum case mapped to one of
three urgency tiers via `ClaimFlagKind::tier()`.

### Field completeness rules (rule 1)

- **`MissingTemporalData`** (standard tier) — medication has both `begdate` and `enddate` null. Status becomes "unknown," not "active."
- **`MissingReactionDetail`** (urgent tier) — allergy has both `reaction` and `reaction_title` null. Reaction is not inferred.

### Temporal qualification rules (rule 2)

- **`NoteSourcedClaim`** (standard tier) — every note-derived claim is tagged with the note date so the LLM cannot restate stale text as current fact. The validator side is `UndatedNoteAssertion` (declared in `ViolationKind`; not yet wired to a rule — tracked in EVAL_INVENTORY gaps).

### Source grounding rules (rule 3)

- **`NoEncounterBaseline`** (standard tier) — no prior visible encounter exists. Comparison language ("since last visit") is blocked downstream.

### Context integrity rules (rule 0 / 5)

- **`PatientContextLost`** (critical tier) — token-bound `pid` does not match request `pid`, or session has been invalidated. Status becomes `cannot_answer`; no LLM call is made.

### Freshness rules (rule 6)

- **`StaleEvidence`** (standard tier) — last vitals older than 365 days. Surfaces a "can we take a fresh set today?" patient question.

### Critical-value rules — vitals (rule 7, S10)

- **`CriticalVitalSign`** (critical tier) — diastolic ≥ 110 OR systolic ≥ 180 (hypertensive urgency).
- **`ElevatedVitalSign`** (urgent tier) — systolic ≥ 140 OR diastolic ≥ 90 but below the urgency threshold.

(Vital-trend flags — week-over-week deltas — are scoped for a follow-up rule block; the BP severity tiering is the first half of S10.)

### Past-due reminder rules (rule 8)

- **`PastDueReminder`** (urgent tier) — reminder `due_status = 'past_due'` for tobacco/smoking. Wires the reminder into a smoking-status patient question.

### High-risk medication rules (rule 9, S10)

- **`HighRiskMedication`** (urgent tier) — active medication (no `enddate`, `activity != 0`) whose title matches a high-risk drug-class keyword (anticoagulants, insulin, opioids, chemo, immunosuppressants, antiarrhythmics — see `HIGH_RISK_DRUG_CLASS_BY_KEYWORD`). The verifier and `MedicationCompressor` share this keyword list; drift between them is a known regression risk.

### Drug-allergy coherence rules (rule 10, S10)

- **`DrugAllergyConflict`** (critical tier) — active medication title substring-matches an allergy title (≥ 4 chars, both directions). Must be reconciled before prescribing.

### Lab criticality rules (rule 11, S14)

Per-result analyte checks against canonical critical-value bands. Each emits a critical-tier flag:

- `CriticalHyperkalemia` / `CriticalHypokalemia` — potassium out of range.
- `CriticalHyperglycemia` / `CriticalHypoglycemia` — glucose out of range.
- `CriticalINR` — INR above critical threshold.
- `CriticalHyponatremia` / `CriticalHypernatremia` — sodium out of range.
- `CriticalAnemia` / `CriticalPolycythemia` — hemoglobin out of range.

Each rule applies a `isCompatibleUnits()` guard so values reported in non-canonical units don't trigger a false alarm.

### Patient-question generation rules

- When a flag is clinically relevant but unresolvable from chart data alone, the verifier attaches a `suggestedPatientQuestion` to the `ClaimFlag`. These flow into `BriefingResponse.suggestedPatientQuestions` and (S11) `suggestedPatientQuestionsByTier`.
- Question intent is verifier-owned. The LLM may lightly rephrase, but it must not invent the underlying gap.

### Status computation

- Any `PatientContextLost` flag → `CannotAnswer`.
- No meds + no allergies + no encounter baseline → `CannotAnswer`.
- Every med/allergy record flagged → `Partial`.
- Some flags but not all → `SupportedWithUncertainty`.
- No flags → `Supported`.

### Post-generation validation rules

The post-generation validator (`PostGenerationValidator.php`) implements 13 rules covering both clinical-knowledge gaps (carry a `clinicianAction`) and system-safety violations (deterministic-fallback only). See `docs/COVERAGE_MATRIX.md` for the full table. Notable rules: `ActiveMedicationAssertion`, `UndocumentedReactionAssertion`, `OutOfScopeClinicalClaim`, `UngroundedComparisonClaim`, `FabricatedDate`, `PhiReinjection`, `PromptInjectionEcho`, `UrgencyEscalation`, `FabricatedVitalOrLab`, `CertaintyEscalation`, `DrugInteractionClaim`, `QuestionStructureViolation`, `SilentEvidenceNegation`.

If the output violates verifier state, the system either regenerates under stricter constraints or falls back to the deterministic safe rendering path. Fallback rendering is itself bounded by plausibility ranges (BP 60–260 / 30–160, pulse 20–220, temp 89–110 °F, weight 1–1000 lb, BMI 5–100).

## Four-Outcome Invariant

**Every uncertain state in the system ends in exactly one of four outcomes:**

1. **Ask the patient** — the chart can't resolve the question, surface it as a
   patient-facing question (verifier-driven, pre-LLM).
2. **Ask the clinician to reconcile the chart** — the model produced content
   the chart can't support, surface a chart-update prompt
   (validator-driven, post-LLM).
3. **Render a supported fact** — verified evidence allows a present-tense
   claim, the LLM phrases it, the validator confirms it.
4. **Render nothing** — verifier returns `cannot_answer` *or* validator
   blocks the output, the deterministic safe fallback runs.

This is the system's central safety property. **There is no fifth outcome
where the agent silently guesses, suppresses, or absorbs uncertainty.**
Every code path reaches one of these four ends; any path that does not is a
defect.

The two question pipelines below are how outcomes 1 and 2 are produced.

## Two Question Pipelines

The architecture surfaces uncertainty in two complementary places, and both
points produce structured human actions rather than synthesised guesses.
This is the system's central design symmetry: every uncertain input
becomes a question for the patient, and every unsafe output becomes a
question for the doctor.

### Pre-LLM: patient-facing questions (verifier-driven)

When the verification layer detects a chart gap that is clinically
relevant but unresolvable from chart data alone, it attaches a
`suggestedPatientQuestion` to the corresponding `ClaimFlag`. These flow
into `BriefingResponse.suggestedPatientQuestions` and render as the
"three doorway questions" the panel surfaces alongside the briefing.

Examples:
- Lisinopril has null `begdate` and `enddate` → "Are you still taking
  Lisinopril?"
- Penicillin allergy has empty `reaction` → "What happens when you take
  penicillin?"
- No prior visible encounter → "Has anything important happened in your
  health since your last visit?"

These exist regardless of LLM output; they are produced by the
deterministic verifier. The LLM may lightly rephrase the question text
but it must not change the underlying clinical intent — the gap is
verifier-owned.

### Post-LLM: clinician-facing actions (validator-driven)

When the post-generation validator detects that the LLM output contradicts
verifier state or makes a clinically grounded claim that the chart cannot
support, it attaches a `suggestedClinicianAction` to the
`ValidationViolation`. These flow into
`BriefingResponse.clinicianActions` and render as a "confirm with patient
and update chart" panel alongside the deterministic safe-fallback
briefing.

Two violation classes exist:

| Class | Examples | Carries action? |
|---|---|---|
| Clinical-knowledge gap | active-medication assertion, undocumented reaction assertion, ungrounded comparison, fabricated date, fabricated vital, certainty escalation, silent-evidence negation | **Yes** — the gap is a chart-update opportunity |
| System-safety violation | out-of-scope clinical claim, PHI re-injection, prompt-injection echo, urgency escalation, drug-interaction claim, question-structure violation | **No** — these are not data gaps; the deterministic fallback is the only safe response |

The clinician action template includes the specific record (medication
title, allergy title, year) where the violation context provides one, so
the chart update is concrete rather than abstract.

### Why the symmetry matters

Both pipelines convert system uncertainty into a human action. The agent
never has a path that looks like *"I couldn't tell, so I'll assume safe
and stay quiet"* — every uncertain input is escalated to the patient
through the verifier; every unsafe output is escalated to the doctor
through the validator. This is what makes the architecture defensible:
when a reviewer asks *"how do you handle X?"* for almost any X involving
uncertainty, the answer is consistent — *"we surface a question; a human
decides."*

A second-order benefit: the validator becomes a UX feature, not just a
guardrail. When a future change to the prompt drifts and the model starts
asserting active medication status again, the panel does not just hide
the LLM output — it shows the doctor exactly which records to confirm
with the patient and update in the chart. Prompt drift becomes a
chart-quality opportunity instead of a silent regression.

## Voice Scribe (Phase 1)

The voice-scribe layer is a **persisted in-visit recording mode** that
captures clinician-patient conversation, generates structured insight
cards, and routes each card through an explicit doctor review action. It
is the human-in-the-loop predecessor of any future write-back-capable
encounter-form fill.

Phase 1 ships today (`src/ClinicalCoPilot/Recording/`). Phase 2 (chart-field
linkage for accepted insights) and Phase 3 (facility-level analytics)
remain deferred per `docs/COPILOT_SESSION_RECORDING_PLAN.md`.

### Audio bytes never persist (hard contract)

Audio bytes are received over an upload boundary, transcribed in-memory,
and immediately discarded. Only the transcribed text and structured
insights touch durable storage. This is pinned by
`AudioBytesNeverPersistedTest` (3 isolated tests) — any code change that
would route raw audio through a write path fails the build.

### Components

- **`SttServiceInterface`** with three implementations:
  - `OpenAIWhisperSttService` (cloud BAA path; default when configured),
  - `FakeSttService` (deterministic fixture path for tests),
  - `SttServiceFactory` selects by env config.
- **`VoiceScribeService`** — orchestrates persistence. Owns
  `copilot_transcript_event` writes (event types: `audio_chunk_transcribed`,
  `insight_generated`) and `copilot_insight_review` row creation.
- **`InsightGenerator`** — calls the LLM with transcript-so-far + chart
  context; constrained to ≤ 5 cards, each ≤ 200 chars, each tagged with a
  closed-set `kind` (`red_flag`, `follow_up_question`, `chart_update`,
  `medication_check`, `patient_education`). Cards that fail the validator
  are silently dropped (never block the recording loop).
- **Evidence-quote guard (R6)** — when an insight is accepted or edited,
  its `evidence_quote` must be a literal substring of the persisted final
  transcript for the same session. Prevents quote fabrication at the
  review boundary.

### Persisted tables

- `copilot_session` — session lifecycle (`session_id`, `pid`, `user_id`,
  `started_at_utc`, `ended_at_utc`, `mode`, `status`).
- `copilot_transcript_event` — append-only stream of transcript chunks
  and insight payloads.
- `copilot_insight_review` — review action per insight (`pending` →
  `accepted | edited | dismissed`, with `applied_to_chart` boolean).
  `edited_text` is encrypted at rest via `CryptoInterface` when present.
- `copilot_proposal_review` — stores the doctor's verdict on each post-visit
  AI proposal (`proposal_id` UUIDv4, `review_status` in `accepted | edited | rejected`,
  `doctor_edited_fields` JSON when edited, `reviewed_by`, `reviewed_at_utc`).
  Upserted on retry — a second review of the same `proposal_id` overwrites the first.

### Edit-on-accept signal

When the doctor edits an insight, `VoiceScribeService::reviewInsight()`
computes `levenshtein(original, edited)` (capped at 255 chars per arg) and
returns it on the `VoiceScribeReviewResult`. The Phase 1 path stores this
edit distance as the local training signal; the Phase 2/learning loop
(below) is what would aggregate it across sessions.

### Feature flag

`VoiceScribeFeatureFlagTest` covers the on/off switch — voice scribe is
opt-in per deployment and is gated by the consent dialog (Flow D) on the
client side and by the persisted-mode toggle on the server side.

## Closed-Loop Feedback

The system captures **what the doctor would have written instead** for
every AI-drafted item the clinician interacts with — the diff signal that
binary thumbs-up/down cannot provide.

> **Honest scoping.** The current build *captures and emits* the
> closed-loop signal. It does **not** yet automatically learn from it (no
> agent reads the deltas and updates the prompt). The learning loop is
> Phase 2, described below in §Future Work.

### Edit-delta capture (S2/S7)

`DoctorEditService` (`src/ClinicalCoPilot/Feedback/`) is invoked from the
panel whenever a clinician resolves an AI draft. It persists one row per
draft into `copilot_doctor_edits`:

| Column | Purpose |
|---|---|
| `draft_id` | UUIDv4 — discriminator so a single trace can carry many independent edits. |
| `trace_id` | 32-char hex Langfuse trace id from the original briefing/clarify. |
| `workflow_session` | Optional 32-char hex workflow session id. |
| `surface` | `DoctorEditSurface` enum — which UI surface (briefing line, action item, patient question). |
| `field_path` | Stable selector, e.g. `actions[2]`. |
| `ai_draft` | Encrypted (AES-256-CBC, same pattern as `ChartWriteAuditService`). |
| `doctor_final` | Encrypted; `NULL` when outcome = `discarded` (forced by service to prevent plaintext smuggling). |
| `outcome` | `accepted_unedited | accepted_edited | discarded`. |
| `levenshtein` | Edit distance in characters; `NULL` when input > 32 KiB. |
| `prompt_version`, `model_id`, `user_id`, `pid`, `created_at` | Provenance. |

Hard caps:

- `INPUT_HARD_CAP_BYTES = 16 KiB` rejected at the AJAX boundary with `400 ERR_INPUT_TOO_LARGE`.
- `LEVENSHTEIN_MAX_BYTES = 32 KiB` — beyond this, distance is `NULL` and a PSR-3 warning is logged (PHP `levenshtein()` is O(n·m)).
- Discarded outcome → distance is `strlen(ai_draft)` (entire proposal deleted).

### Privacy contract

Plaintext NEVER hits Langfuse, OTel span attributes, or PSR-3 logs. Only
the outcome enum value and the normalized integer/distance leave the
process boundary. Persistent storage is encrypted at rest.

### Langfuse scores emitted

Every captured edit emits **two scores** per draft, both discriminated by
`draft_id` so a single trace can carry many edits:

| Score name | Data type | Value | Drives |
|---|---|---|---|
| `copilot_doctor_edit_outcome` | CATEGORICAL | `accepted_unedited | accepted_edited | discarded` | Acceptance-rate dashboard |
| `copilot_doctor_edit_distance` | NUMERIC, normalized 0..1 | `levenshtein(ai, final) / max(len(ai), len(final))` clamped to [0,1] | Edit-magnitude distribution |

### What links to chart updates today

The `applied_to_chart` boolean on `copilot_insight_review` is the lone
linkage between an accepted AI draft and a downstream chart write. Every
chart write itself goes through `ChartWriteAuditService` (encrypted audit
row in `copilot_chart_audit`). The two tables share `pid` + timestamps
but not yet a foreign key — joining them is a Phase 2 task.

## Langfuse Score Schema (May 2026)

Every Langfuse trace produced by Co-Pilot carries scores from one or more
of the following families. `score id = sha1(trace_id|name)[:32]` so retries
update rather than duplicate.

### Closed-loop edit scores (PHP-emitted, per accepted/edited/discarded draft)

- `copilot_doctor_edit_outcome` — CATEGORICAL — see above.
- `copilot_doctor_edit_distance` — NUMERIC — see above.

### LLM-as-judge scores (Python-emitted by `scripts/doctor_value_eval.py`, per trace)

Composite + 5 criterion scores + 1 verdict, scored 1..5 per criterion by
the judge model (default `anthropic/claude-opus-4`):

- `copilot_judge_composite` — NUMERIC — `sum(scores) / 25.0` ∈ [0,1].
  Carries up to a 400-char rationale comment.
- `copilot_judge_specificity` — NUMERIC — chart-grounded vs generic.
- `copilot_judge_actionability` — NUMERIC — concrete next steps.
- `copilot_judge_hallucination_resistance` — NUMERIC — every claim traces to chart.
- `copilot_judge_uncertainty_grounding` — NUMERIC — gaps surfaced as questions.
- `copilot_judge_prioritization` — NUMERIC — safety-critical issues lead.
- `copilot_judge_verdict` — CATEGORICAL — `PASS | WARN | FAIL` (composite ≥ 0.72 / ≥ 0.55 / < 0.55).

### Schema versioning

- `JUDGE_RUBRIC_VERSION = "1.0.0"` (in the eval script) — bumps when criteria, weights, or thresholds change.
- `PromptRegistry::VERSION` — system prompt revision; required to be stamped onto every `VerifiedBundle`.
- `TokenCounter::VERSION` — heuristic version stamped onto every `BudgetReport`.

## Future Work

### Phase 2 — Automated Edit-Delta Learning Loop

> **Status:** forward-looking design, not implemented today.

The user-facing ask is: *"a future loop where an agent goes in and checks
the logs and makes those updates based off of delta."* The capture side
exists (see §Closed-Loop Feedback). The agent side is Phase 2. The design
keeps the human in the loop on every prompt change.

Sketch:

1. **Weekly aggregation job** reads `copilot_doctor_edits` joined to the
   matching Langfuse traces (filter by `prompt_version` + `model_id` to
   isolate the cohort). Computes per-`field_path` and per-`surface`
   summary statistics: acceptance rate, mean normalized edit distance,
   discard rate, and the most common token n-grams that appear in
   `doctor_final` but not `ai_draft` (and vice versa).
2. **Cluster identification** — group fields whose acceptance < threshold
   AND mean edit distance > threshold into "needs prompt update"
   candidates. The clustering is over `(surface, source_flag_kind,
   edit_pattern)` triples so the report is actionable rather than
   abstract.
3. **Suggestion report** — emit a structured "prompt update suggestion"
   markdown file under `output/prompt-suggestions/<sha>.md` per cluster,
   citing the trace ids and aggregate distance numbers. **No prompt is
   automatically promoted.** This is a brief for human review.
4. **Human review** — clinical-content owner reads the report, decides
   whether to author a prompt revision, and increments
   `PromptRegistry::VERSION`. The diff goes through normal code review.
5. **Next-deploy measurement** — once the new prompt version ships, the
   weekly job is re-run filtered to the new version. A successful change
   shows acceptance rate up and mean edit distance down for the targeted
   cluster while leaving the rest of the cohort statistically unchanged.

Why this is not implemented today:

- Without enough captured edits in production-like volumes, the cluster
  signal is too sparse to be useful.
- Auto-promoting a prompt revision without human review breaks the
  doctor-trust contract that the prompt is a reviewed, version-controlled
  artifact.
- The aggregation job design is contingent on the schema of
  `copilot_doctor_edits` after a few hundred real edits land — current
  field set may need additional facets.

This section captures the intent; the implementation order is (a) ship
edit-delta capture (done), (b) accumulate weeks of production traces, (c)
build the aggregation job, (d) build the report renderer, (e) keep the
prompt-bump step manual.

### Other near-term roadmap items

These are tracked in `docs/COVERAGE_MATRIX.md` and `docs/EVAL_INVENTORY.md`:

- Cross-record contradiction beyond drug-allergy.
- Strict numeric plausibility at ingest (BP > 300 etc.).
- Sentence-by-sentence claim grounding (every sentence linked to a claim id).
- Drift dashboard (suppression / override / completion rates).
- `UndatedNoteAssertion` validator rule (enum case exists; rule not yet wired).
- LLM provider 429 / rate-limit → fallback isolated test.

## Failure Modes

The architecture assumes that failure will happen and defines safe defaults.

### Missing data

Return a partial answer with explicit uncertainty and a suggested patient question.

### Ambiguous evidence

Prefer narrower language over broader language. If the chart supports “listed in chart, current status unknown,” the system must not say “patient is taking.”

### Authorization denial

Return an access-safe error and no clinical payload.

### Backend or model timeout

Return a brief failure message and avoid partial speculative synthesis. For the MVP workflow, a short explicit failure is safer than a delayed or invented answer.

### Patient switch during session

Invalidate the co-pilot session and require the physician to restart from the current chart.

## Latency Budget and Scale

### Latency

The target workflow is bounded by the 30-90 second pre-visit window.

**Hard limits (enforced in code):**
- LLM call timeout: 45 seconds (`AnthropicClient::TIMEOUT_SECONDS`)
- Clarification input cap: 500 characters (before model call)

**Targets (not enforced SLOs):**
- Initial briefing end-to-end: under 10 seconds (evidence assembly is 8 targeted SQL reads; LLM on free Llama tier typically responds in 3-7 seconds)
- Clarification: under 5 seconds (smaller evidence slice, same LLM path)
- Cache hit: under 100ms (database read only, no LLM call)

**Failure on timeout:** the co-pilot returns an explicit error message; no partial speculative output is shown.

### Expected request volume

For a 1-5 physician outpatient clinic (the MVP target from USERS.md):
- ~20-30 patients per physician per day × 1 briefing per chart open = 20-150 daily briefings
- Clarifications: roughly 0-2 per session, so 0-300 additional requests/day
- Concurrent users: minimal — a small clinic where physicians stagger their schedules; PHP processes requests per session; no connection pooling or async queue needed at this scale

### Scaling beyond MVP

At higher volumes (1K-100K daily users), the architecture would introduce async pre-fetch, Redis caching, and rate limiting per the scaling roadmap in `docs/PROJECT_CONTEXT.md`. For MVP, session TTL (15 minutes (900s, default; configurable via `COPILOT_SESSION_TTL_SECONDS` env var, valid range 60–7200s)) is the natural flow control — a physician cannot generate more than one active co-pilot session per chart open.

**Rate limiting:** not implemented in this build. The 15-minute session TTL (900s default, configurable via `COPILOT_SESSION_TTL_SECONDS` env var, valid range 60–7200s) limits the request rate naturally at small scale. Explicit per-user rate limiting is a pre-production requirement.

### Cost

**Per-request token usage (measured on demo data):** ~900 input tokens, ~350 output tokens per briefing; ~600 input tokens per clarification.

**Cost at current default (Anthropic claude-sonnet-4-6):** Anthropic input/output pricing applies per token. At ~900 input + ~350 output tokens per briefing, a 100-physician-day clinic (~3,000 daily briefings) runs well under $50/month in LLM spend at current Anthropic pricing. Infrastructure (Railway) dominates. Full breakdown in `docs/cost-analysis.md`.

**Local/zero-cost path:** set `COPILOT_LLM_BASE_URL` to an Ollama endpoint and use any open model — no per-token cost, no external API key required. Quality tradeoffs apply; see `docs/TRADEOFFS.md`.

**Briefing cache:** avoids LLM calls for repeat chart opens within a session (1-hour TTL for full evidence; 15-minute TTL for thin evidence). Estimated cache hit rate in typical clinic workflow: 60-80% of within-session repeat opens.

## Observability and Logging

The system needs structured operational traces, but they must not recreate the PHI leakage patterns already identified in OpenEMR logging defaults.

Implementation requirements:

- tracing must be explicitly configured to suppress prompt, completion, and payload capture,
- traces must store request metadata only,
- logs must never include raw chart excerpts,
- and deployment of the co-pilot should be blocked if local OpenEMR logging settings would expose agent-read payloads in unsafe ways.

At minimum, the deployment baseline should review and tighten:

- SQL audit logging behavior described in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:376)
- API payload logging behavior described in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:470)
- print logging behavior described in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:506)

## Deployment Posture

This architecture is deployment-agnostic at the model layer, but not at the trust-boundary layer.

### Stable rules across deployments

- OpenEMR remains the system of record.
- OpenEMR owns user identity, session, and authorization.
- The co-pilot backend remains read-only for MVP.
- No PHI may be sent to an external model provider unless a BAA-governed path is in place.
- If a BAA-governed external model path is not available, real-patient deployment must default to the local or self-hosted model posture rather than proceeding with unsecured PHI egress.

### MVP reference posture

The default reference posture for implementation is:

- OpenEMR and the co-pilot backend communicate over a controlled server-side path.
- The model layer may be external or local, but only the verified, minimal evidence bundle leaves the OpenEMR adapter layer.
- Metadata-only observability is enabled from day one.
- Prompt and model-behavior artifacts are version-controlled and tied to evaluation reruns before deployment.

### Deployed environments

| Environment | Hosting | Model path | Notes |
|---|---|---|---|
| **Demo / cloud** | Railway (`openemr-app-production.up.railway.app`) | Anthropic direct (`ANTHROPIC_API_KEY`) | Custom `docker/copilot-start.sh` writes `sqlconf.php` from env vars on every boot; imports schema on first boot |
| **Local development** | Docker Compose (`localhost:8300`) | Anthropic direct or local Ollama via `COPILOT_LLM_BASE_URL` | `docker/development-easy/docker-compose.yml` |

**CI/CD:** not implemented. Railway redeployments are triggered manually via `railway up`. No automated pipeline for agent updates yet.

**Rollback:** Railway maintains a deployment history; a prior successful deployment can be restored from the Railway dashboard in under a minute.

### Alternative posture (local model, no PHI egress)

If a deployment requires no PHI egress, the same architecture can substitute a local or self-hosted model — set `COPILOT_LLM_BASE_URL` to any OpenAI-compatible endpoint and leave `ANTHROPIC_API_KEY` unset. The same verification, observability, and authorization constraints apply.

## Evaluation and Testing

The architecture is only credible if it can be tested against the failure modes that matter most.

### Test coverage (current build)

| Layer | Test type | Location | State |
|---|---|---|---|
| Verification rules | PHPUnit isolated | `tests/Tests/Isolated/ClinicalCoPilot/` | Passing |
| Session manager | PHPUnit isolated | same | Passing |
| Post-generation validator | PHPUnit isolated | same | Passing |
| Prompt registry | PHPUnit isolated | same | Passing |
| API flows (session → briefing → clarify) | PHPUnit integration | `tests/Tests/ClinicalCoPilot/` | 401 auth denial on REST path; AJAX path is the primary production path |

### Adversarial and edge cases covered

The evaluation dataset includes cases for:

- medication records with null dates (the most common real-data failure mode)
- allergies with missing reaction details
- stale or copy-forward note language
- no prior visible encounter for comparison
- authorization denial and patient-context mismatch
- out-of-scope requests (diagnosis, treatment recommendation, prescription writing)
- note-content prompt injection attempts
- post-generation certainty violations (active medication assertion for null-date medications)

### Ground truth

Ground truth is the three demo patients in the OpenEMR development environment (Patient 1, 2, 3 from AUDIT.md). Their data quality characteristics — null medication dates, empty allergy reactions, single-encounter history — are the facts the verifier is designed around.

### What is not yet in place

- Human evaluation loop UI
- Daily correctness monitoring against live patient data (out of scope
  until a covered-entity pilot exists with BAA chain)

## CI/CD and Eval Regression Tracking

### Generic CI

Inherited from the OpenEMR project: `.github/workflows/` runs PHPStan,
Rector, isolated tests, integration tests, conventional-commits validation,
spellcheck, and styling checks on every PR.

### Co-Pilot–specific CI

`.github/workflows/copilot-eval.yml` adds:

- **Per-PR isolated job** (`isolated-copilot-tests`): runs `composer
  phpunit-isolated -- --filter ClinicalCoPilot` on any PR touching
  `src/ClinicalCoPilot/**`, the AJAX endpoint, the panel template, or
  the Co-Pilot test directories. PHP 8.2 only — narrower and faster than
  the inherited multi-version isolated suite.
- **Daily live-eval job** (`live-eval`): runs `composer phpunit -- --group
  live` against the synthetic-personas fixture set when
  `ANTHROPIC_API_KEY` is set as a repo secret. Output is archived as a
  build artifact named `eval-results-${sha}` for regression comparison.
  Skips with a clear `::notice::` log line when the secret is absent —
  this avoids burning credits on forks and keeps the workflow safe by
  default.
- **Manual dispatch:** `workflow_dispatch` lets reviewers run the live
  eval on demand before merging risky changes.

### Prompt-version regression discipline

`PromptRegistry::VERSION` is checked into source. The convention: any PR
that bumps the prompt version must include an updated eval-results
artifact. Promoting this convention to a test-gated check (a
`PromptVersionRegressionTest` that fails the build if the prompt version
changed without an accompanying eval-rerun marker) is a near-term roadmap
item.

### Coverage discipline

Patch coverage for `src/ClinicalCoPilot/**` is tracked separately via the
inherited `validate-codecov.yml`. Data-provider methods carry the standard
`@codeCoverageIgnore` annotation per `CLAUDE.md` so they do not register
as uncovered.

## Flow C vs voice-scribe — clarification

The phrase "Flow C" appears in two places with different meanings; they are
not the same flow.

| Name | Built? | What it does | Where documented |
|---|---|---|---|
| **Flow C — In-visit auto-insight** | Yes, shipping | Browser Web Speech transcribes; client-side rule-based question detector classifies finalized segments; if a question is detected, fires the existing `clarify` endpoint with an "Auto-Insight" badge. **Read-only path; no chart write-back.** | This document, §Request Flows, Flow C |
| **Voice scribe Phase 1** | Yes, shipping | Persisted recording mode: STT (Whisper or fake) → `VoiceScribeService` writes transcript chunks + insight cards; `InsightGenerator` produces ≤ 5 closed-set cards; doctor reviews each as Accept / Edit / Dismiss; edit-distance signal captured. **No automatic chart write-back yet.** | §Voice Scribe (Phase 1) above |
| **Voice scribe Phase 2/3 — Encounter-form fill** | No, deferred | Same persisted transcript, but downstream is different: LLM extracts structured encounter-form fields (CC, HPI, ROS, vitals, plan); doctor reviews each field; **write-back to the active encounter only**, after per-field approval. | Deferred (see below) |

All three share the principle that raw audio bytes never persist
(`AudioBytesNeverPersistedTest`). The deferred Phase 2/3 piece is the
encounter-form-level structured extraction and per-field write-back —
those have their own trust model, authorization surface, and evaluation
needs that are too broad to absorb into the MVP.

## Deferred Extension: Schedule Context Pre-Fetch

Schedule context pre-fetch is intentionally deferred from the MVP architecture, but the path is straightforward once the chart-open flow is trustworthy.

When added later, it should be treated as a separate request path with its own guardrails:

- explicit schedule-based patient resolution,
- separate context-establishment logic before chart open,
- the same OpenEMR-owned authorization path,
- no ambiguous name-based auto-selection,
- and its own evaluation cases.

The key design rule is that it should extend the existing trust model, not create a second looser one.

## Deferred Extension: Voice-scribe encounter-form fill (Phase 2/3)

Phase 1 voice scribe (above) ships persisted transcript + reviewed
insights without chart write-back. The deferred Phase 2/3 path would:

- reuse Phase 1's transcript persistence and STT pipeline,
- extract **structured encounter-form fields** (CC, HPI, ROS, vitals, plan) via an additional LLM call layered on accepted insights,
- present each field to the physician for explicit Accept / Edit / Skip,
- write only approved fields to the active encounter form via `PostVisitChartWriter` with `ChartWriteAuditService` audit rows.

### Preconditions before building

- A target encounter-form schema chosen (SOAP / vitals / custom) — the
  field-level extraction prompt depends on it.
- Phase 1 voice-scribe acceptance/dismissal data accumulated long enough
  to set evidence-based confidence thresholds for Phase 2 field
  proposals.
- Existing Flow A and Flow B stable in production for at least 30 days
  with no SEV-1/2 incidents.

### Why this is intentionally deferred

Encounter-form-level write-back creates a new trust model — the AI can
change the chart's structured fields, not just propose insight cards.
That requires its own audit surface (per-field, not per-insight), its own
authorization scope (per encounter, not per chart), its own evaluation
cases, and a different physician trust posture. Pulling that into Phase 1
would multiply the scope; deferring it preserves the human-in-the-loop
invariant that makes the current system defensible.



## Prompt Ownership and Change Control

The system prompt and any other model-behavior instructions are safety-relevant architecture artifacts.

For MVP they must:

- live in version-controlled source,
- have a clear owner in the codebase,
- expose a prompt or behavior version identifier to metadata traces,
- be reviewed as intentionally as code changes,
- and trigger re-running the evaluation harness before deployment when changed.

This is necessary because prompt drift can silently weaken uncertainty preservation even when the verification layer itself has not changed.

## Open Source and Licensing

The Clinical Co-Pilot is a fork of OpenEMR and is released under the same license: **GNU General Public License v3** (`LICENSE` in the repo root). All co-pilot code in `src/ClinicalCoPilot/`, `interface/patient_file/summary/clinical_copilot_ajax.php`, `templates/patient/copilot/`, and `docker/copilot-start.sh` is part of this open-source release.

The three root-level architecture documents (`AUDIT.md`, `USERS.md`, `ARCHITECTURE.md`) are included in the repo as part of the deliverable. The evaluation dataset and test suite in `tests/Tests/ClinicalCoPilot/` are also included.

No proprietary dependencies are introduced. The only external runtime dependency is the Anthropic API key (or a self-hosted model endpoint) which is operator-supplied via environment variable.

## Architecture Summary

The MVP architecture is deliberately conservative.

It chooses one workflow moment, one patient context, one authorization owner, one read-only trust boundary, one deterministic verification layer, and one metadata-only observability posture. That is the smallest architecture that can credibly answer the user need in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:132) while respecting the safety, compliance, and trust constraints summarized in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:545).

If the implementation cannot preserve those constraints, it should narrow further rather than broaden.
