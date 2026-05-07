# Co-Pilot Drawer Redesign — Plan

**Owner:** Grace Huang · **Driver:** Claude (single-agent, with paired verifier)
**Branch:** `feat/copilot-drawer-redesign` (PR [#4](https://github.com/ghuang123/openemr/pull/4))
**Base:** `main @ 6b42cc60a`
**Target:** v4 design `Patient Dashboard Port.html` from package `MwuG-GKM_hOFlk4NL5c6pA`
**Deploy branch (DO NOT push):** `feature/w2-clinical-copilot`

---

## Phase 0 — Pre-flight (DONE)

- [x] **Langfuse confirmed live on Railway** — `COPILOT_LANGFUSE_ENABLED=1` + keys + endpoint set; `COPILOT_MODEL=claude-sonnet-4-6`
- [x] **Local unstyled bug fixed** — `themevolume` named volume was empty; fix is `npm run gulp-build` + `docker cp public/themes/. development-easy-openemr-1:.../public/themes/`. Recipe saved to memory.
- [x] **Plan + todo list written** (this doc)

---

## Phase A — Drawer shell

**Goal:** navy two-row header with radial indigo glow, 30px Space Grotesk patient name, "● Chart synced" pill, "+ New chat" button (answered state), close X. Width 720px.

**Files:** `templates/patient/copilot/panel.html.twig`, `public/copilot/css/copilot-indigo.css`
**Happy path:** drawer opens → header renders new design → close X works → "+ New chat" appears only after an answer
**Sad paths:**
- Patient with no name → still renders, no JS error
- Long patient name → truncates with ellipsis, layout doesn't break
- Drawer reopens after close → header re-mounts, no double event handlers
**Verify:** screenshot of empty + answered states; Langfuse trace from drawer open; E2E skill happy path

---

## Phase B — Empty state

**Goal:** centered ✦ icon circle, 24px heading "How can I help with this patient?", 14px description, **horizontal pill chips** (rounded 999, no arrow), primary "Brief me" with indigoSoft fill.

**Files:** `templates/patient/copilot/panel.html.twig` (`#cp-state-pregen`), `copilot-indigo.css`
**Happy path:** chip click → `_startBriefing()` for "brief", `_sendStarterClarify()` for others → spinner → answer renders
**Sad paths:**
- 5 chips (no Off-topic per locked decision Q1)
- Chips wrap on narrow drawer (drawer < 600px)
- Keyboard nav: Tab cycles through chips, Enter activates, focus ring shows
- Click during pending request → button disables, no double-fire
**Verify:** screenshot; chip click produces Langfuse `clinical_copilot.briefing` trace; E2E happy + sad paths

---

## Phase C — Composer + Ambient Scribe + transcript drawer

**Goal:** two stacked cards above footer line.
1. **Scribe card** — pill-shaped Start/Stop button (indigo→red w/ pulse), title + subtitle, transcript drawer toggle with chevron, inline transcript (max-h 220, copy + open-in-note)
2. **Question composer** — textarea inside 14px-radius card, Send button absolute bottom-right (navy when text, ink4 when empty)
3. **Footer microcopy** — `claude-sonnet-4-6 · ⏎ send · ⇧⏎ newline · ⌘Space scribe` reading from `traceMetadata.model_id`

**Files:** `panel.html.twig`, `copilot-indigo.css`, JS for `#cp-session-btn` relocation + transcript toggle
**Happy path:** click Start scribe → red pulse + waveform + Rec timer; click Stop → "Show transcription" toggle reveals 9-line transcript; ⌘Space toggles scribe; ⏎ sends; ⇧⏎ newline
**Sad paths:**
- Mic permission denied → red error inside scribe card, fallback message, no JS crash
- Network drop mid-recording → graceful end, partial transcript persisted
- Existing polling cadence stays in place during Phase C; Phase F removes it entirely
- Transcript empty (Stop pressed at 0s) → show "No audio captured", don't render empty drawer
- footer line: when `traceMetadata.model_id` missing, fallback to `COPILOT_MODEL` env display
**Verify:** screenshot in idle / recording / post-stop states; Langfuse traces for `clinical_copilot.session.start`, `.session.end`, STT chunks; verify `_renderTraceMeta` still wires; E2E happy + 2 sad

---

## Phase D — Wire 4 chips (Path B chat bubbles)

**Goal:** `meds_adherence`, `lab_trend`, `top_risk`, `safe_prescribe` dispatch through `_sendStarterClarify()` → user bubble (indigoSoft, 10px radius) + assistant bubble + source pills. No structured cards yet.

**Files:** JS in `panel.html.twig`, new bubble CSS in `copilot-indigo.css`
**Happy path:** each chip → "✎ You" bubble → "✦ Co-Pilot" reply → source pills below
**Sad paths:**
- LLM 429 → Haiku fallback, surfaces in trace
- Verification flag → assistant bubble shows verifier-fallback text + flag pill
- No source documents → bubble renders without pills (not error)
- Rapid chip click → first request finishes before second fires (debounce or queue)
**Verify:** screenshots of all 4 chip outcomes; 4 distinct Langfuse `clinical_copilot.clarify` traces; E2E for 1 happy + 1 fallback

---

## Phase E — AnswerCard / Stat / SourcePills + Brief-me Path A

**Goal:** new shared partials for `<AnswerCard>`, `<Stat>`, `<SourcePills>`. Upgrade `BriefMeAnswer` renderer to 3 numbered cards with red/amber/indigo left rails matching design. Keep other 4 chips on Path B for v1.

**Files:** new Twig partials under `templates/patient/copilot/components/`, CSS, JS render logic
**Happy path:** "Brief me" → user bubble → 3 AnswerCards (① crit ② unc ③ indigo) with Stat rows + Source pills
**Sad paths:**
- BriefingResponse missing `structured` → fall back to legacy stacked layout, log warning
- Schema violation in `structured.cards` → safe fallback, don't crash
- Stat with no `flag` → no H pill, normal styling
- SourcePills with > 8 sources → wrap to 2 lines, don't overflow
**Verify:** screenshot of full Brief-me result; Langfuse trace shows `validation.post_generation` passing; E2E happy + 1 sad

---

## Phase F — Q3 behavior change (CONFIRMED 2026-05-06)

**Goal:** insights generate **only after the session ends**. Drop the existing polling cadence entirely. Per locked decision Q3, re-confirmed by Grace 2026-05-06.

**Files:** voice-scribe JS layer in `panel.html.twig`, `session_record_generate_insights` flow in `clinical_copilot_ajax.php`, `InsightGenerator.php`
**Happy path:** record → stop → ONE insight + Q&A generation fires → renders in chat-bubble Path B
**Sad paths:**
- Stop pressed before any audio captured → no insight call, friendly empty state
- Stop pressed but STT still processing chunks → wait for STT drain, then ONE insight call (not retry storm)
- Network drop on the post-stop call → retry once, then surface error in chat
- User closes drawer mid-recording → treat as cancel; no insight
- Rapid Stop → Start → Stop within 5s → only the final stop fires insight
**Verify:** Langfuse trace count drops to 1 per session (was N polls); `clinical_copilot.voice_scribe.insight` span fires once with parent linking back to `session.end`; E2E happy + 2 sad

**Implementation note:** before touching code, locate the actual polling interval (memory says 60s; verify in `panel.html.twig` JS — it may be different) and confirm the flag name to gate the rollback if needed.

---

## Stuck protocol — what to do when things break

**Definition of "stuck":** any of (a) verifier reports failure twice on same phase, (b) Langfuse trace fails to appear after a triggering action, (c) Railway deploy diverges from fork tip, (d) E2E skill reports a 3-layer trust violation.

**Sequence — never escalate past step 4 without surfacing to Grace:**

1. **Read the verifier report verbatim.** If it's specific (line number, selector, span name), act on it. No re-spawn yet.
2. **Pull evidence with tools** (per memory `feedback_pull_evidence_with_tools`):
   - CSS not rendering → `curl -sk -o /dev/null -w "%{http_code}" https://localhost:9300/<asset>`; if 404, run the themes-volume recipe (memory `project_local_themes_volume`)
   - Railway not updating → `railway status --json` + `railway logs --build` BEFORE feature-code debugging (memory `feedback_railway_cli_first`)
   - Langfuse trace missing → `curl .../clinical_copilot_ajax.php?action=langfuse_health`; check `COPILOT_LANGFUSE_ENABLED` env
   - Iframe trust failure → use the `openemr-copilot-e2e` skill's iframe-find pattern, never raw `find` on outer frame
3. **Re-spawn implementer** with the verifier's report attached as context. ONE retry.
4. **If second attempt also fails: HALT.** Surface to Grace with: the verifier report, the evidence I pulled in step 2, my best hypothesis, and 2 options (e.g., "narrow the phase scope" vs "swap approach"). Do NOT third-try blind. (Memory `feedback_verifier_subagent_pattern`.)

**Hard halt triggers — surface immediately, no retry:**
- Push attempt to `feature/w2-clinical-copilot`
- Any `--no-verify` or `--force` git operation
- Container or Railway service in a state I haven't verified
- E2E reports unstyled rendering returning (the Phase 0 bug)
- Langfuse trace appears for one phase but stops appearing on the next

---

## Hard constraints (apply to every phase)

- **Push only to `feat/copilot-drawer-redesign`.** Never `feature/w2-clinical-copilot`.
- **One commit per phase.** Verifier-passed before commit.
- **No force-push, no `--no-verify`.**
- **Verifier mandatory** (memory `feedback_verifier_subagent_pattern`).
- **Three-layer trust: DB → disk → frontend** — never claim done on one layer alone (memory `reference_e2e_skill`).
- **Every phase ends with "Where to see this":** local URL + Railway redeploy note (memory `feedback_say_where_to_see_change`).
- **Sonnet 4.6 for subagents** (memory `feedback_model_selection`). Never Opus.
- **Single-agent ownership** — no parallel implementers (memory `feedback_single_agent_ownership`).

---

## Loop protocol

```
For phase in [A, B, C, D, E, F]:
  1. preflight skill — Langfuse trace tail, Railway deploy status, container health
  2. spawn implementer (Sonnet 4.6, isolated worktree)
       prompt: phase goal, files in scope, happy path, sad paths, verify criteria
  3. spawn verifier (Sonnet 4.6) — paired, mandatory
       prompt: openemr-copilot-e2e skill + the phase's happy + sad paths
       must return: Langfuse trace URL, screenshots, curl exit codes
  4. if verifier passes:
       commit → push to feat/copilot-drawer-redesign
       end-of-phase summary: 1 screenshot + 1 trace link + "where to see this"
     else:
       apply stuck-protocol (above)
  5. checkpoint: Grace approval before next phase (no auto-chain)
```

**Self-pacing:** between iterations the loop runs `/loop` in dynamic mode — no fixed cadence; sleeps long enough to avoid cache-miss thrash but wakes when there's something to do (per ScheduleWakeup guidance: 270s for active polls, 1200s+ for genuine idle).
