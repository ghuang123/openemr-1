# Clinical Co-Pilot — Architecture

## Summary

This document defines the MVP architecture for the Clinical Co-Pilot described in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:1), using the constraints established in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:1).

The architecture is intentionally narrow:

- one physician,
- one open patient chart,
- one manually invoked pre-visit briefing,
- same-session follow-up clarification (manual or automatic),
- and rule-based in-visit auto-insight when a voice session is active.

The architecture is not designed around general clinical question answering, population workflows, autonomous chart summarization, or AI-driven write actions. Its job is to produce chart-grounded answers that are useful in the pre-visit window and during the visit itself, without bypassing OpenEMR permissions, overstating data quality, or creating a new PHI logging problem.

## MVP Scope

### In scope

- Embedded launch from within the OpenEMR chart workflow for the currently open patient.
- Manual invocation by the physician.
- One patient-specific pre-visit briefing.
- Same-session follow-up clarification about a flagged medication, allergy, encounter, or note-derived statement (manual or automatically triggered).
- In-visit auto-insight: rule-based lexical question detection in a live voice session automatically triggers the existing clarify pathway without additional physician input.
- Read-only use of supported chart data already visible in the current environment.
- Deterministic verification rules that downgrade incomplete evidence to uncertainty.

### Deferred

- Schedule context pre-fetch before chart open.
- Multi-patient or batch workflows.
- External records, CCDA document reasoning, or HIE integration.
- Order entry, prescription writing, or any other write-back action.
- Diagnostic suggestions, treatment recommendations, or autonomous clinical decision support.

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

### 6. LLM selection: model-agnostic routing, free tier for MVP

The synthesis layer uses the OpenRouter API, which provides a model-agnostic routing layer over a large set of hosted models. The choice of model is controlled entirely by the `COPILOT_MODEL` environment variable — no code change required to swap models.

**MVP default (Dockerfile):** `meta-llama/llama-3.3-8b-instruct:free`
**Code fallback (when `COPILOT_MODEL` is not set):** `inclusionai/ling-2.6-flash:free`
**Local path:** set `COPILOT_LLM_BASE_URL` to any OpenAI-compatible endpoint (e.g., Ollama) — the same client code runs; `isOpenRouter` is set to false.

Key constraints on the model:
- Max output: 800 tokens (enforced by the API call, not by the model)
- Hard timeout: 45 seconds per request
- Structured output: not required — the model returns prose; the post-generation validator checks it with regex rules
- Context window: total input is typically under 3,000 tokens (evidence bundle + system prompt); well within any model's window

**Rationale for OpenRouter over direct provider APIs:** single client code path for both cloud and local models; free tier available for MVP/demo without any spend; model can be changed without code review.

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

> **Not yet in traces:** per-query dollar cost estimate. Token counts are recorded; a cost multiplier lookup per model ID is the natural next step but is not implemented in the current build.

**Observability backend:** Langfuse (optional, controlled by `COPILOT_LANGFUSE_ENABLED` env var). When disabled, a `NullObservabilityService` is injected — the same trace calls in the code succeed silently with no network calls or side effects. This means all trace instrumentation is present from day one and can be turned on without code changes.

The trace must not persist:

- raw chart content
- raw prompts
- raw model outputs
- or full API / SQL payload bodies

## API Surface

The co-pilot backend exposes three REST endpoints, all under the standard OpenEMR API auth layer:

| Method | Path | Purpose |
|--------|------|---------|
| `POST` | `/api/copilot/session` | Issue a short-lived HMAC-signed co-pilot token bound to `userId + pid`. Token lifetime: 5 minutes. |
| `POST` | `/api/copilot/briefing` | Generate or return a cached pre-visit briefing. Requires valid token. |
| `POST` | `/api/copilot/clarify` | Answer a same-session clarification question. Requires valid token + same `pid`. |

All three require a valid OpenEMR REST user session (enforced by `RestConfig::request_authorization_check` before the controller is reached). The co-pilot adds a narrower patient-context binding layer on top.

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

This component gathers the minimal structured data needed for the MVP workflow:

- patient context for the current chart,
- medication records (`lists` table, `type = 'medication'`),
- allergy records (`lists` table, `type = 'allergy'`),
- active problems from the problem list (`lists` table, `type = 'medical_problem'`),
- most recent visible encounter rows (up to 5),
- SOAP notes from `form_soap` (Subjective, Objective, Assessment, Plan) joined to encounters, providing the primary clinical "Ground Truth" for synthesis,
- encounter note content for date-qualified context (up to 5),

- most recent vitals record (`form_vitals` joined to `forms`),
- active clinical reminders (computed by the OpenEMR rules engine via `test_rules_clinic()`),
- and recent lab results (up to 10).

Its output is an immutable `EvidenceBundle` keyed to one `pid`. It also exposes an `assemble()` method returning a plain array for tests and lightweight consumers.

### 3a. Briefing cache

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
- the token is stored in browser memory (not in a cookie), valid for 5 minutes,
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

Credential presence (`COPILOT_SESSION_KEY`, `OPENROUTER_API_KEY`) is checked separately in the controller constructor before the gate runs — a missing key causes an immediate `bootError` with a distinct admin message.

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
8. Token expiry (session TTL 5 minutes) during a long visit produces a transient notice in the log without interrupting the voice session or disabling manual clarify.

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

The verification layer must implement at least the following rule classes:

### Field completeness rules

- Null or empty fields that determine current meaning become explicit uncertainty flags.
- Missing medication dates do not default to active.
- Missing allergy reactions do not default to common reactions.

### Temporal qualification rules

- Note-derived claims must include note date context.
- Encounter comparison language is only allowed when prior visible encounter data exists.
- Old note content cannot be restated as present-tense fact without explicit qualification.

### Source grounding rules

- Every response sentence must be backed by structured evidence categories available to the backend.
- If a statement cannot be tied to available evidence, it is removed or downgraded.

### Patient-question generation rules

- When the chart gap is clinically relevant but unresolved, the system should produce a suggested patient verification question rather than a guessed answer.
- For MVP, question intent is verifier-owned and gap-template-driven. The LLM may lightly phrase or order the question, but it must not invent the underlying clinical gap or replace it with a different question type.

### Context integrity rules

- If the active patient context is lost or changed, no answer is generated until context is re-established.

### Post-generation validation rules

- Model output must be checked against verifier state before display.
- If verifier state marks medication status as `unknown`, the output must not assert current or active use.
- If verifier state marks an allergy reaction as undocumented, the output must not state a specific reaction.
- If a claim is date-qualified by the verifier, the output must preserve that qualification rather than restate it as current fact.
- If the output violates verifier state, the system must either regenerate under stricter constraints or fall back to a deterministic safe rendering path.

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
- LLM call timeout: 45 seconds (`OpenRouterClient::TIMEOUT_SECONDS`)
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

At higher volumes (1K-100K daily users), the architecture would introduce async pre-fetch, Redis caching, and rate limiting per the scaling roadmap in `docs/PROJECT_CONTEXT.md`. For MVP, session TTL (5 minutes) is the natural flow control — a physician cannot generate more than one active co-pilot session per chart open.

**Rate limiting:** not implemented in this build. The 5-minute session TTL limits the request rate naturally at small scale. Explicit per-user rate limiting is a pre-production requirement.

### Cost

**Per-request token usage (measured on demo data):** ~900 input tokens, ~350 output tokens per briefing; ~600 input tokens per clarification.

**Cost at free tier (current MVP):** $0 — the Llama 3.3 8B model on OpenRouter's free tier has no per-token charge.

**Cost at paid tier:** at OpenRouter's ~$0.05/M token pricing for comparable open models, 100K daily briefings = ~$45/month in LLM spend. Infrastructure (Railway) dominates. Full breakdown in `docs/cost-analysis.md`.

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
| **Demo / cloud** | Railway (`openemr-app-production.up.railway.app`) | OpenRouter free tier | Custom `docker/copilot-start.sh` writes `sqlconf.php` from env vars on every boot; imports schema on first boot |
| **Local development** | Docker Compose (`localhost:8300`) | OpenRouter or local Ollama via `COPILOT_LLM_BASE_URL` | `docker/development-easy/docker-compose.yml` |

**CI/CD:** not implemented. Railway redeployments are triggered manually via `railway up`. No automated pipeline for agent updates yet.

**Rollback:** Railway maintains a deployment history; a prior successful deployment can be restored from the Railway dashboard in under a minute.

### Alternative posture (local model, no PHI egress)

If a deployment requires no PHI egress, the same architecture can substitute a local or self-hosted model — set `COPILOT_LLM_BASE_URL` to any OpenAI-compatible endpoint and leave `OPENROUTER_API_KEY` unset. The same verification, observability, and authorization constraints apply.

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

- Automated CI integration for eval runs
- Human evaluation loop
- Eval-driven regression tracking per model version change
- Daily correctness monitoring against live patient data

## Deferred Extension: Schedule Context Pre-Fetch

Schedule context pre-fetch is intentionally deferred from the MVP architecture, but the path is straightforward once the chart-open flow is trustworthy.

When added later, it should be treated as a separate request path with its own guardrails:

- explicit schedule-based patient resolution,
- separate context-establishment logic before chart open,
- the same OpenEMR-owned authorization path,
- no ambiguous name-based auto-selection,
- and its own evaluation cases.

The key design rule is that it should extend the existing trust model, not create a second looser one.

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

No proprietary dependencies are introduced. The only external runtime dependency is the OpenRouter API key (or a self-hosted model endpoint) which is operator-supplied via environment variable.

## Architecture Summary

The MVP architecture is deliberately conservative.

It chooses one workflow moment, one patient context, one authorization owner, one read-only trust boundary, one deterministic verification layer, and one metadata-only observability posture. That is the smallest architecture that can credibly answer the user need in [USERS.md](/Users/gracehuang/Dev/Gauntlet/openemr/USERS.md:132) while respecting the safety, compliance, and trust constraints summarized in [AUDIT.md](/Users/gracehuang/Dev/Gauntlet/openemr/AUDIT.md:545).

If the implementation cannot preserve those constraints, it should narrow further rather than broaden.
