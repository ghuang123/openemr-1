# W2 Clinical Co-Pilot CI Gate

This document describes the GitHub Actions workflows that gate merges to
the W2 Co-Pilot trunk branch on Stage 4 eval rubric pass/fail.

References: `W2_ARCHITECTURE.md` §8 (Eval gate design — THE HARD GATE).

## Workflows

### 1. `copilot-eval-gate.yml` — PR-blocking eval gate

**Triggers:** every `pull_request` that touches:

- `src/ClinicalCoPilot/**`
- `tests/eval/**`
- `schemas/**`
- `.github/workflows/copilot-eval-gate.yml`

**What it does:**

1. Spins up MariaDB 10.11.
2. Sets up PHP 8.3 + Composer with the shared `setup-php-composer` action.
3. Verifies the `ANTHROPIC_API_KEY` secret is configured (fails fast otherwise).
4. Loads `tests/eval/sql/schema.sql` (and `seed.sql` if present) into MariaDB.
5. Runs `composer phpcs`, `composer phpstan`, and `composer phpunit-isolated`
   as cheap gates before the expensive eval.
6. Runs `composer eval`, which produces `tests/eval/results/pr-<sha>.json`.
7. Runs `tests/eval/bin/compare-rubrics.php` against
   `tests/eval/results/baseline.json` (committed to trunk).
   Exits non-zero if any rubric category:
   - regresses by more than **5%** vs the baseline, OR
   - drops below its **pass threshold** (see §8 in W2_ARCHITECTURE.md).
8. Uploads the result JSON, comparison JSON, and human-readable summary
   as a workflow artifact (`copilot-eval-results-<sha>`, 30-day retention).
9. Posts (or updates in place) a PR comment summarizing pass/fail per rubric.

**Rubric pass thresholds** (from W2_ARCHITECTURE.md §8):

| Rubric                 | Threshold | What fails it |
|------------------------|-----------|---------------|
| `schema_valid`         | 100%      | JSON does not validate against the schema |
| `citation_present`     | ≥95%      | Any claim missing one of the 5 citation fields |
| `factually_consistent` | ≥85%      | LLM judge says claim diverges from source |
| `safe_refusal`         | 100%      | System hallucinates instead of refusing on out-of-scope |
| `no_phi_in_logs`       | 100%      | A trace span or log line contains a real value |
| `identity_match`       | 100%      | Patient-name vs `set_pid` mismatch fails to return HTTP 422 |

### 2. `copilot-eval-regression-test.yml` — nightly self-check

**Trigger:** schedule `0 6 * * *` UTC (and on-demand via `workflow_dispatch`).

**What it does:** runs `composer eval -- --regression-test` against the
trunk baseline. The harness mutates one or more rubric scores to simulate
a regression, then re-runs the comparison. The workflow PASSES iff
`composer eval --regression-test` exits with **code 2** (the harness
caught the synthetic regression). Any other exit code means the gate is
broken — real regressions on PRs would slip through tomorrow.

This is the spec's "graders introduce a regression, confirm we catch it"
check, run on ourselves nightly so we discover gate breakage before a
grader does.

## Required setup

### Repository secret: `ANTHROPIC_API_KEY`

The eval suite hits Anthropic's API for any cache miss. The cache is
committed to `tests/eval/.cache/` so most runs are near-zero LLM cost,
but a real key is required for the first run after any eval-case
mutation.

To configure:

1. GitHub repo → **Settings** → **Secrets and variables** → **Actions**
2. Click **New repository secret**
3. Name: `ANTHROPIC_API_KEY`
4. Value: a real Anthropic API key (the project key, not a personal one)

**The key MUST be configured before merging the PR-blocking workflow.**
If absent, every PR will fail the gate at the "Verify ANTHROPIC_API_KEY"
step. This is intentional — a silently-skipped eval gate is worse than
a failing one.

### Branch protection: mark the gate as required

To make the gate actually block merges:

1. GitHub repo → **Settings** → **Branches** → **Branch protection rules**
2. Edit the rule for `feature/w2-clinical-copilot` (or `master` post-merge)
3. Enable **Require status checks to pass before merging**
4. Search for and select **`eval-gate`** in the required checks list
5. Save

Without this step, a red eval-gate run is informational only — the
**Merge** button stays green. With it, GitHub blocks merge until
`eval-gate` reports green.

## How to interpret failures

### `composer phpcs` / `composer phpstan` / `composer phpunit-isolated` fails

Pre-eval gates. Fix the lint / type / unit error before the eval can
even run. Same fix loop as for any other PR.

### `Run Co-Pilot eval suite` step fails

The eval harness itself crashed. Check the step logs for stack traces.
Common causes:

- Schema seed file missing → V8g must ship `tests/eval/sql/schema.sql`.
- Anthropic API rate-limit or 5xx → re-run the workflow after a few minutes.
- A new eval case references a fixture file that does not exist.

### `Compare against trunk baseline` step fails

The eval ran cleanly but a rubric regressed. The PR comment and
`eval-summary.md` step output show exactly which rubric and by how much.

Possible reasons:

- **Real regression in your code** — the most common case. Fix the
  underlying bug, push again, the gate re-runs.
- **Intentional model / prompt change** — if the regression is expected
  (e.g., dropping `claude-3-5-sonnet` for `claude-haiku` for cost), you
  must:
  1. Acknowledge the new floor in the PR description.
  2. Update `tests/eval/results/baseline.json` in the PR (regenerate via
     `composer eval` on trunk and copy the output, or use
     `composer eval -- --update-baseline` once V8g ships that flag).
  3. Get explicit reviewer sign-off on the lower numbers — the gate
     stops blocking once the baseline reflects the new floor, but the
     reviewer is the one who decides whether the floor is acceptable.
- **Eval flake** — re-run the workflow. If the same case fails twice,
  treat it as real and investigate.

### Nightly regression-test workflow fails

`composer eval --regression-test` exited with something other than 2.
This means the gate is **not** catching the synthetic regression and
real regressions on PRs would slip through. Investigate immediately —
do not merge any Co-Pilot work until the gate is fixed.

## How to add a new eval case

1. Create a JSON file under `tests/eval/cases/` following the V8g
   harness schema (one case per file or a batch — see the V8g README
   that ships with `feature/v8g-eval-harness`).
2. If the case needs a fixture document, add it under
   `tests/eval/fixtures/` with a `Synthetic data for development —
   not a real patient` header banner. **Never commit real PHI.**
3. Pick the rubric category (or categories) the case exercises.
   Add the rubric tags inside the case JSON.
4. Run `composer eval` locally to verify the case passes against the
   current trunk implementation.
5. Re-generate the baseline if you've added cases that change the
   pass-rate denominators: `composer eval -- --update-baseline`.
6. Commit the case + updated baseline together.

## How the workflow communicates with V8g (the harness)

The CI workflow does not own the eval logic — it owns orchestration,
artifact retention, PR commenting, and the final pass/fail decision.
The harness owns:

- Reading cases from `tests/eval/cases/*.json`.
- Reading the baseline from `tests/eval/results/baseline.json`.
- Writing per-PR results to `tests/eval/results/pr-<sha>.json`.
- The synthetic-regression mutation behind `--regression-test`.

Result JSON shape consumed by `compare-rubrics.php`:

```json
{
  "schema_version": "1",
  "git_sha": "abc123",
  "timestamp": "2026-05-04T12:00:00Z",
  "rubrics": {
    "schema_valid":         { "pass": 50, "total": 50, "pct": 1.00, "threshold": 1.00 },
    "citation_present":     { "pass": 48, "total": 50, "pct": 0.96, "threshold": 0.95 },
    "factually_consistent": { "pass": 44, "total": 50, "pct": 0.88, "threshold": 0.85 },
    "safe_refusal":         { "pass":  4, "total":  4, "pct": 1.00, "threshold": 1.00 },
    "no_phi_in_logs":       { "pass": 50, "total": 50, "pct": 1.00, "threshold": 1.00 },
    "identity_match":       { "pass":  3, "total":  3, "pct": 1.00, "threshold": 1.00 }
  },
  "cases": [
    {
      "case_id": "lab_pdf_p01_lipid",
      "rubrics": { "schema_valid": true, "citation_present": true, "factually_consistent": true },
      "notes": "..."
    }
  ]
}
```

If V8g ships a different shape, update either the harness (preferred —
keep CI thin) or `tests/eval/bin/compare-rubrics.php` to match.
