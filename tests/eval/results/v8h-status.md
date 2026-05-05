# V8h status — GitHub Actions PR-blocking eval gate

**Branch:** `feature/v8h-ci-gate`
**Worktree:** `.claude/worktrees/v8h-ci-gate`
**Trunk base:** `feature/w2-clinical-copilot` @ 27e1ccdbf

## Files shipped

| File | Purpose |
|------|---------|
| `.github/workflows/copilot-eval-gate.yml` | PR-blocking workflow; runs on `pull_request` for paths `src/ClinicalCoPilot/**`, `tests/eval/**`, `schemas/**`. Spins MariaDB, loads schema/seed, runs phpcs/phpstan/phpunit-isolated, runs `composer eval`, compares against `tests/eval/results/baseline.json`, uploads artifact, posts PR comment. |
| `.github/workflows/copilot-eval-regression-test.yml` | Nightly self-check on cron `0 6 * * *`; runs `composer eval -- --regression-test` and asserts exit code is **2**. Catches the case where the gate stops detecting regressions. |
| `docs/W2_CI_GATE.md` | Full operator docs: triggers, secrets setup, branch protection config, how to interpret failures, how to add new eval cases, contract with V8g result JSON. |

## CRITICAL — UNTESTED OVERNIGHT

**The PR-block functionality is UNTESTED OVERNIGHT.** GitHub Actions
workflows can ONLY be exercised live by opening a PR (or being on a
branch with the workflow merged into trunk and pushing). I cannot run
this from a local Docker environment.

**First verification happens when Grace opens the first PR with this
workflow merged into trunk.** Before that PR can succeed:

1. The PR-blocking workflow file (`copilot-eval-gate.yml`) must be
   merged onto `feature/w2-clinical-copilot` (and eventually `master`).
2. The `ANTHROPIC_API_KEY` repository secret must be configured in
   GitHub repo Settings → Secrets and variables → Actions.
3. V8g must have shipped:
   - `composer eval` script in `composer.json`
   - `composer eval -- --regression-test` flag
   - `tests/eval/sql/schema.sql` (and optionally `seed.sql`)
   - `tests/eval/results/baseline.json` (committed to trunk)
   - `tests/eval/bin/compare-rubrics.php` script that the workflow
     invokes (or the workflow needs adjusting to whatever V8g calls
     the comparator).
4. Branch protection must be configured so `eval-gate` is a required
   status check; otherwise the workflow runs but does NOT block merge.

Until all four are in place, the gate is theoretical. Do not declare
victory on V8h until Grace has seen at least one green and one
deliberately-failing PR run end-to-end.

## What was tested locally

- **YAML syntax.** Both workflow files parse with `yaml.safe_load` cleanly.
- **actionlint.** Both files pass `actionlint` with zero warnings or
  errors. Same tool clean-passes the existing OpenEMR workflows
  (`copilot-phpunit.yml`, `phpstan.yml`) — confirming the toolchain is
  configured correctly.
- **Manual review.** The logical flow matches the W2_ARCHITECTURE.md §8
  spec: trigger on the right paths, set up MariaDB + PHP 8.3, run cheap
  gates (phpcs/phpstan/phpunit-isolated) before the expensive eval,
  invoke `composer eval`, compare against trunk baseline, fail on
  regression >5% or below threshold, upload artifact, post PR comment.

## Contract with V8g

The workflow assumes the V8g harness ships these touchpoints. If V8g
ships with different names/paths, update the workflow side (cheaper) or
the harness side (preferred — keeps CI thin):

| Workflow expects | V8g must provide |
|------------------|------------------|
| `composer eval` exists and runs | composer.json script |
| Result file at `tests/eval/results/pr-<sha>.json` (or fallback `latest.json`) | harness output path |
| `tests/eval/results/baseline.json` committed to trunk | baseline regen tool + initial commit |
| `tests/eval/sql/schema.sql` (and optional `seed.sql`) | minimal eval-only schema |
| `tests/eval/bin/compare-rubrics.php` with flags `--regression-tolerance=`, `--summary-output=`, `--json-output=` | comparator that exits non-zero on regression |
| `composer eval -- --regression-test` exits 2 iff synthetic regression caught | self-test path |

Result JSON shape consumed by the comparator (documented in
`docs/W2_CI_GATE.md`):

```json
{
  "schema_version": "1",
  "git_sha": "...",
  "timestamp": "...",
  "rubrics": {
    "schema_valid":         { "pass": 50, "total": 50, "pct": 1.00, "threshold": 1.00 },
    "citation_present":     { "pass": 48, "total": 50, "pct": 0.96, "threshold": 0.95 },
    "factually_consistent": { "pass": 44, "total": 50, "pct": 0.88, "threshold": 0.85 },
    "safe_refusal":         { "pass":  4, "total":  4, "pct": 1.00, "threshold": 1.00 },
    "no_phi_in_logs":       { "pass": 50, "total": 50, "pct": 1.00, "threshold": 1.00 },
    "identity_match":       { "pass":  3, "total":  3, "pct": 1.00, "threshold": 1.00 }
  },
  "cases": [ ... ]
}
```

## Cost

$0 — no LLM calls made during this build.

## Deferred items / known gaps

- **Cost-saving fast lane:** brief mentions `composer eval -- --skip-retrieval`
  for extraction-only PRs (~24 cases, near-$0). Not wired into the workflow
  yet; would require either a path filter or a label-based dispatch. Left
  for a follow-up after V8g lands and we know the actual run cost.
- **Caching the eval cache.** Once V8g ships `tests/eval/.cache/`, an
  `actions/cache` step keyed on `tests/eval/cases/**` hash would let
  consecutive PRs reuse extraction results across runners. Defer until
  V8g defines the cache layout.
- **`tests/eval/sql/schema.sql`.** Workflow fails fast if missing — V8g
  owns shipping it. Pseudo-step is in place; no actual schema yet.

## Risks

1. **Eval flake.** Anthropic API can return transient 5xx. Workflow does
   not auto-retry — a single flaky case fails the gate. Document this in
   PR-comment template (already in `docs/W2_CI_GATE.md`: "Eval flake —
   re-run the workflow").
2. **Cost surprise.** First-time runs after eval-case mutation hit the
   API uncached. With 50 cases at ~$1.40/run and ~4 PRs/day, cost ceiling
   is ~$30/sprint. Brief acknowledges this.
3. **Branch-protection drift.** If someone disables the required check
   in repo settings, the gate silently stops blocking. Mitigation: the
   PR comment serves as a visible signal, but the actual block depends
   on settings discipline. Recommend documenting in CONTRIBUTING.md.

## Ready for handoff

Files staged on `feature/v8h-ci-gate` branch in the dedicated worktree.
NOT committed yet — Grace decides when to push and PR.
