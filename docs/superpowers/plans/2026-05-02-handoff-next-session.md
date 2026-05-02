# Clinical Co-Pilot — Next-Session Handoff

> **For agentic workers:** This document is a verified-state snapshot and pending-work brief for the next orchestrator session on the Clinical Co-Pilot MVP. Read it fully before doing anything. Do NOT re-execute completed work.

---

## 1 · What Was Completed This Session

All changes are on branch `feature/clinical-copilot-mvp-clean`, pushed to the `gracehuang` GitLab remote (auto-deploys to Railway).

| Commit | What it does |
|---|---|
| `68e30e3` | E2E: increase cp-launch-btn + session timeouts for Railway latency |
| `edd47a47` | E2E: native DOM fallback after CP._transitionTo for reliable hidden check |
| `33ed410` | E2E: protect all 10 persona patients from purge + auto-load Railway env |
| `f915ba11` | E2E: atomic error-state check to prevent timer race on cp-error-msg |
| `2a753f41` | Post-visit: no duplicate proposals msg, confirm modal, icon tooltips |
| `0c007bb4` | Icon tooltips: correct tier text after fact-check |
| `5d96680` | Voice scribe: 30-min session cap + Whisper vocabulary biasing |
| `db1ede5` | Patient question ⓘ reason tooltip (grounded in chart evidence) |
| `611144a` | **Anthropic API migration** — replaces OpenRouter throughout (THIS SESSION) |

### Verification checklist for completed work

Run this after every Railway deploy to confirm nothing regressed:

```bash
# From docker/development-easy/ with Selenium up
docker compose exec openemr /root/devtools e2e-test 2>&1 | tail -30
```

Expected: **15/15 pass, 0 errors, 6 skip** (skips = persona patients not yet seeded on Railway; will auto-resolve after next Railway reboot applies the expanded `$goldenPubpids` in `docker/copilot-start.sh`).

If E2E fails:
- `docker compose restart selenium` — Selenium may be healthy-but-not-ready
- Check Railway env vars: `railway variables` must include `ANTHROPIC_API_KEY`, `COPILOT_SESSION_KEY`, `COPILOT_VOICE_SCRIBE_ENABLED=1`, `COPILOT_STT_API_KEY`, `COPILOT_BRIEFING_JSON_SCHEMA_ENABLED=1`

---

## 2 · Active Environment Variables on Railway

| Variable | Value / Note |
|---|---|
| `ANTHROPIC_API_KEY` | Set this session (user logged in and set it) |
| `COPILOT_MODEL` | `anthropic/claude-sonnet-4.6` (still works — AnthropicClient normalises it to `claude-sonnet-4-6`) |
| `COPILOT_SESSION_KEY` | Required — must be set or all endpoints return 503 |
| `COPILOT_BRIEFING_JSON_SCHEMA_ENABLED` | `1` (fixed this session — was 0, caused raw markdown) |
| `COPILOT_VOICE_SCRIBE_ENABLED` | `1` |
| `COPILOT_STT_API_KEY` | OpenAI key for Whisper |
| `COPILOT_LLM_BASE_URL` | Empty (uses Anthropic direct) |
| `OPENROUTER_API_KEY` | Can be removed — no longer read by any code |

**CRITICAL:** If any API keys were exposed in plaintext during conversation, rotate them immediately at:
- Anthropic: https://console.anthropic.com/settings/keys
- OpenAI: https://platform.openai.com/api-keys

---

## 3 · Primary Pending Task: Langfuse Gap Coverage

Five LLM/API call paths currently have **zero Langfuse tracing**. The audit was done; implementation was not.

### 3a · InsightGenerator LLM call

**File:** `src/ClinicalCoPilot/Recording/InsightGenerator.php`

The `generate()` method calls `$this->llmClient->complete($messages)` at line ~75 with no span wrapper. Inject `ObservabilityServiceInterface` into the constructor (the ajax file already has an instance) and wrap the call:

```php
$response = $this->observability->trace(
    'clinical_copilot.voice_scribe.insight',
    fn() => $this->llmClient->complete($messages),
    [
        'openemr.copilot.request_type'  => 'insight_generation',
        'openemr.copilot.input_tokens'  => 0, // updated after call
    ],
    0,
);
// after: emit token count as span attribute
```

### 3b · Whisper STT per-chunk span

**File:** `interface/patient_file/summary/clinical_copilot_ajax.php`, case `session_record_audio_chunk` (~line 460)

Wrap `$stt->transcribe(...)` in an observability span:

```php
$sttResult = $observability->trace(
    'clinical_copilot.voice_scribe.stt_chunk',
    fn() => $stt->transcribe($audioBytes, $mimeType, 'en', $whisperPrompt),
    [
        'openemr.copilot.request_type' => 'stt_chunk',
        'openemr.copilot.chunk_index'  => $chunkIndex,
    ],
    0,
);
```

### 3c · chart_commit span

**File:** `src/ClinicalCoPilot/PostVisit/PostVisitChartWriter.php`

The `commitProposals()` method does chart writes with no span. Inject observability and wrap the loop.

Span name: `clinical_copilot.post_visit.chart_commit`
Attribute: `openemr.copilot.request_type = 'chart_commit'`, `openemr.copilot.proposals_count = N`

### 3d · Session start/stop spans

**File:** `src/ClinicalCoPilot/Session/CoPilotSessionManager.php`

`issueToken()` and any session-close path should emit:
- `clinical_copilot.session.start` — with `openemr.copilot.request_type = 'session_start'`
- `clinical_copilot.session.end` — with `openemr.copilot.request_type = 'session_end'`

### 3e · Insight review operations

**File:** `interface/patient_file/summary/clinical_copilot_ajax.php`, cases `insight_accept`, `insight_edit`, `insight_dismiss`

Each case does a DB write. Wrap each in a span:
- `clinical_copilot.voice_scribe.insight_review`
- Attribute: `openemr.copilot.review_action = 'accept'|'edit'|'dismiss'`

---

## 4 · Secondary Pending Task: E2E Skipped Persona Tests

6 golden-patient tests are currently skipped because `copilot-start.sh` only protected 2 patients at the time the last Railway deploy ran. The fix is committed (commit `33ed410`), but it only takes effect when the Railway container reboots (so `copilot-start.sh` runs again with the full 10-patient list).

**Action:** Trigger a Railway service restart:
```bash
railway service restart   # or redeploy from dashboard
```

After that, re-run the E2E suite. All 21 tests should pass (0 skip).

---

## 5 · How to Verify This Session's Work

### Anthropic API is live

1. Open Railway app → patient summary for any golden patient
2. Click "Start Session" in the Co-Pilot panel
3. Wait for briefing to load (10–20s)
4. Confirm briefing renders structured cards (not raw `###` markdown)
5. In Langfuse: a `clinical_copilot.briefing` trace should appear with `estimated_cost_usd > 0`

If cost is still null: check that `ANTHROPIC_API_KEY` is set and the `AnthropicClient` path is being hit (not the mock path — mock requires `apiKey === 'mock-key'`).

### Whisper vocabulary biasing

1. Start a voice session with a patient who has active medications
2. Speak the medication name clearly
3. In the transcript, confirm the medication name is spelled correctly
4. In Langfuse: `clinical_copilot.voice_scribe.stt_chunk` spans (once implemented) should show `whisper_prompt_len > 0`

### ⓘ reason tooltips

1. Open briefing for any patient
2. In "Suggested Patient Questions" section, click the ⓘ button next to a question
3. Confirm a greyed-out reason card expands below the question
4. Click again to collapse

### Post-visit confirm modal

1. Navigate to post-visit review with pending proposals
2. Click "Commit to Chart"
3. Confirm a browser `confirm()` dialog appears with proposal count
4. Cancel — verify no commit happens
5. Accept — verify proposals are committed and UI shows "Review complete."

---

## 6 · Architecture Changes Needed in ARCHITECTURE.md

Do NOT update ARCHITECTURE.md until the E2E suite passes 21/21 with 0 skips. Then update the LLM Provider section:

```markdown
**LLM Provider:** Anthropic direct (`https://api.anthropic.com/v1/messages`)
- Model: `claude-sonnet-4-6` (normalised from `COPILOT_MODEL` env var)
- Structured output: tool-forcing with `tool_choice: {type: tool, name: <schema_name>}`
- Cost: deterministic, calculated from token counts × $3/$15 per MTok (input/output)
- Auth: `x-api-key` header + `anthropic-version: 2023-06-01`
- No fallback chain (single provider, no OpenRouter proxy)
```

Remove the OpenRouter section entirely.

---

## 7 · Sub-Agent Dispatch Plan

If using subagent-driven-development for the Langfuse gap work, here is the recommended dispatch order (Tasks 3a–3e above):

1. **Task L1 (Sonnet):** Instrument `InsightGenerator` — inject `ObservabilityServiceInterface`, add `clinical_copilot.voice_scribe.insight` span. Files: `InsightGenerator.php`, ajax file (update construction). ~2 files.

2. **Task L2 (Sonnet):** Add Whisper STT per-chunk span in ajax `session_record_audio_chunk` case. 1 file.

3. **Task L3 (Sonnet):** Add `chart_commit` span to `PostVisitChartWriter.php`. 1 file.

4. **Task L4 (Sonnet):** Add session start/stop spans to `CoPilotSessionManager.php`. 1 file.

5. **Task L5 (Sonnet):** Add insight review spans to the 3 ajax cases. 1 file.

Each task: implement → isolated PHPUnit check → commit. No Docker needed for the span changes (they're additive and the observability service has a `NullObservabilityService` fallback for tests).

---

## 8 · Key File Map

| File | Role |
|---|---|
| `src/ClinicalCoPilot/Llm/AnthropicClient.php` | NEW — Anthropic Messages API client |
| `src/ClinicalCoPilot/Llm/OpenRouterClient.php` | KEPT for reference — no longer wired |
| `src/ClinicalCoPilot/Service/CoPilotService.php` | Briefing orchestrator; type: `AnthropicClient` |
| `interface/patient_file/summary/clinical_copilot_ajax.php` | AJAX handler; reads `ANTHROPIC_API_KEY` |
| `templates/patient/copilot/panel.html.twig` | UI — all frontend logic here |
| `src/ClinicalCoPilot/Verification/VerificationLayer.php` | Deterministic claim flags |
| `src/ClinicalCoPilot/Verification/VerifiedBundle.php` | Bundle + `suggestedPatientQuestions()` |
| `src/ClinicalCoPilot/Recording/InsightGenerator.php` | In-visit insight cards (needs Langfuse) |
| `src/ClinicalCoPilot/PostVisit/PostVisitChartWriter.php` | Chart commit (needs Langfuse) |
| `src/ClinicalCoPilot/Session/CoPilotSessionManager.php` | Token issuance (needs Langfuse) |
| `docker/copilot-start.sh` | Boot seed/purge — now protects all 10 personas |
| `tests/Tests/E2e/ClinicalCoPilot/CoPilotPanelTest.php` | 21-test E2E suite |

---

*Generated 2026-05-02. Commit at time of writing: `611144aec`.*
