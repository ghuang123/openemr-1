# Co-Pilot Redesign — Working Conventions

**Why this file exists:** so future-me, future-Grace, and any subagent working on this branch starts with the same protocol — instead of re-learning lessons mid-deploy.

---

## The Evidence Log (mandatory, every phase)

Before declaring a phase done, produce a 7-row table. No exceptions. If a row is `n/a`, say why.

| # | Layer | Artifact |
|---|---|---|
| 1 | Disk | `git diff --stat` summary; file paths; `wc -l` on each |
| 2 | Build | Railway deploy ID; image digest; build-log line confirming COPY ran |
| 3 | Render | `curl` of authenticated live HTML containing the new class/marker/text I added |
| 4 | Stability | 3 stability checks 30s apart on the live URL — same active deploy ID + same content each time |
| 5 | Visual | Screenshot of the actual feature in the live URL (saved to disk, path included) |
| 6 | Trace | **Langfuse trace ID + URL + expected span name(s) confirmed via API.** Use `curl https://cloud.langfuse.com/api/public/traces?...` with the basic-auth keys to fetch by trace_id; assert the expected span tree structure exists. Score(s) verified where applicable (e.g., `copilot_helpfulness` for Phase D.1) |
| 7 | Sad path | One negative path tested (empty input / network drop / missing field / error state) with the result |

If I claim a phase done without all 7, **Grace says "show me the evidence log"** and I have to produce it before moving on.

---

## Stuck Protocol (mandatory)

When something doesn't work as expected:

1. **Read the verifier/error report verbatim.** If it names a file:line or selector, act on it directly.
2. **Pull evidence with tools** before re-spawning anything (CSS 404? curl. Railway not updating? `railway status --json` + `railway logs --build` first. Trace missing? `langfuse_health` AJAX + env vars).
3. **Re-spawn implementer or apply fix once.** ONE retry.
4. **If second attempt also fails: HALT.** Surface to Grace with: report + evidence pulled + hypothesis + 2 options. **Never blind third try.**

**Hard halt triggers — surface immediately, no retry:**
- Push attempt to `feature/w2-clinical-copilot` without explicit approval
- Any `--force` or `--no-verify` git operation
- Container or Railway service in unverified state
- Same symptom repeats twice (e.g., 404 on the same asset)
- Langfuse trace fails to appear after triggering the right action

---

## Pre-flight (every phase entry)

Before writing any code:

1. **Memory check.** Pull relevant memory entries; verify each one matches current reality with a tool call. Memory is a starting hypothesis, not authority.
2. **Worktree-link check.** `cat ~/.railway/config.json | jq '.projects | keys'` — confirm this worktree path is registered. If not: `railway link --project ... --environment ... --service ...` first.
3. **Pre-flight ping (Langfuse health is mandatory).** Hit the `langfuse_health` AJAX action → expect `{ok:true, enabled:true, ...}`. THEN trigger an existing Co-Pilot action (briefing on Bailey pid=37) → confirm Langfuse trace appears via `curl /api/public/traces?...`. If either fails, **HALT** — observability is broken before this phase adds to it.

## Langfuse — non-negotiable per phase

Every phase MUST add or preserve traceable spans + scores. **A phase is not done until:**

- Trigger the new feature once
- Capture `trace_metadata.trace_id` from the AJAX response
- Within 60 seconds, fetch `https://cloud.langfuse.com/api/public/traces/<trace_id>` (basic auth from `LANGFUSE_PUBLIC_KEY`/`LANGFUSE_SECRET_KEY` env vars)
- Assert: trace exists, expected root span name present, child spans match the pipeline shape, scores attached where the phase emits them
- Paste the trace URL into the evidence log

If a phase introduces a regression that prevents traces from emitting, that's a **hard halt trigger** — do not proceed.

---

## Branch & Push Discipline

- **Worktree:** `.claude/worktrees/copilot-drawer-redesign`
- **Branch:** `feat/copilot-drawer-redesign` (PR [#4](https://github.com/ghuang123/openemr/pull/4))
- **Push only to fork.** Never push to `feature/w2-clinical-copilot` without Grace's explicit "yes, push to W2" in the chat.
- **One commit per phase.** Verifier-passed before commit.
- **No force-push, no `--no-verify`.** Investigate hook failures, don't bypass.

---

## Verifier Pattern (mandatory per phase)

Every phase ends with a paired verifier subagent:

- **Implementer** writes code — does NOT commit, leaves working tree dirty
- **I review the diff** quickly for scope creep
- **Implementer commits + pushes**
- **`railway up` from linked worktree** (3-stability-check monitor)
- **Verifier** runs E2E against the LIVE Railway URL using `openemr-copilot-e2e` skill
  - Happy path scenarios
  - Sad path scenarios
  - Returns the 7-row evidence log
- **If verifier passes:** mark phase complete, surface evidence log to Grace, await go for next phase
- **If verifier fails:** stuck protocol kicks in

---

## Known traps (read these first)

- **`railway up` from unlinked worktree** silently uploads parent repo. Always `railway link` per worktree.
- **`public/themes/` is a docker named volume locally** — `npm run build` on host doesn't reach the container. `docker cp` the built files in.
- **Phantom Railway redeploys** — within 5 min of `railway up`, a queued earlier deploy can land and overwrite. Always run 3-checks-30s-apart stability monitor.
- **Twig template cache.** OpenEMR caches compiled twig in the `sites/default/documents/smarty/` volume. If a template change doesn't surface visually after deploy, that cache may need clearing.
- **Three-layer trust: DB → disk → frontend.** Verifying one layer ≠ verified done.

---

## When to update this doc

After every phase. If something surprising bit us, add a line to "Known traps." If we changed a process step, update it. The cost of stale conventions is higher than the cost of editing them.
