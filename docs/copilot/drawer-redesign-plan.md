# Co-Pilot Drawer Redesign — Plan (v4-current)

**Latest design source:** `Patient Dashboard Port.html` v4 from design package `MwuG-GKM_hOFlk4NL5c6pA`. Co-Pilot artboards re-read 2026-05-06.

## v4 deltas (vs v3) — scribe area only

| | v3 → v4 |
|---|---|
| Mic placement | Pill in toolbar above input → **dedicated card** with title "Ambient scribe" + subtitle "Captures the visit and drafts a note. Patient consent required." |
| Composer | Visually entangled with mic state → **clean** (textarea + Send only, no recording state inline) |
| Transcript display | Implied (no inline view) → **inline collapsible drawer** below scribe card, with "Show transcription" / "Hide transcription" toggle |
| Transcript actions | New: **Copy** + **Open in note** buttons |
| New artboard | `copilot-transcript-open` — "transcript drawer expanded (post-visit review)" |
| New CoPilot state | `hasTranscript` (post-stop, transcript captured but session ended) |
| Sample transcript format | `[MM:SS] Speaker: text` (e.g. `[00:09] Lekisha: Mostly okay…`) |

Brief me / Top Risk / Med Adherence answer renderers **unchanged** — §3 edge case catalog still valid.

## Locked decisions (Grace 2026-05-06)

| | Decision |
|---|---|
| Q1 — chip set | **5 chips:** Brief me · Medications + adherence · Lab trend · Top clinical risk · Safe to prescribe (Off-topic cut) |
| Q2 — voice surfaces | Voice insights + Q&A render as **chat bubbles post-stop**; transcript via inline drawer |
| Q3 — insight + Q&A timing | Run **post-stop only**, not during the session. Requires backend change (drop 60s polling, add post-stop batch generation) |
| Q4 — answer fidelity | **Hybrid:** Brief me uses Path A (full structured cards, zero new backend); Top Risk / Med Adherence / Lab Trend / Safe-to-prescribe / free-form use Path B (text chat bubble + source pills) for v1. Path A upgrade for the others is v2 work. |
| Q5 — source pills | Required at bottom of every answer (briefing + clarify) |

**Branch state:** `feat/copilot-drawer-redesign` — tab shell reverted (v3+ has no tabs); indigo design tokens kept; doc commits preserved.

---

## 1. What's now locked from v3

| | v3 (current) |
|---|---|
| Tabs | **None.** Unified chat-style surface — no "Briefing" tab |
| Starters (fixed, top of empty state) | **6 chips** in `SUGGESTED`: Brief me · Medications + adherence · Lab trend · Top clinical risk · Safe to prescribe… · Off-topic |
| Quick-fills (after first interaction) | **3 chips** in `QUICK_FILLS`: Top clinical risk · Medication adherence · Lab trend |
| Mic | **Start Scribe / Stop Scribe pill** in toolbar row above input — **ambient visit capture**, not per-question dictation. Text "Ambient capture during the visit" when idle |
| Send button | **Send** (was "Ask") |
| Footer hint | `claude-sonnet-4-6 · ⏎ send · ⇧⏎ newline · ⌘Space scribe` |
| Answer rendering | Each starter produces a **structured AnswerCard layout** with accent-rail headings + Stat rows + SourcePills at the bottom |
| "Signed tracings" (your term) | = **`SourcePills`** — PDF/source citation chips at the bottom of every answer (`labs-glucose-panel.pdf`, `encounter-2025-04-18`, `social-hx`, etc.) |

The mic-in-textarea I previously planned is **wrong** for v3 — drop it. The mic IS the existing voice-scribe session button (`#cp-session-btn`), repurposed and re-skinned. That removes a "net-new" item from the gap analysis.

---

## 2. Per-starter backend mapping

Each starter button in the design produces a different response shape. Here's the contract.

### 2a. "Brief me on this patient" → existing `/briefing`

| | |
|---|---|
| Backend | `POST /api/copilot/briefing` (existing — no change) |
| Trace | `clinical_copilot.briefing` |
| Response shape | `BriefingResponse.structured = { today[], attention[], key_context }` (existing) |
| Render | Three numbered cards mapped from existing structured payload |

**Mapping `BriefingResponse.structured` → design layout:**

| Design card | Source field | Accent color |
|---|---|---|
| `① <title from highest-tier flag>` | `today[]` if non-empty, else top of `attention[]` | `--cp-crit` (red) |
| `② Two reminders past due` (or n) | `attention[]` filtered to `source_flag_kind='PastDueReminder'` | `--cp-unc` (amber) |
| `③ Active issues unchanged` | `key_context.active_problems` | `--cp-indigo` |
| Source pills | NEW — needs `BriefingResponse.documentReferences` (see §4) | — |

**Cost: zero new backend.** Renderer already has the structured payload.

### 2b. "Top clinical risk" → scoped `/clarify` with structured output

| | |
|---|---|
| Backend | `POST /api/copilot/clarify` w/ `starter_kind='top_risk'` + new structured-output schema |
| Trace | `clinical_copilot.clarify` w/ `openemr.copilot.starter_kind=top_risk` |
| Response shape | NEW `ClarifyStructuredResponse` extension: `{ top_risk: { title, severity, narrative }, contributing_signals: Stat[], suggested_next_steps: string[], document_references: SourceRef[] }` |
| Render | Critical alert box + Contributing signals card + Suggested next steps card + SourcePills |

**Cost: ~100 LoC backend.**
- New schema constant `TOP_RISK_SCHEMA` in `PromptRegistry`
- New prompt template scoped to "synthesize the single highest-priority clinical risk"
- New post-gen validator rule: response cannot recommend specific drugs/dosages (existing `OutOfScopeClinicalClaim` rule already covers this)

### 2c. "Medication adherence" → scoped `/clarify` with structured output

| | |
|---|---|
| Backend | `POST /api/copilot/clarify` w/ `starter_kind='meds_adherence'` + new schema |
| Trace | `clinical_copilot.clarify` w/ `starter_kind=meds_adherence` |
| Response shape | NEW: `{ summary_narrative, medications: [{ title, accent, last_filled, days_supply, expected_next, status, message }], document_references: SourceRef[] }` |
| Data source | `EvidenceBundle.medications[]` + (if available) `prescriptions` table refill history |
| Render | One AnswerCard per medication with accent (green=on-track, amber=late, red=critical mismatch), Stat rows, status-colored bottom message |

**Cost: ~150 LoC backend.**
- New evidence slice: `prescriptions_with_fills` (joins `prescriptions` table with refill events). **Verify the table has fill data first** — currently a gap.
- New schema + prompt template
- Validator: no new rules needed (existing `MissingTemporalData` already flags meds without dates)

### 2d. "Lab trend" → scoped `/clarify` with structured output

| | |
|---|---|
| Backend | `POST /api/copilot/clarify` w/ `starter_kind='lab_trend'` + new schema |
| Trace | `clinical_copilot.clarify` w/ `starter_kind=lab_trend` |
| Response shape | NEW: `{ summary_narrative, panels: [{ panel_name, dates: [], values_by_marker: {}, abnormal_flags: [] }], document_references: SourceRef[] }` |
| Data source | `EvidenceBundle.labs[]` (existing assembler) |
| Render | One AnswerCard per panel (e.g. lipids, metabolic, A1c) with mini-trend Stat rows |

**Cost: ~120 LoC backend** + same shape concerns as 2c.

### 2e. "Safe to prescribe…" → expand-input clarify (free-form)

| | |
|---|---|
| Backend | Existing `/clarify` (free-form) |
| Trace | `clinical_copilot.clarify` w/ `starter_kind=safe_prescribe` |
| Response | `ClarifyResponse.answer` (free-form text) |
| Render | Plain chat bubble (no structured AnswerCard) |

**Decision needed:** in v1, do not build drug-interaction checking. Render LLM's chart-grounded text answer as-is. Real interaction database integration is post-MVP.

### 2f. "Off-topic" — keep or cut?

Per your earlier direction: **cut the chip.** It's a demo artifact, not a clinical workflow. Removed from `SUGGESTED`. → 5 chips, not 6.

### 2g. Free-form typed question → existing `/clarify` (free-form)

Same as today. Plain chat bubble, optional citation pills.

---

## 3. Edge case catalog (what to mock up for design)

Each row is a **distinct UI state your designer needs to draft**. Grouped by starter, then cross-cutting.

### 3a. "Brief me" edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| BR-1 | Verifier returns `CannotAnswer` (PatientContextLost or evidence-too-thin) | Single full-card "Insufficient evidence" with patient-question chips | "Chart evidence is too thin to produce a safe pre-visit briefing. Suggested questions to confirm with the patient:" |
| BR-2 | Validator catches violation → `usedFallback: true` | Same 3-card layout but with one "deterministic fallback" badge near the title; cards show only verified flag-derived text | "Generated from verified chart facts only — model output failed safety review." |
| BR-3 | `today[]` empty (no critical flags) | Skip card ① entirely; start at ② or ③ | (no copy needed) |
| BR-4 | `attention[]` empty (no past-due reminders) | Skip card ② entirely | (no copy needed) |
| BR-5 | `key_context.active_problems[]` empty | Card ③ shows "No active problems on the list." | "No active problems documented." |
| BR-6 | All structured arrays empty | Single empty-state card | "Chart contains no flagged items, problems, or reminders for this patient." |
| BR-7 | LLM API HTTP 4xx/5xx | Error bubble with Retry button | "Briefing unavailable. Tap to retry." |
| BR-8 | `documentReferences[]` empty | Omit SourcePills row entirely | (no copy needed) |
| BR-9 | Stale evidence flag fired (vitals >365d) | Banner above cards | "Some chart data is more than 1 year old — confirm with the patient before relying on it." |
| BR-10 | `verificationStatus = supported_with_uncertainty` (default for normal patients) | Subtle muted badge near title | "Evidence verified with uncertainty flags." |

### 3b. "Top clinical risk" edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| TR-1 | No critical/elevated/past-due flags fired AND no abnormal labs | Single info card | "No top clinical risk surfaced from current chart data. Routine preventive items still apply." |
| TR-2 | One critical flag (e.g. `CriticalVitalSign` BP 180/110) | Critical alert box + the flag's reason text + suggested patient question | (use flag's `reason` field) |
| TR-3 | Multiple equal-tier critical flags | Critical alert box with **first** by priority order; secondary risks listed in a secondary card | "Highest-priority risk shown; N other critical findings in chart." |
| TR-4 | `EvidenceBundle.labs[]` and `vitals` both empty | Disabled state | "Cannot assess clinical risk — chart has no recent vitals or labs to analyze." |
| TR-5 | Data is stale (>365d) for the only available signal | Risk shown with stale-data caveat | "Risk inferred from data more than 1 year old. Take fresh readings before acting." |
| TR-6 | Validator catches violation in suggested-next-steps text | Card shows determined-fallback steps only (deterministic per `suggestedClinicianAction` per flag) | "Suggested actions limited to verified flag templates." |
| TR-7 | Patient is too young/old for typical risk panels (e.g. 18yo with no chronic conditions) | "No clinical risks identified for this patient profile" | — |

### 3c. "Medication adherence" edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| MA-1 | `EvidenceBundle.medications[]` empty | Single empty card | "No active medications recorded for this patient." |
| MA-2 | All medications have `MissingTemporalData` flag (no start dates) | List of medications, each with "Start date unknown" status pill | "Cannot assess adherence — no medication start/end dates recorded. Confirm at visit." |
| MA-3 | Medications exist but no `prescriptions` refill history | Per-med card with "No fill history" message; no Stat rows for "Last filled" | "Refill history unavailable from chart data." |
| MA-4 | Mix of adherent + non-adherent medications | Multiple cards with mixed accent colors (green/amber/red) | (per-med messages) |
| MA-5 | High-risk medication active (warfarin, insulin, etc.) | Card has a `[High-risk]` badge by title regardless of adherence | "Verify dose + adherence at every visit." |
| MA-6 | Drug-allergy conflict flag fired | Card has critical-tier accent + warning | "POTENTIAL CONFLICT: chart shows allergy to X but patient is on Y. Reconcile before prescribing." |
| MA-7 | Verifier returns `CannotAnswer` | Single empty-state card | "Insufficient evidence to assess medication adherence." |

### 3d. "Lab trend" edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| LT-1 | `EvidenceBundle.labs[]` empty | Single empty card | "No lab results on record for this patient." |
| LT-2 | Single lab result for all markers | "Trend not available" message + show single value | "Only one result available — cannot show trend." |
| LT-3 | Multiple labs, all within reference range | Single info card | "All recent labs within reference range." |
| LT-4 | Stale labs (>365d) | Card with caveat + "Order fresh panel" suggestion | "Most recent lab is N days old. Order fresh labs to confirm." |
| LT-5 | Mixed normal + abnormal | One card per panel showing trend; abnormal markers flagged with H/L | (existing flag rendering) |
| LT-6 | Abnormal lab in critical range (`CriticalHyperkalemia`, etc.) | Critical-tier card at top; remaining panels below | "Same-day attention required for K = 6.2 mmol/L." |
| LT-7 | Single panel only available (e.g., only A1c) | One card, no "lipids" / "CBC" sections | (only show what's available) |

### 3e. "Safe to prescribe…" edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| SP-1 | User clicks chip without typing a drug name | Composer auto-prepends "Is it safe to prescribe " and focuses cursor | (no copy) |
| SP-2 | Drug name conflicts with known allergy (`DrugAllergyConflict`) | Critical chat bubble | "Chart documents allergy to X. Confirm patient has tolerated this class before prescribing." |
| SP-3 | Drug not found in patient's history; no allergy match | Plain chat bubble with chart-only answer | (LLM free-form text, validator-checked) |
| SP-4 | Drug is in active medication list already | Info chat bubble | "Patient is already on X — verify current dose and adherence rather than starting fresh." |

### 3f. Free-form typed question edge cases

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| FQ-1 | LLM returns `OutOfScopeClinicalClaim` violation | Validator-fallback bubble | "I can only answer from chart data — I can't make diagnostic recommendations." |
| FQ-2 | Verifier `CannotAnswer` | Fallback bubble with patient questions | "The chart does not contain enough information to answer that. Suggested questions:" |
| FQ-3 | Question off-topic (LLM correctly says "chart doesn't contain X") | Plain bubble | "The chart does not contain information about [topic]." |
| FQ-4 | Empty / whitespace question submitted | Composer rejects, no submission | (no bubble) |
| FQ-5 | Question >500 chars | Inline character-count error | "Question must be 500 characters or fewer." |

### 3g. Cross-cutting edge cases (not starter-specific)

| # | Triggering backend signal | UI state | Suggested copy |
|---|---|---|---|
| CC-1 | Session token expired | Full-panel banner + Re-open button | "This session has expired. Re-open the panel to start a new one." |
| CC-2 | Network timeout | Inline error bubble + Retry | "Could not reach Co-Pilot. Tap to retry." |
| CC-3 | Rate limited (HTTP 429) | Inline bubble + retry-after countdown | "Too many requests. Try again in N seconds." |
| CC-4 | No PDFs uploaded yet (sources panel empty) | SourcePills row hidden, no banner needed | (no copy) |
| CC-5 | All extractions failed (`copilot_extracted_facts` rows have errors) | SourcePills shows red-badge pill | "PDF extraction failed for X documents. Retry?" |
| CC-6 | Patient context lost (`PatientContextLost` flag) | Hard error — drawer closes | "Patient context was lost. Re-open from the patient chart." |
| CC-7 | Voice scribe session in progress while user clicks starter | Starter chip queued; spinner "Awaiting end of scribe…" | "Recording is active. End the scribe session to ask questions." |
| CC-8 | First-load before any LLM call (`#cp-state-pregen`) | Show 6 starter chips + composer; no AnswerCards yet | "What can I help you with? I have access to Lekisha's chart, encounter history, labs, and uploaded documents." |
| CC-9 | Drawer was previously used in this session (chat history exists) | Show "RECENT IN THIS SESSION" header + prior bubbles + composer; starters hidden until cleared | (existing copy) |
| CC-10 | Voice-scribe insight fires during active chat | Insight appears as a chat bubble (kicker `📌 INSIGHT`) interleaved with Q&A | "Insight from current visit: [insight text]" |
| CC-11 | Live Q&A during voice scribe | Question/answer pair appears as chat bubbles in same log | (existing copy) |

---

## 4. Backend additions required

This is the new backend work the v3 design implies. **None of it is in the existing `feat/copilot-drawer-redesign` branch yet.**

| # | Addition | LoC est. | Risk |
|---|---|---|---|
| **B1** | `ClarifyResponse.documentReferences: SourceRef[]` field | ~15 | Low — additive, only briefing references existed before |
| **B2** | `BriefingResponse.documentReferences: SourceRef[]` field (so SourcePills are inline with briefing answer, not in a separate panel) | ~15 | Low — same |
| **B3** | New `starter_kind` param on `clarify` action with closed-set values: `top_risk`, `meds_adherence`, `lab_trend`, `safe_prescribe`, `free_form`. Sets Langfuse attribute. | ~10 | Low — already partially scaffolded in old plan |
| **B4** | Three new structured-output schemas in `PromptRegistry`: `TOP_RISK_SCHEMA`, `MED_ADHERENCE_SCHEMA`, `LAB_TREND_SCHEMA` | ~150 | Medium — new prompt versions need eval |
| **B5** | Three new prompt templates scoped per starter | ~80 | Medium — same |
| **B6** | New evidence slice for `prescriptions_with_fills` (joins prescription table with refill events) | ~80 | **Verify table content first** — may not have fill data |
| **B7** | New post-gen validator rule? — e.g., `medication_adherence_no_dosage_advice` to ensure the response stays adherence-focused | ~30 | Low — additive |
| **B8** | Source attribution: each LLM response must include which `EvidenceSliceTier` it consulted, mapped back to PDF/source IDs. Backend already tracks slice usage; just needs to be exposed in DTO. | ~50 | Medium — touches every code path |

**Total: ~430 LoC backend work** for full structured starter responses. If we **skip B4-B8** and use plain free-form answers for Top risk / Meds / Labs, total drops to ~50 LoC (B1+B2+B3 only), but then those starters look like generic chat bubbles, not the rich AnswerCard layouts in the design.

---

## 5. UI ↔ backend signal mapping (so the implementer never invents UI states)

| UI element | Backend signal it reads | Default if signal absent |
|---|---|---|
| Top of empty Co-Pilot pane | `verificationStatus !== 'cannot_answer'` AND no chat history | Show 6-chip SUGGESTED grid |
| `① Pre-diabetic pattern` card title | `structured.today[0].text` truncated | "Today's flagged items" |
| `① Pre-diabetic pattern` card body | `structured.today[].text[]` joined | "No critical findings flagged for today." |
| Stat row in BriefMeAnswer | derived from `evidence.labs[]` w/ abnormal flag | omit if no labs |
| `② Two reminders past due` count | `structured.attention[].filter(source_flag_kind == 'PastDueReminder').length` | omit card if 0 |
| `③ Active issues unchanged` body | `structured.key_context.active_problems[]` | "No active problems documented." |
| SourcePills (briefing) | `BriefingResponse.documentReferences[]` (B2) | omit row |
| TopRiskAnswer critical box title | `clarify.top_risk.title` | "No top clinical risk identified" |
| TopRiskAnswer narrative | `clarify.top_risk.narrative` | "" |
| Contributing signals Stat rows | `clarify.contributing_signals[]` | omit card |
| Suggested next steps list | `clarify.suggested_next_steps[]` | omit card |
| SourcePills (clarify) | `ClarifyResponse.documentReferences[]` (B1) | omit row |
| MedAdherenceAnswer per-med card | `clarify.medications[]` w/ accent based on `status` | empty-state card |
| Composer textarea | local state; `setText` | placeholder "Ask anything about Lekisha's chart…" |
| Composer Send button enabled | `text.length > 0 && text.length <= 500 && !recording && !transcribing` | disabled w/ ink-4 color |
| `Start Scribe` pill state | `CP._sessionActive ? 'recording' : 'idle'` | "Start scribe" / "Ambient capture during the visit" |
| `Rec · 00:07` timer | session elapsed time from `CP._sessionStartTime` | hidden |
| Footer model name | `BriefingResponse.traceMetadata.model_id` or `ClarifyResponse.traceMetadata.model_id` (most recent) | `claude-sonnet-4-6` (config default) |
| Insight chat bubble | `_voiceLoadInsights` polling response | omit |
| Live Q&A chat bubble | response from `session_live_query` action | omit |

---

## 6. Voice-scribe surfaces — where they go in v3 unified surface

The v2 plan flagged 5 surfaces with no home. v3 collapses everything into one chat. Resolved placement:

| Existing surface | New home in v3 |
|---|---|
| Session Transcript | Behind a small "View transcript" button in the Start Scribe toolbar, opens an inline drawer-within-drawer — out of the main chat flow |
| Insight rail | **Render as chat bubbles** in the chat log, with `📌 INSIGHT` kicker. No separate rail. |
| Live Q&A section | **Render as chat bubbles** in the chat log. Live Q&A questions/answers interleave with typed clarify questions. |
| QA session feedback | Appears at the bottom of chat log when scribe ends; one-shot bubble with "How was this session? [thumbs up/down + note]" |
| Post-visit review section | **CONFIRM** if alive (currently `display: none !important;`). If alive, surface as a button on the Start Scribe toolbar after session ends, opens a modal or inline panel. |

This unifies the workflow — you no longer need to toggle between tabs to see transcript + insights + chat. **One scrollable log = one mental model.**

---

## 7. Updated implementation plan (replaces 2026-05-06-copilot-drawer-redesign.md)

```mermaid
flowchart LR
    subgraph P0 ["Phase 0 — backend contract"]
        B1["B1: ClarifyResponse.documentReferences"]
        B2["B2: BriefingResponse.documentReferences"]
        B3["B3: starter_kind param + tracing"]
    end
    subgraph P1 ["Phase 1 — UI shell + Brief me"]
        U1["Replace tab shell (drop tabs)<br/>5 starter chips grid"]
        U2["AnswerCard + Stat + SourcePills components"]
        U3["BriefMeAnswer renderer<br/>(uses existing /briefing)"]
        U4["Empty-state catalog<br/>(BR-1..BR-10 from §3a)"]
    end
    subgraph P2 ["Phase 2 — Top risk + Meds + Labs"]
        BB1["B4-B5: 3 schemas + 3 prompts<br/>(prompt-version bump)"]
        UU1["TopRiskAnswer / MedAdherenceAnswer /<br/>LabTrendAnswer renderers"]
        UU2["Edge-state catalog (TR/MA/LT from §3b-d)"]
    end
    subgraph P3 ["Phase 3 — voice scribe in chat"]
        V1["Re-skin Start Scribe toolbar"]
        V2["Render insights as chat bubbles"]
        V3["Render live Q&A as chat bubbles"]
        V4["Post-visit review surface decision"]
    end

    P0 --> P1 --> P2 --> P3
```

**Day estimates** (Sonnet-paced focused work):
- Phase 0: 0.5 day
- Phase 1: 1.5 days
- Phase 2: 2 days
- Phase 3: 1 day
- Total: **~5 days**

---

## 8. What I need you to confirm before code resumes

1. **Cut "Off-topic" from `SUGGESTED`** (5 chips, not 6)? Confirm.
2. **Voice scribe surfaces collapsed into chat bubbles** (transcript via button, insights/live-Q&A as bubbles, session feedback at end)? Confirm.
3. **Post-visit review (`#cp-postvisit-review-section`)** — is it alive in production? Need a definitive answer (`display: none !important;` could be JS-controlled).
4. **Sign off on backend additions B1-B8** — or accept the lower-fidelity "free-form chat bubbles for non-Brief-me starters" for v1?
5. **Any "signed tracings" interpretation other than SourcePills**? I read it as PDF/source citation chips — confirm.

---

## 9. Where we stand right now

- `feat/copilot-drawer-redesign @ 6d2d5dca2` has indigo CSS scaffold + (now-obsolete) tab-shell scaffold
- The tab shell needs to be **reverted** because v3 has no tabs
- Indigo CSS stays — palette is unchanged in v3
- Next code action: revert the tab shell + replace with the empty-state starter grid (Phase 1, Step U1) — but **not until §8 is signed off**

I'll wait on your answers before I touch anything.
