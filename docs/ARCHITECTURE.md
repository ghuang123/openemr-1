# Clinical Co-Pilot — Architecture Reference

## Overview

Clinical Co-Pilot is a physician-assist feature built on top of OpenEMR that
provides AI-generated pre-visit briefings, in-visit voice transcription with
real-time insights, and post-visit chart-update proposals. Every request goes
through a deterministic verification layer before any LLM synthesis, ensuring
that evidence gaps are surfaced as patient questions rather than silently
discarded. The LLM's role is phrasing only — evidence adjudication stays in
PHP code.

---

## Component Map

### Entry Points

| File | Role |
|---|---|
| `interface/patient_file/summary/clinical_copilot_ajax.php` | Session-authenticated AJAX handler for the patient chart panel; handles `session`, `briefing_stream` (legacy: `briefing`), `clarify`, `langfuse_health`, `chart_commit`, `summarize_visit`, `proposal_review`, `record_action_edit`, and all voice-scribe actions |
| `src/ClinicalCoPilot/Controller/CoPilotRestController.php` | REST API controller; exposes `POST /api/copilot/session`, `/briefing`, and `/clarify` |

### Core Service

| Class | Role |
|---|---|
| `Service/CoPilotService` | Single orchestrator for all briefing and clarification logic. Fixed pipeline: session validate → evidence assemble → token-budget → verify → LLM → post-validate → respond. |

### Session / Auth

| Class | Role |
|---|---|
| `Session/CoPilotSessionManager` | Issues and validates HMAC-SHA256 tokens bound to `userId + pid`. Default TTL: 3600 s (configurable via `COPILOT_SESSION_TTL_SECONDS`). |
| `Session/CoPilotSession` | Immutable value object for a validated session. |
| `Support/LoggingSafetyGate` | Blocks controller boot if OpenEMR audit logging would capture PHI (checks `audit_events_query` and `api_log_option`). |

### Evidence Assembly

| Class | Role |
|---|---|
| `Evidence/EvidenceSourceInterface` | Adapter interface; implemented by SQL (`EvidenceAssembler`), FHIR (`FhirEvidenceSource`), and Hybrid (`HybridEvidenceSource`) adapters. Selected by `COPILOT_EVIDENCE_SOURCE`. |
| `Evidence/EvidenceSourceFactory` | Selects the concrete adapter; logs a warning and falls back to SQL on unknown values. |
| `Evidence/EvidenceAssembler` | Default SQL adapter — fetches 12 evidence slices via `QueryUtils`. |
| `Evidence/Budget/TokenBudgetAllocator` | Compresses oversized slices in tier order before the LLM sees the bundle. Critical-tier slices (medications, problems, allergies) are never dropped. Controlled by `COPILOT_CHART_TOKEN_BUDGET`. |

### Verification

| Class | Role |
|---|---|
| `Verification/VerificationLayer` | 11 numbered rule blocks covering field completeness, temporal qualification, source grounding, context integrity, freshness, vital-sign criticality, reminder past-due flags, high-risk meds, drug-allergy conflicts, and lab criticality. |
| `Verification/VerificationStatus` | Enum: `Supported`, `SupportedWithUncertainty`, `Partial`, `CannotAnswer`. |
| `Verification/ClaimFlag` | Per-record flag with `kind`, `domain`, and optional `suggestedPatientQuestion`. |

### LLM

| Class | Role |
|---|---|
| `Llm/AnthropicClient` | cURL-based HTTP client for the Anthropic Messages API (`https://api.anthropic.com/v1/messages`). Default model: `claude-sonnet-4-6` (normalised from `COPILOT_MODEL` — strips `anthropic/` prefix, replaces `.` with `-`). No fallback chain. 45 s timeout, 800 max output tokens, temperature 0.2. Structured output via tool-forcing. Cost calculated deterministically: `(inputTokens × $3 + outputTokens × $15) / 1 000 000`. |
| `Llm/OpenRouterClient` | Legacy client — kept for reference only, no longer wired to any production path. |
| `Llm/PromptRegistry` | Versioned static prompt factory. `VERSION` is stamped onto every trace. |
| `Llm/FakeLlmClient` | Deterministic fixture client used in unit tests. |

### Output Rendering / Validation

| Class | Role |
|---|---|
| `Render/BriefingTemplate` | Renders the structured JSON payload into the 3-section doctor-facing layout (TODAY / ATTENTION / KEY CONTEXT). |
| `Validation/PostGenerationValidator` | 13 rules; clinical-gap violations surface `clinicianActions`; system-safety violations route to deterministic fallback. |

### Voice Scribe

| Class | Role |
|---|---|
| `Recording/VoiceScribeService` | Persists transcript chunks and insight cards; handles doctor Accept/Edit/Dismiss review; enforces the evidence-quote substring guard. On Accept/Edit, calls `PostVisitChartWriter::commitProposal()` immediately for insights with a `chart_target`. Exposes `chart_target_category` to the UI for destination badges. |
| `Recording/InsightGenerator` | Calls the LLM with transcript + chart context. Outputs only `chart_update` kind — every insight must include a `chart_target` (`{category, operation, fields}`) or it is dropped. Empty state: `{"insights": []}` when nothing chartable is found. Caps at 5 cards (200 chars each). Langfuse span: `clinical_copilot.voice_scribe.insight`. |
| `Recording/SttServiceFactory` | Resolves `COPILOT_STT_PROVIDER` to `OpenAIWhisperSttService` or `FakeSttService`. |
| `VisitCapture/TranscriptPersistenceService` | Owns `copilot_session` and `copilot_transcript_event` writes for all event types including `transcript_correction`. `getConcatenatedTranscript()` returns the most recent `transcript_correction` event when present (full replacement), otherwise concatenates STT chunks. Stores STT quality delta: `original_length`, `corrected_length`, `similarity_score` (Levenshtein-based, 0–1) in `copilot_transcript_quality`. |

### Post-Visit

| Class | Role |
|---|---|
| `PostVisit/PostVisitSummaryAgent` | After a voice session, calls the LLM to generate a `ProposalSet` (medications, problems, allergies, vitals) from the transcript and doctor-accepted insights. Accepts an optional `$acceptedInsights` array; includes a `[DOCTOR-ACCEPTED IN-VISIT INSIGHTS]` section in the prompt. Retries once on schema violation. Uses "last correction wins" logic for `transcript_correction` events. |
| `PostVisit/PostVisitChartWriter` | Writes doctor-approved proposals to OpenEMR chart tables. Categories: `medication`, `problem`, `allergy` → `lists` table; `vital` → `form_vitals`; `note` → `pnotes`. Each write produces an encrypted audit row via `ChartWriteAuditService`. Used by both post-visit commit and in-visit insight Accept/Edit. |
| `Audit/ChartWriteAuditService` | Logs `proposal`, `approval`, and `write` events to `copilot_chart_audit` with AES-256 encrypted `before_value` / `after_value`. |

### Observability

| Class | Role |
|---|---|
| `Observability/LangfuseObservabilityFactory` | Wires OpenTelemetry OTLP exporter to `cloud.langfuse.com`. Returns `NullObservabilityService` when `COPILOT_LANGFUSE_ENABLED` is off or credentials are missing. |
| `Observability/OpenTelemetryObservabilityService` | OTel-backed implementation; all span attributes are allowlisted to `openemr.copilot.*`, `gen_ai.*`, and exact Langfuse session/user keys. |
| `Observability/LangfuseScoreEmitter` | Posts Langfuse scores directly to `/api/public/scores`; emits 6 scores per trace: `copilot_confidence` (0–100), `copilot_confidence_normalized` (0–1), `copilot_verification_status`, `copilot_used_fallback`, `copilot_doctor_actionability`, and `copilot_helpfulness_band`. |

### Feedback

| Class | Role |
|---|---|
| `Feedback/DoctorEditService` | Persists encrypted `(ai_draft, doctor_final)` pairs into `copilot_doctor_edits` with Levenshtein distance; emits two Langfuse scores per edit. |

### Caching

| Class | Role |
|---|---|
| `Cache/BriefingCache` | MySQL-backed cache keyed by `(pid, SHA-256(evidence), promptVersion)`. TTL: 3600 s full evidence, 900 s thin evidence. |
| `Cache/BriefingPrewarmer` | Background worker that pre-warms briefings for upcoming appointments. |

### SMART-on-FHIR (dormant — feature-flagged off by default)

| Class | Role |
|---|---|
| `Smart/SmartFhirClient` | Outbound SMART-on-FHIR client for EHR sandbox reads; gated by `COPILOT_FHIR_CLIENT_ENABLED`. |
| `Smart/SmartLaunchInitiator` | Builds the SMART authorization redirect. |
| `Smart/SmartCallbackHandler` | Handles the OAuth2 callback and stores the token set. |

---

## Data Flow

### Pre-Visit Briefing

1. Browser calls `clinical_copilot_ajax.php` with `action=session` — returns HMAC token.
2. Browser calls `action=briefing_stream` with token + pid. (Legacy `action=briefing` also handled for backwards compatibility but the live UI uses `briefing_stream` exclusively.)
3. AJAX handler wires `CoPilotService::getBriefingWithProgress()`, which registers an SSE progress callback so SSE `event: progress` messages ("Assembling chart evidence…") stream to the browser before the LLM call completes.
4. `CoPilotSessionManager::validate()` checks HMAC, expiry, and pid binding.
5. `EvidenceSourceFactory` picks the SQL adapter (default); `EvidenceAssembler` fetches 12 slices in one SQL pass per slice.
6. `TokenBudgetAllocator` compresses oversized slices against `COPILOT_CHART_TOKEN_BUDGET` (default 8000 tokens); throws `VerificationBlockedException(CannotAnswer)` if Critical slices alone exceed the budget.
7. `VerificationLayer::verify()` runs 11 rule blocks, produces `VerifiedBundle` with `VerificationStatus` and `ClaimFlag[]`.
8. `PromptRegistry::buildBriefingMessages()` and `getBriefingSchema()` build the JSON-schema-constrained LLM request (controlled by `COPILOT_BRIEFING_JSON_SCHEMA_ENABLED`, default on).
9. `AnthropicClient::complete()` calls the Anthropic Messages API (`https://api.anthropic.com/v1/messages`) with a 45 s timeout. No fallback chain. Structured output uses tool-forcing: the schema is passed as a tool `input_schema` and `tool_choice` forces the model to call it.
10. `PostGenerationValidator` checks the structured output; schema violations fall back to `buildSafeFallbackStructured()`.
11. `BriefingTemplate::render()` produces the 3-section markdown layout (TODAY / ATTENTION / KEY CONTEXT).
12. `BriefingCache::put()` stores the result keyed by evidence hash + prompt version.
13. `LangfuseObservabilityFactory` emits the OTel trace + Langfuse scores; the span carries token counts, model ID, confidence score, and `langfuse.session.id` (never raw chart content).
14. Response JSON includes `briefing` (rendered text), `structured` (JSON payload), `verificationStatus`, `suggestedPatientQuestions`, `clinicianActions`, `confidenceSignal`, and `traceMetadata`.
15. The browser starts a 4-minute heartbeat (`setInterval`, 240,000 ms) that re-POSTs `action=session` to refresh the token silently. The panel's expire timer fires 5 s before the token's stated expiry as a safety grace period.

### In-Visit Voice Scribe

1. Physician clicks **Start Session** → consent dialog → `action=session_record_start` creates a `copilot_session` row (`mode=persisted`) and returns a UUID used for all subsequent writes (Langfuse span: `clinical_copilot.session.start`).
2. Two parallel STT paths run for the duration of the session:
   - **Web Speech API** (live display): browser-local transcription; each final result appended to `CP._sessionText` and shown in the transcript panel. Final chunks POSTed as `action=session_record_event` (`event_type=final`) → `copilot_transcript_event`.
   - **MediaRecorder + Whisper** (high-fidelity persistence): 5-second audio chunks uploaded via `action=session_record_audio_chunk`; `OpenAIWhisperSttService` transcribes each chunk (Langfuse span: `clinical_copilot.voice_scribe.stt_chunk`). Result stored as `event_type=audio_chunk_transcribed`. Whisper vocabulary prompt pre-seeded with patient's active medications, problems, and allergies from the briefing for improved accuracy. Returned text updates `CP._sessionText`.
3. Every 60 s, `action=session_record_generate_insights` calls `InsightGenerator::generate()` on the current `getConcatenatedTranscript()` output (Anthropic LLM, Langfuse span: `clinical_copilot.voice_scribe.insight`); output capped at 5 cards. Each insight stored as `event_type=insight_generated` + a `copilot_insight_review` row (`pending`). Every 5 s, `action=session_record_load` refreshes the insight rail UI.
4. Doctor reviews each insight card (Accept / Edit / Dismiss) → `action=session_record_review` updates `copilot_insight_review.review_status` (Langfuse span: `clinical_copilot.voice_scribe.insight_review`). Edit-distance and outcome telemetry posted as Langfuse scores (`copilot_doctor_edit_outcome`, `copilot_doctor_edit_distance`). Evidence-quote substring guard: `evidence_quote` must be a literal substring of the persisted transcript. **On Accept/Edit**: if the insight has a `chart_target`, `PostVisitChartWriter::commitProposal()` fires immediately; the response includes `chart_section` (`stats` or `pnotes`) so the UI calls `placeHtml()` to refresh that section live. A `copilot_insight_chart_write` score (1.0/0.0) is emitted to Langfuse. Card fades out after a successful write. Destination badge (e.g. `→ Problems`) shown on each card before review. Empty rail state: *"Chart session updates will surface here as conversation unfolds."*
5. **Optional — transcript correction:** Doctor clicks **Edit** in the transcript panel, corrects Whisper errors in the textarea, then clicks **Save** → `action=session_record_event` with `event_type=transcript_correction` (full replacement text). All subsequent `getConcatenatedTranscript()` calls — including insight generation and post-visit summary — return the corrected version. Works during an active session and after session close.
6. 30-minute hard cap enforced client-side; `_sessionStop()` fires automatically at 30 min.
7. **Stop Session** → `action=session_record_close` sets `copilot_session.status=completed` and `ended_at_utc` (Langfuse span: `clinical_copilot.session.end`).

### Post-Visit Review

1. Immediately after session close, `action=summarize_visit` is called with `session_id` + `workflow_session_id`.
2. The AJAX handler queries `copilot_insight_review` (joined to `copilot_transcript_event`) for all `accepted`/`edited` insight cards from the session. These are decrypted and passed to `PostVisitSummaryAgent::summarizeVisit()` as `$acceptedInsights`.
3. `PostVisitSummaryAgent` fetches the transcript via `fetchTranscript()`: if any `transcript_correction` event exists for the session, the most recent one is used (full replacement); otherwise STT chunks are concatenated. Chart context is assembled in parallel.
4. `PostVisitSummaryPrompt::build()` constructs the LLM prompt with four input sections: `[CHART CONTEXT]`, `[BRIEFING SUGGESTED QUESTIONS]`, `[DOCTOR-ACCEPTED IN-VISIT INSIGHTS]` (the validated insight cards), and `[VISIT TRANSCRIPT]`. The system prompt instructs the LLM to treat accepted insights as high-confidence evidence.
5. Anthropic LLM returns a `ProposalSet`; validated against schema 1.0.0 (one retry on violation). Each proposal: `category` (`medication | problem | allergy | vital`), `operation` (`add | modify | discontinue`), `rationale`, `evidence_quote`, typed `fields`.
6. Doctor reviews proposals in the panel (Accept / Edit / Reject) → `action=proposal_review`.
7. Doctor clicks **Commit Accepted Updates** → browser `confirm()` → `action=chart_commit` → `PostVisitChartWriter::commitProposalSet()` writes to the appropriate OpenEMR chart table (Langfuse span: `clinical_copilot.post_visit.chart_commit`); encrypted audit row written to `copilot_chart_audit`.

---

## Database Tables

All tables use `CREATE TABLE IF NOT EXISTS` and are safe to re-run.

| Table | Schema file | Purpose |
|---|---|---|
| `copilot_session` | `sql/copilot_session.sql` | Voice/scribe session lifecycle (`id` UUID, `pid`, `user_id`, `mode`, `status`, timestamps). |
| `copilot_transcript_event` | `sql/copilot_session.sql` (base) + `sql/copilot_voice_scribe.sql` (ALTER) | Append-only event stream; `event_type` ENUM: `interim`, `final`, `audio_chunk_transcribed`, `insight_generated`, `injected_test`, `transcript_correction`. A `transcript_correction` row is a full replacement — `getConcatenatedTranscript()` returns the most recent one when present. |
| `copilot_insight_review` | `sql/copilot_voice_scribe.sql` | One row per insight card; tracks `review_status` (`pending → accepted | edited | dismissed`), `edited_text` (encrypted), `applied_to_chart`. |
| `copilot_proposal_review` | `sql/copilot_proposal_review.sql` | Doctor review decisions for post-visit `ProposalSet` proposals; `doctor_edited_fields_json` stores edited field values. |
| `copilot_chart_audit` | `sql/copilot_chart_audit.sql` | Immutable audit log for AI-driven chart writes; `event_type` ENUM `proposal | approval | write`; `before_value` / `after_value` are AES-256 encrypted JSON. |
| `copilot_doctor_edits` | `sql/copilot_doctor_edits.sql` | Closed-loop edit deltas: encrypted `ai_draft` + `doctor_final`, `outcome` enum, `levenshtein` distance, `surface` enum, `model_id`, `prompt_version`. |
| `copilot_transcript_quality` | `sql/copilot_transcript_quality.sql` | STT quality delta per session: `original_length`, `corrected_length`, `similarity_score` (0–1 Levenshtein ratio). One row per session, upserted on save. |
| `copilot_briefing_cache` | (auto-created by `BriefingCache`) | LLM briefing cache keyed by `(pid, evidence_hash, prompt_version)`; lazy-created on first write. |

---

## Environment Variables

### Required

| Variable | Purpose |
|---|---|
| `COPILOT_SESSION_KEY` | HMAC signing key for co-pilot session tokens. Controller refuses to boot if absent. |
| `ANTHROPIC_API_KEY` | API key for Anthropic direct API calls (`https://api.anthropic.com/v1/messages`). |

### LLM Configuration

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_MODEL` | `claude-sonnet-4-6` | Anthropic model ID. Normalised on load: `anthropic/` prefix stripped, `.` replaced with `-`. Old values like `anthropic/claude-sonnet-4.6` continue to work. |
| `COPILOT_LLM_BASE_URL` | (empty — uses Anthropic direct) | Override the Anthropic API base URL (e.g., a proxy); appends `/messages` automatically. |
| `COPILOT_BRIEFING_JSON_SCHEMA_ENABLED` | `1` (on) | When on, briefing uses JSON-schema-constrained generation; set to `0` to revert to free-prose path. |
| `COPILOT_CHART_TOKEN_BUDGET` | `8000` | Token budget for the evidence bundle; slices are compressed in tier order when exceeded. |

### Session

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_SESSION_TTL_SECONDS` | `3600` | Co-pilot token lifetime in seconds (range 60–7200). |

### Evidence Source

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_EVIDENCE_SOURCE` | `sql` | Evidence adapter: `sql` (default), `fhir`, or `hybrid`. FHIR/Hybrid are dormant infrastructure. |
| `COPILOT_FHIR_CLIENT_ENABLED` | `0` | Enables the outbound SMART-on-FHIR client for the FHIR evidence adapter. |

### SMART-on-FHIR (used only when `COPILOT_FHIR_CLIENT_ENABLED=1`)

| Variable | Purpose |
|---|---|
| `COPILOT_SMART_REDIRECT_URI` | Absolute URL of the SMART OAuth2 callback handler. |
| `COPILOT_SMART_ALLOWED_ISS` | Comma-separated allowlist of permitted EHR issuer URLs. |
| `COPILOT_SMART_SCOPES` | Space-separated SMART scope string (default includes Patient read scopes). |
| `COPILOT_SMART_CLIENT_ID_<SLUG>` | Per-issuer client ID (slug = upper-cased, slugified iss URL). |
| `COPILOT_SMART_CLIENT_SECRET_<SLUG>` | Per-issuer client secret. |

### Voice Scribe / STT

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_VOICE_SCRIBE_ENABLED` | `0` | Set to `1` to enable the MediaRecorder + Whisper high-fidelity STT path. The Web Speech API live-display path is always active regardless of this flag. |
| `COPILOT_STT_PROVIDER` | `openai` | STT backend: `openai` (Whisper) or `fake` (deterministic fixture). |
| `COPILOT_STT_API_KEY` | — | OpenAI API key for Whisper STT. Falls back to `FakeSttService` when absent. |
| `COPILOT_STT_MODEL` | `whisper-1` | Whisper model name. |

### Observability (Langfuse)

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_LANGFUSE_ENABLED` | `0` (off) | Must be explicitly set to `1`/`true`/`yes`/`on` to enable tracing. No auto-enable on key presence. |
| `LANGFUSE_PUBLIC_KEY` | — | Langfuse project public key. |
| `LANGFUSE_SECRET_KEY` | — | Langfuse project secret key. |
| `LANGFUSE_HOST` | `https://cloud.langfuse.com` | Langfuse host (override for self-hosted or HIPAA tier). |
| `LANGFUSE_OTEL_ENDPOINT` | (derived from `LANGFUSE_HOST`) | Explicit OTLP endpoint override. |
| `LANGFUSE_SCORES_ENDPOINT` | (derived from `LANGFUSE_HOST`) | Explicit scores API endpoint override. |
| `COPILOT_OBSERVABILITY_SERVICE_NAME` | `openemr-clinical-copilot` | `service.name` attribute on OTel spans. |
| `COPILOT_OBSERVABILITY_ENVIRONMENT` | — | `deployment.environment` attribute (e.g., `production`, `staging`). |
| `COPILOT_LANGFUSE_TIMEOUT_SECONDS` | `5.0` | HTTP timeout for Langfuse OTLP export. |
| `COPILOT_DEBUG_OBSERVABILITY` | `0` | When on, logs the observability class name and resolved endpoint on each request. |

### Batch Span Processor Tuning

| Variable | Default | Purpose |
|---|---|---|
| `COPILOT_OTEL_BATCH_SCHEDULE_DELAY_MS` | `500` | OTel BatchSpanProcessor schedule delay. |
| `COPILOT_OTEL_BATCH_MAX_QUEUE_SIZE` | `2048` | Maximum span queue size. |
| `COPILOT_OTEL_BATCH_MAX_EXPORT_BATCH_SIZE` | `512` | Maximum export batch size. |
| `COPILOT_OTEL_BATCH_EXPORT_TIMEOUT_MS` | `30000` | Export timeout per batch. |

### Session Persistence (Railway)

| Variable | Purpose |
|---|---|
| `REDIS_URL` | Auto-injected by Railway after `railway add --database redis`. When present, `SessionUtil` routes PHP sessions through `RedisUrlSessionHandlerFactory` instead of the filesystem. |

---

## Testing

### Isolated Unit Tests (no Docker, no database)

62 test files under `tests/Tests/Isolated/ClinicalCoPilot/` cover:

- `VerificationLayer` — all 11 rule blocks with fixture EvidenceBundles.
- `PostGenerationValidator` — all 13 rules; structured and free-prose paths.
- `VoiceScribeService` — evidence-quote guard, review state transitions, transcript concatenation.
- `InsightGenerator` — schema validation, card-count cap, kind allowlist.
- `PostVisitSummaryAgent` — schema validation, retry on first-pass failure, empty-transcript fallback.
- `BriefingTemplate` — 3-section rendering, empty-section determinism.
- `BriefingPrewarmer` — rate-limiter gate, upcoming-appointment check.
- `LangfuseScoreEmitter` — HTTP payload shape, credential injection.
- `TelemetryAllowlist` — no `openemr.copilot.*` key leaks PHI.
- SMART-on-FHIR components — `SmartFhirClient`, `SmartCallbackHandler`, `SmartIdTokenVerifier`, token store, discovery cache.
- `AudioBytesNeverPersistedTest` — hard contract that raw audio bytes never reach a write path.

Run with:

```bash
composer phpunit-isolated
```

### E2E Tests (Panther + Selenium, requires Docker)

`tests/Tests/E2e/ClinicalCoPilot/CoPilotPanelTest.php` uses Symfony Panther + Chromium via the Selenium service in `docker/development-easy/docker-compose.yml`. It covers:

- Happy path: co-pilot button visible, session issued, briefing rendered.
- Sad path: error state UI and expiry state UI exist and contain expected elements.
- Golden dataset (10 patients seeded by `docker/copilot-start.sh`): Jane Doe (penicillin allergy, diabetes, HTN), John Doe (minimal data, no-fabrication guard), Maria Garcia (NSAID/aspirin allergy, asthma/GERD/HTN), Robert Chen (lisinopril angioedema, post-MI/afib/CKD), Sarah Williams (gestational DM, TMP-SMX allergy), David Johnson (T1DM/celiac, penicillin allergy), Patricia Lee (RA/osteoporosis, methotrexate monitoring), Michael Brown (COPD/CHF/depression, cephalosporin anaphylaxis), Jennifer White (migraine/fibromyalgia, codeine/tramadol allergy), James Davis (prostate cancer surveillance).
- Doctor-value contract: every patient yields a non-empty briefing and at least one action signal.
- CSRF token flow (restored `$session` parameter in `collectCsrfToken` — previously broken as `$sessionOrSubject`, affected 474 callers).

Run with (from `docker/development-easy/`):

```bash
docker compose exec openemr /root/devtools e2e-test
```

### Integration Tests

`tests/Tests/ClinicalCoPilot/CoPilotApiIntegrationTest.php` exercises the REST controller against the live Docker database. Auth tests confirm 401 denial on the REST path; the AJAX path is the primary production path and is covered by E2E.

`tests/Tests/Integration/ClinicalCoPilot/Evidence/DualAdapterParityTest.php` pins field-level parity between the SQL and FHIR evidence adapters on registered (non-lossy) fields.

---

## Docker / Railway Deployment

The production image layers only co-pilot source files on top of `openemr/openemr:latest`. No npm/gulp; Composer adds only the OTel packages additively (`composer require`, never `composer install`).

### Schema bootstrapping (automatic on every boot)

All five copilot SQL files are copied into `/copilot-sql/` in the image. `copilot-start.sh` calls `apply_copilot_schema()` on **every container boot** — not just first boot. Every file uses `CREATE TABLE IF NOT EXISTS` and idempotent `ALTER TABLE … MODIFY ENUM(…)`, so re-running against an existing database is safe.

Files applied in order:

1. `sql/copilot_session.sql` — base `copilot_session` + `copilot_transcript_event` tables
2. `sql/copilot_voice_scribe.sql` — extends `event_type` ENUM, creates `copilot_insight_review`
3. `sql/copilot_chart_audit.sql` — immutable audit log
4. `sql/copilot_proposal_review.sql` — proposal review tracking
5. `sql/copilot_doctor_edits.sql` — edit-delta feedback

### Adding a new table or ENUM value

1. Add the DDL to the appropriate `sql/copilot_*.sql` file using `IF NOT EXISTS` or idempotent `MODIFY ENUM(…)`.
2. Mirror any new event-type constants in `TranscriptPersistenceService::VALID_EVENT_TYPES`.
3. The next Railway deploy applies the migration automatically via `apply_copilot_schema()`.

---

## Langfuse Spans

All LLM calls and key I/O paths emit OTel spans. Langfuse classifies a span as a **Generation** (with cost inference) when `gen_ai.usage.prompt_tokens` + `gen_ai.usage.completion_tokens` + `gen_ai.request.model` are present. These attributes are always set **inside** the trace callback (before `return $resp`) so they land on the open span.

| Span name | Trigger | Key attributes |
|---|---|---|
| `clinical_copilot.session.start` | `session_record_start` | `request_type=session_start` |
| `clinical_copilot.session.end` | `session_record_close` | `request_type=session_end`, `close_status` |
| `clinical_copilot.voice_scribe.stt_chunk` | `session_record_audio_chunk` | `request_type=stt_chunk`, `chunk_seq`, `whisper_prompt_len` |
| `clinical_copilot.voice_scribe.insight` | `session_record_generate_insights` | `gen_ai.*` token counts, `estimated_cost_usd`, `insight.generated_count` |
| `clinical_copilot.voice_scribe.insight_review` | `session_record_review` | `review_action`, `insight_event_id` |
| `clinical_copilot.briefing` | `briefing` / `briefing_stream` | `gen_ai.*` token counts, `estimated_cost_usd`, `verification_status` |
| `clinical_copilot.clarify` | `clarify` | `gen_ai.*` token counts |
| `clinical_copilot.post_visit.summarize` | `summarize_visit` | `proposal_count`, `proposal_categories`, `evidence_source` |
| `clinical_copilot.post_visit.llm.complete` | LLM call inside summarize | `gen_ai.*` token counts, `gen_ai.system=anthropic` |
| `clinical_copilot.post_visit.llm.retry` | Schema-violation retry | `gen_ai.*` token counts, `gen_ai.system=anthropic` |
| `clinical_copilot.post_visit.chart_commit` | `chart_commit` | `proposals_count` |
