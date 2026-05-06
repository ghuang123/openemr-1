# Co-Pilot Drawer — Behavior + Technical Implementation Map

**Source of truth:** `templates/patient/copilot/panel.html.twig` + `interface/patient_file/summary/clinical_copilot_ajax.php` + `src/ClinicalCoPilot/**/*.php` on local `main @ 6b42cc60a`.

**Why this exists:** Per memory `feedback_behavior_and_tech_parallel_first`, before any redesign or refactor, every state / event / round-trip / persistence / span gets mapped — then the redesign elements get a 1:1 line in this doc, not on top of it.

---

## 1. Drawer state machine

The drawer is one `.cp-root` overlay with 5 mutually-exclusive states inside `#cp-panel-body`. Transitions are triggered by `CP._transitionTo(name)` (one of `pregen | loading | error | expired | briefed`).

```mermaid
stateDiagram-v2
    [*] --> pregen: drawer opens
    pregen --> loading: user clicks "Generate Briefing"
    loading --> briefed: briefing response success
    loading --> error: briefing error / verification blocked
    error --> loading: user clicks Retry
    pregen --> expired: session token expires
    loading --> expired: session token expires mid-flight
    briefed --> expired: heartbeat detects expired
    expired --> pregen: user clicks "Re-open session"
    briefed --> [*]: user clicks ✕ (close)
```

| State | Open ⇒ | Closes ⇒ | Visible markup | Doctor sees |
|---|---|---|---|---|
| `cp-state-pregen` | drawer opens, briefing not yet generated | `_startBriefing()` advances to loading | `.cp-pregen` heading + `Generate Briefing` button | "Pre-Visit Briefing — generates a chart-grounded clinical summary" |
| `cp-state-loading` | `_startBriefing()` POSTs `/briefing` | success → briefed; error → error | `.cp-spinner` + `#cp-loading-msg` aria-live | "Assembling chart evidence…" |
| `cp-state-error` | any uncaught exception or non-200 from briefing | Retry → loading | `.cp-error` + `#cp-error-msg` + `Retry` | error text from server |
| `cp-state-expired` | session token expired (heartbeat or response 401) | "Re-open session" → pregen + `_renewSession()` | `.cp-expired` + `Re-open session` | "This session has expired. Close and re-open the panel to start a new one." |
| `cp-state-briefed` | briefing success | drawer close | **10 surfaces** (next section) | full pre-visit surface |

`#cp-postvisit-review-section` lives INSIDE `cp-state-briefed` but is gated separately — visible only when post-visit review is invoked.

---

## 2. `cp-state-briefed` — the 10 surfaces (in DOM order)

This is where the entire redesign happens. Every surface listed here is currently **stacked vertically inside one big div**. The redesign splits surfaces 1–5 into the **Ask** and **Briefing** tabs, and leaves 6–10 (the voice-scribe / post-visit workflows) without a clear home in the new design — that's a real gap to call out.

| # | Surface | DOM id / class | What it does | Triggered when |
|---|---|---|---|---|
| 1 | **Trust rail** | `.cp-trust-rail` (status badge + freshness badge + confidence badge + rationale + trace meta) | Shows verification status / confidence / freshness for the current briefing | always visible while briefed; populated by `_renderConfidence`, `_renderFreshness`, `_renderTraceMeta` |
| 2 | **Sources sub-panel (V8c)** | `#cp-sources` | Lists retrieved chart sources + extraction badges + fact chips | populated on drawer open via `list_sources` AJAX (`copilot-sources.js`); separate from briefing |
| 3 | **Pre-Visit Briefing** | `#cp-briefing-text` (`.cp-briefing-text` aria-live) | Renders the structured briefing payload (today/attention/key_context cards) OR free-prose fallback | populated by `_renderBriefingUi(BriefingResponse)` after briefing success |
| 4 | **Patient Questions card** | `#cp-patient-questions-card` → `#cp-patient-questions-list` + `#cp-patient-questions-more` | Verifier-suggested patient questions, sorted critical→urgent→standard | populated by `_renderActionLists` from `BriefingResponse.suggested_patient_questions` |
| 5 | **Clinician Actions card** | `#cp-clinician-actions-card` → `#cp-clinician-actions-list` + `#cp-clinician-actions-more` | Validator-derived chart-update prompts (only when validator caught violations) | populated by `_renderActionLists` from `BriefingResponse.clinician_actions`. Per-action edit/done/discard buttons gated on `cpEditDeltaEnabled` |
| 6 | **Ask a Chart Question** section | `.cp-clarify-section` containing: `#cp-followup-presets`, `#cp-clarify-log`, `#cp-clarify-loading-row`, `#cp-clarify-form` (with `#cp-clarify-input`, `#cp-clarify-submit`, `#cp-char-hint`, `#cp-clarify-qtype`) | Free-form clarify Q&A; presets are populated by `_renderActionList` mapping `suggested_patient_questions[]` → `.cp-followup-chip` | always visible while briefed |
| 7 | **Session Transcript** | `#cp-transcript-section` (`#cp-transcript`, edit btn, save/cancel btns, edit area) | Voice-scribe live transcript display + correction-edit flow | shown when voice scribe session is active or completed; controlled by `_sessionStart` / `_sessionStop` |
| 8 | **Insight rail** | `#cp-insight-rail` (`#cp-insight-list`, `#cp-insight-empty`, `#cp-insight-rail-poll`) | In-visit insights generated every 60s during a voice-scribe session | shown during/after voice-scribe; populated by `_renderInsights` from `_voiceLoadInsights` polling |
| 9 | **Live Q&A section** | `#cp-live-qa-section` (`#cp-live-qa-meta`, `#cp-qa-answers`) | Voice-driven chart questions with thumb-up/down review chips | shown during a voice-scribe session; populated by `_upsertLiveQueryCard` after `session_live_query` POST |
| 10 | **QA session feedback** | `#cp-qa-session-feedback` (note textarea + save button + status) | Post-session text feedback covering the whole live-Q&A run | shown after voice scribe ends |
| 11 | **Post-visit review section** | `#cp-postvisit-review-section` (header, body, list, commit button) | Insight review + chart-commit workflow after the visit. Currently `hidden` AND `style="display: none !important;"` — possibly disabled feature flag | gated on review-mode entry via `_enterLiveQaReviewMode` |

Plus the **Citation Modal** (`#cp-citation-modal`) at the bottom of the file — the V8i PDF bbox modal for source citations — outside the panel but launched from `#cp-sources`.

---

## 3. Event handlers (delegated + direct)

All bindings in `CP._bindEvents` (called once on init). Source: panel.html.twig:2549–2700.

| Trigger | Handler | What it does |
|---|---|---|
| `#cp-launch-btn` click | `CP.open()` | open drawer, issue session, transition to pregen |
| `#cp-overlay` click | `CP.close()` | close drawer |
| `#cp-close-btn` click | `CP.close()` | close drawer |
| `#cp-generate-btn` click | `CP._startBriefing()` | POST briefing, transition pregen→loading |
| `#cp-retry-btn` click | `CP._retry()` | re-run briefing from error |
| `#cp-renew-btn` click | `CP._renewSession()` | re-issue session token |
| `#cp-clarify-input` input | inline | char count + clear `#cp-clarify-qtype` |
| `#cp-clarify-form` submit | `CP._sendClarify(q)` | POST clarify, append to log |
| Esc keydown (`.copilot`) | `CP.close()` if not idle | close drawer |
| **`.cp-tab` click** (`.copilot`, NEW) | `CP._setActiveTab(name)` | toggle Ask/Briefing tabpanels |
| `#cp-session-btn` click | `CP._toggleSession()` | start/stop voice scribe |
| `#cp-followup-presets` `.cp-followup-chip` click | `CP._sendClarify(q)` with question_type | preset → clarify with starter_kind |
| `#cp-review-list .cp-review-accept` | `CP._reviewProposalAction('accepted')` | post-visit insight accept |
| `#cp-review-list .cp-review-reject` | `CP._reviewProposalAction('rejected')` | post-visit insight reject |
| `#cp-review-list .cp-review-edit-toggle` | open inline edit | post-visit insight edit |
| `#cp-review-list .cp-review-edit-cancel` | exit edit | discard edit |
| `#cp-review-list .cp-review-edit-save` | `CP._submitEditedProposal` | save edit |
| `#cp-review-commit-btn` click | `CP._commitReviewedProposals` | finalize chart commit |
| `#cp-patient-questions-more` click | `CP._toggleActionList` | expand/collapse list |
| `#cp-clinician-actions-more` click | `CP._toggleActionList` | expand/collapse list |
| `#cp-clinician-actions-list .cp-action-btn--edit` | `CP._postActionEdit` (mode=edit) | record per-action edit delta |
| `.cp-action-btn--done` | `CP._postActionEdit` (mode=done) | mark action done |
| `.cp-action-btn--discard` | `CP._postActionEdit` (mode=discard) | discard action |
| `#cp-transcript-edit-btn` | `CP._openTranscriptEdit` | open transcript edit area |
| `#cp-transcript-save-btn` | `CP._saveTranscriptEdit` | persist correction |
| `#cp-transcript-cancel-btn` | `CP._cancelTranscriptEdit` | exit edit |
| `#cp-qa-answers .cp-qa-thumb` | `CP._submitLiveQueryReview('up'/'down')` | review live-Q&A answer |
| `#cp-qa-answers .cp-qa-reason-btn` | inline | open reason text area |
| `#cp-qa-session-feedback-save` | `CP._saveLiveQuerySessionFeedback` | save session feedback |
| `#cp-panel` keydown | inline (focus trap / shortcut handler) | tab navigation |

### Auto-fired (timers / observers)

| Source | Cadence | Action |
|---|---|---|
| `setInterval` heartbeat | every 240s (4min) | `CP._refreshSession()` to keep token alive |
| `setInterval` session timer | every 1s during voice scribe | update `#cp-session-timer` |
| `MediaRecorder.timeslice` | every 5s during voice scribe | flush a chunk → `session_record_audio_chunk` |
| `setInterval` insight poll | every 60s during voice scribe | `_voiceGenerateInsights` (LLM) |
| `setInterval` insight load | every 5s during voice scribe | `_voiceLoadInsights` (DB poll) |
| `setTimeout` 30-min cap | once at session start | force-close session |

---

## 4. AJAX actions (21 endpoints in `clinical_copilot_ajax.php`)

| # | `action=` | Purpose | Trace name | Writes to DB |
|---|---|---|---|---|
| 1 | `session` | Issue session token | `clinical_copilot.session.issue` | `copilot_session` (when persisted mode) |
| 2 | `briefing` | Generate pre-visit briefing | `clinical_copilot.briefing` (with children: `session.validate`, `evidence.assemble`, `verification.run`, `llm.complete`, `validation.post_generation`, optional `fallback.build`) | `copilot_briefing_cache` (on success) |
| 3 | `briefing_stream` | SSE-style streaming briefing | (same as briefing) | (same) |
| 4 | `clarify` | Free-form chart Q&A | `clinical_copilot.clarify` | none |
| 5 | `session_record_start` | Begin voice-scribe session | `clinical_copilot.session.start` | `copilot_session` |
| 6 | `session_record_event` | Append transcript chunk | none direct | `copilot_transcript_event` |
| 7 | `session_record_close` | End voice-scribe session | `clinical_copilot.session.end` | `copilot_session` (status=completed) |
| 8 | `session_record_audio_chunk` | Upload audio + STT | `clinical_copilot.voice_scribe.stt_chunk` | `copilot_transcript_event` |
| 9 | `session_record_generate_insights` | Periodic insight LLM call | `clinical_copilot.voice_scribe.insight` | `copilot_transcript_event` (event_type=insight_generated) + `copilot_insight_review` (pending) |
| 10 | `session_record_load` | Poll for fresh insights + transcripts | none | reads only |
| 11 | `live_query_review` | Thumbs-up/down on a live Q&A answer | none | `copilot_live_query_review` |
| 12 | `session_live_query_feedback` | Free-text session feedback | none | `copilot_session_feedback` |
| 13 | `session_record_review` | Enter post-visit review mode | none | reads only |
| 14 | `session_record_inject_test_transcript` | Test/eval-only transcript injection | none | `copilot_transcript_event` (event_type=injected_test) |
| 15 | `chart_commit` | Apply approved insight chart writes | `clinical_copilot.post_visit.chart_commit` | `lists` / `prescriptions` / etc + `copilot_chart_audit` |
| 16 | `summarize_visit` | Generate post-visit ProposalSet | `clinical_copilot.post_visit.summarize` (children: `transcript.fetch`, `evidence.assemble`, `llm.complete`, `llm.retry`, `schema_violation`) | `copilot_proposal_review` (pending) |
| 17 | `proposal_review` | Accept/edit/reject a proposal | none | `copilot_proposal_review` (status update) |
| 18 | `record_action_edit` | Per-action edit/done/discard delta | none | `copilot_doctor_edits` |
| 19 | `session_live_query` | Live Q&A during voice scribe | `clinical_copilot.live_query` | `copilot_transcript_event` (event_type=live_query) |
| 20 | `list_sources` | List documents extracted for this patient | `w2.ajax.list_sources` | reads only |
| 21 | `attach_and_extract` | Attach a document and extract facts (W2 supervisor entry) | `w2.ajax.attach_and_extract` (children: `w2.supervisor`, `w2.extractor.llm`, `w2.retriever.llm`, `w2.synthesis.llm`) | `copilot_extracted_facts` |

Plus a diagnostic `langfuse_health` action (read-only observability probe).

---

## 5. Backend pipeline (briefing + clarify path)

```
                 ┌─ session.validate ──── copilot_session row check
                 │
clarify or       │  ┌─ evidence.assemble ── EvidenceAssembler → EvidenceBundle
briefing AJAX ───┤  │
                 │  ├─ verification.run ── VerificationLayer → VerifiedBundle
                 │  │                       (20+ ClaimFlag rules: HTN, K, glu,
                 │  │                        INR, drug-allergy, missing-temporal…)
                 │  │
                 │  ├─ token_budget ────── TokenBudgetAllocator + per-slice
                 │  │                       compressors
                 │  │
                 │  ├─ llm.complete ────── AnthropicClient.complete()
                 │  │                       (DeepSeek primary, Haiku fallback;
                 │  │                        currently Haiku 4.5 in container)
                 │  │
                 │  ├─ validation.post_generation
                 │  │                       PostGenerationValidator (13 rules)
                 │  │                       → ValidationViolation[]
                 │  │
                 │  └─ fallback.build (only if violations) ──────────────────┐
                 │                                                            │
                 ▼                                                            │
     BriefingResponse / ClarifyResponse  ◄──────────────────────────────────-┘
     (briefing, structured, suggestedPatientQuestions, clinicianActions,
      verificationStatus, usedFallback, confidenceSignal, traceMetadata,
      generatedAtUtc)
                 │
                 ▼
     ┌─ cache.put (briefing only) → copilot_briefing_cache
     │
     └─ JSON to client → CP._renderBriefingUi / CP._appendClarification
```

---

## 6. Design ↔ existing implementation: 1:1 mapping

The redesign comes from `Patient Dashboard Port.html` v2 Co-Pilot artboards. Source-of-truth components and their existing counterparts:

### Layout / shell

| Design element | Existing implementation | Gap | Category |
|---|---|---|---|
| Header pill (`✦ Clinical Co-Pilot · Start session`) | `.cp-panel-header` + `#cp-session-btn` (existing labels match) | restyle to indigo | **restyle** |
| Two tabs `[Ask][Briefing]` | none today; surfaces 1–11 are stacked | tab toggle markup + JS | **net-new** (Tasks 1+2 already added skeleton) |

### Ask tab content

| Design element | Existing implementation | Gap | Category |
|---|---|---|---|
| 6 SUGGESTED chips (Brief me / Meds / Lab trend / Top risk / Safe to prescribe / Off-topic) | `#cp-followup-presets` slot exists; populated by `_renderActionList` from `suggested_patient_questions[]` | content currently comes from verifier's flag-derived patient questions, NOT a fixed 6-chip menu | **partial — slot exists, content semantics differ** |
| 3 QUICK_FILLS (collapsed after first message) | none today | new chip set + fade-out logic | **net-new** |
| ChatTurn bubbles (user / Co-Pilot, role kicker, source pills) | `_appendClarification` appends to `#cp-clarify-log` as a flat section, not a bubble | re-render layout | **refactor render** |
| BigComposer (textarea + states + footer) | `#cp-clarify-form` has textarea + Ask but no states, no mic, no footer | wrap markup, add states | **partial** |
| Mic-in-textarea (LEFT side, recording pulse) | none today for clarify path; voice scribe mic is at `#cp-session-btn`, separate workflow | `_dictateStart/_dictateStop`, MediaRecorder, new `dictate_chunk` ajax | **net-new** |
| Recording state (red dot + waveform + cancel) | exists in voice scribe header but coupled to whole-session, not per-question dictation | duplicate the visual, decouple from session | **net-new** for clarify |
| Transcribing state (bouncing dots) | none | small CSS + JS | **net-new** |
| Footer line (`claude-sonnet-4-6 · ⏎ send · ⇧⏎ newline · ⌘Space dictate`) | `#cp-trace-meta` shows trace metadata in trust rail, NOT in footer | new sticky footer reading `traceMetadata.model_id` | **net-new** |
| AnswerCard (red/indigo/green accent rail + content) | `_renderStructuredCard` for today/attention sections has accent classes | re-skin + lift to match | **partial** |
| Stat row (label + value + H flag) | exists in lab rendering inside `_renderStructuredCard` | extract as reusable | **partial** |
| SourcePills (PDF chips inline with answer bubble) | `#cp-sources` is its own card above briefing; NOT inline with answers | refactor placement (cosmetic) OR add inline duplicate (DTO change needed for clarify) | **partial — clarify citations require backend change, briefing citations work today** |
| BriefMeAnswer / TopRiskAnswer / MedAdherenceAnswer / QuestionAnswer (typed canned-layout responses) | the LLM produces free-form text → rendered into `#cp-briefing-text` and `#cp-clarify-log` | the design expects structured "answer cards" for each starter; backend doesn't shape responses that way | **net-new — but optional**, plain chat-bubble (refactor render) covers the same job |

### Briefing tab content

| Design element | Existing implementation | Gap | Category |
|---|---|---|---|
| Pre-Visit Briefing card (today/attention/key_context) | `_renderStructuredBriefing` already does this. Tier classes (`cp-tier-critical`, etc.) match | restyle indigo | **restyle** |
| Sources sub-panel (V8c) | `#cp-sources` exists | restyle indigo | **restyle** |
| Patient Questions card | `#cp-patient-questions-card` exists | restyle indigo | **restyle** |
| Clinician Actions card | `#cp-clinician-actions-card` exists | restyle indigo | **restyle** |
| Trust badges (status / freshness / confidence) | `#cp-status-badge` etc. exist | restyle indigo | **restyle** |

### NOT in the design — surfaces that need a home

These exist today and are real workflows. The new design is silent on where they go. Each needs a deliberate decision:

| Existing surface | Last seen / used? | Suggested placement |
|---|---|---|
| Session Transcript (#7) | every voice scribe session | **stays in Briefing tab** (or behind a "Transcript" sub-toggle) — voice scribe is a parallel workflow, not part of Ask |
| Insight rail (#8) | every voice scribe session, polls every 5s | **same — stays with voice scribe, surfaces inside Briefing tab below the briefing card** |
| Live Q&A section (#9) | when a doctor uses voice during visit to query chart | **render as chat bubbles in the Ask tab** (this aligns with the design's "all chat goes through one composer" ethos) |
| QA session feedback (#10) | end of voice scribe | **stays after Live Q&A, in Ask tab** |
| Post-visit review section (#11) | currently `display: none !important;` (effectively disabled) | **CONFIRM — is this feature on or off?** If off: cuttable for v1. If on: needs a third workflow surface (separate modal? third tab?) |

This is the gap the redesign plan needs to close before implementation continues.

---

## 7. Categorization summary

| Category | Count | What it means |
|---|---|---|
| **reuse as-is** | 0 | nothing is identical |
| **restyle** (CSS only) | ~7 | trust badges, briefing cards, sources panel — apply indigo tokens, keep markup |
| **refactor render** | 2 | chat-bubble layout for clarify log + the live-Q&A chat-bubble re-render |
| **partial** (markup additions, existing infra) | 5 | starter chips, BigComposer wrap, AnswerCard, SourcePills inline, Stat row |
| **net-new** (no existing implementation) | 7 | tabstrip (already scaffolded), 3-chip QUICK_FILLS, mic-in-textarea, recording state for clarify, transcribing state, footer, canned answer layouts (optional) |
| **scope-decision needed** | 5 surfaces | transcript / insight rail / live Q&A / session feedback / post-visit review — design is silent |

---

## 8. What this changes about the existing redesign plan

The redesign plan in `docs/superpowers/plans/2026-05-06-copilot-drawer-redesign.md` was written before this map existed. Findings to fold into the plan before further code:

1. **Tasks 3+4 (move existing surfaces into tabpanels) need to handle 5 more surfaces than the plan named.** The plan called out briefing/sources/questions/actions cards (4 surfaces). Reality: there are **7 surfaces** in the briefed state on a normal-no-voice flow, and **11 if voice scribe + post-visit review run.** Plan needs to specify what tab each surface lives in.
2. **The 6 starter chips don't match existing semantics.** Today, `#cp-followup-presets` is populated dynamically from verifier-suggested questions. The design's 6-chip menu is a fixed product menu. We need to choose: replace dynamic suggestions with fixed menu, OR keep dynamic suggestions AND add the 6 fixed chips above. This is a UX decision, not a refactor.
3. **Live Q&A bubbles** — the design implicitly says "everything is one chat." Live_query and clarify currently render in DIFFERENT surfaces (`#cp-qa-answers` vs `#cp-clarify-log`). To get to "one chat," we'd merge them. That's a behavior change, not a refactor.
4. **Post-visit review (#11) feature flag status is unclear.** Markup is `display: none !important;`. Either it's truly disabled in prod (cuttable) or it's controlled by JS (still live). Need to verify before deciding the surface.
5. **Citation chips on clarify** — the design shows them. The DTO doesn't expose them today. Either accept the v1 gap (briefing only) or amend `ClarifyResponse` (backend change, currently out of scope).

---

## 9. Recommended next move

**Don't proceed with Tasks 3-4 yet.** First decide on the 5 scope-decisions above:

```mermaid
flowchart TD
    A["Decide each scope question"] --> B["Update plan to reflect decisions"]
    B --> C["Then proceed to Task 3/4 with explicit per-surface tab assignment"]
    C --> D["Then Tasks 5-12 from plan"]
```

The 5 questions:

1. **Voice scribe surfaces (#7, #8, #9, #10) — Briefing tab? Ask tab? Both?** My recommendation: transcript + insight rail in Briefing tab; live Q&A bubbles merged INTO Ask tab's chat log; session feedback at bottom of Ask tab.
2. **Post-visit review (#11) — alive or dead?** If dead, cut the markup. If alive, third workflow surface — separate modal or "Review" button in Briefing tab.
3. **Starter chips — replace verifier-suggested or coexist?** My recommendation: 3 quick-fill chips at top (fixed: Brief me / Top risk / Med adherence), keep the verifier-suggested chips as `Suggested follow-ups` list further down on first interaction.
4. **Off-topic card — keep or cut?** My earlier recommendation: cut.
5. **Clarify citations — v1 without, or amend DTO?** My recommendation: v1 without; briefing keeps existing V8c sources panel; clarify gets citations in v2 once backend DTO is amended.

Once these are answered, the plan can be updated and code can proceed safely.
