# Testing, Regression, Eval, and Hook Rules

This policy defines how to design high-signal quality checks for Clinical Co-Pilot.

## Non-Negotiable Rule

A PR must be rejected if any new/changed check does not include:

- **Risk covered** (what failure mode this catches)
- **Deterministic setup** (or explicit controls if probabilistic)
- **Clear assertion** (what exactly passes/fails)
- **Actionable failure message** (what to run or change next)
- **Owner** (who maintains this check)

A PR must also include reviewer-visible evidence for each new/changed blocking check:

- command used to run it
- passing output or artifact path
- for regression tests: evidence that the test fails before the fix
- for hooks: transcript showing both allow and deny behavior when practical

If evidence is missing, stale, or not reproducible from the PR, reject the PR.

## Core Principles

- Every check maps to one concrete risk.
- Every failure should be actionable in under 5 minutes.
- Deterministic checks are preferred; probabilistic checks need controls.
- Checks must run at the correct lifecycle point (commit, push, CI, deploy).
- Human review remains required for doctor-value and readability judgments.

## Risk Tiers (Use to Choose Gates)

- **S1 - Safety critical**: can cause unsafe clinical suggestion or hidden uncertainty.
- **S2 - Workflow critical**: breaks doctor workflow, panel behavior, or deploy parity.
- **S3 - Quality/ergonomics**: readability, polish, non-blocking quality concerns.

Minimum gate by tier:

- **S1**: isolated + integration + E2E sad/happy + eval artifact + human reviewer
- **S2**: isolated + targeted integration + one E2E flow
- **S3**: isolated or integration at lowest sufficient layer

Risk tier must be reviewer-approved. When uncertain, choose the higher tier.

Automatic **S1** triggers:

- prompt, validator, fallback, or confidence/risk-presentation changes
- changes that can hide uncertainty or increase clinical certainty
- changes that affect medication, vitals, diagnosis, allergy, or care-plan interpretation

Automatic **S2** triggers:

- panel rendering, session, clarify, API contract, deploy parity, or doctor workflow changes

A PR must be rejected if the declared tier is lower than these triggers.

Any PR that changes clinical behavior, fallback behavior, confidence/risk display, prompt behavior, validator rules, API contracts, or deployment hooks must declare one of:

- required checks added/updated for the declared risk tier
- written no-test justification showing existing checks already cover the risk

"No tests needed" is never valid for S1 changes.

## Layered Test Strategy

### Unit / Isolated Tests

Use for pure logic and rule behavior.

Good examples:

- validator rule triggers
- fallback normalization behavior
- dedupe and formatting invariants
- confidence-score computation

Required properties:

- no network calls
- no external mutable state
- clear Given/When/Then setup
- explicit assertions (no assertion-free smoke tests)
- fast execution (< 200ms per test in typical cases)

### Integration Tests

Use for component contracts and API payload consistency.

Good examples:

- session -> briefing -> clarify payload shape
- status/fallback/confidence fields exist and are bounded
- controller and service wiring behavior

Required properties:

- contract assertions on JSON fields and status codes
- no UI selector coupling
- reproducible fixture setup
- no mocking away the system-under-test boundary

### End-to-End (E2E) Tests

Use for real doctor workflow behavior.

Good examples:

- panel opens from chart
- briefing renders trust rail and key cards
- clarify flow returns and renders response
- session-expired/error paths show safe UX

Required properties:

- stable selectors (`id` preferred)
- wait on state transitions, not sleeps
- screenshot/artifact capture on failure
- at least one sad-path flow for S1/S2 changes

## Regression Test Rules

For each fixed production bug, add a regression test that:

1. reproduces the old bug with minimal fixture data
2. fails before fix and passes after fix
3. uses bug-specific naming
4. includes evidence of pre-fix failure (log, commit comparison, or reviewer reproduction)

Naming pattern:

- `test<Area><BugBehavior><ExpectedResult>()`

Examples:

- `testSafeFallbackDeduplicatesMedicationLines`
- `testSafeFallbackFiltersImplausibleVitals`

Anti-patterns:

- snapshot-only tests without semantic assertions
- mixed-scope tests validating unrelated behavior together
- retries/sleeps used to hide flakiness

## Eval Rules (Doctor-Value)

Evals are not replacements for tests; they measure utility/safety at scenario level.

Every eval run must define:

- cohort scope (which patients, why these patients)
- scored rubric and minimum passing threshold
- disqualifying failures (for example: unsafe certainty escalation)
- artifact paths (`json`, `md`, screenshots as needed)
- environment (`local` vs `railway`) and timestamp
- reviewer identity for human judgment sections
- exact scenario/patient identifiers or fixture paths
- prompt/version/model/config used
- scoring procedure (including subjective scorer process)
- rerun command
- failed case IDs in pass/fail summary

Eval approval requires at least one reviewer to confirm the artifact can be rerun or manually audited from recorded inputs.

Golden criteria should include:

- trust rail present
- actionable output present
- fallback still readable and clinically useful
- no duplicate/noisy rendering artifacts

## Flake Policy

- Any check that fails nondeterministically twice in 7 days must be:
  - fixed, or
  - quarantined from blocking status with owner + due date.
- Flaky checks must not remain silently blocking without triage notes.

## Hook Rules

Hooks enforce process; they do not replace engineering judgment.

A blocking hook is only valid if it is:

- version-controlled
- executable in a clean checkout
- invoked by the documented lifecycle path
- fail-closed on missing dependencies, malformed config, or unexpected output
- covered by at least one negative-path transcript showing it blocks bad input

Hooks that only print warnings, depend on unstated local state, or are bypassed in normal deploy path do not satisfy this policy.

### Pre-commit hook

- fast local checks only (lint, syntax, formatting)
- target runtime: < 10 seconds

### Pre-push hook

- drift checks + key isolated suite
- target runtime: < 90 seconds
- no long browser/network-heavy flows

### Pre-deploy hook

- deployment preflight only (tool/config/env sanity)
- target runtime: < 60 seconds
- machine-parseable output when platform requires it
- must print remediation steps on failure

### Hook output contract

Blocking hooks must emit:

- check name
- failed condition
- reproduce command
- remediation command
- exit code semantics (`0` allow, non-zero deny)

## Good vs Bad Rubric

| Type | Good | Bad |
|---|---|---|
| Isolated | One rule/invariant, explicit assertion, deterministic | Tests framework/mock behavior, broad snapshots |
| Integration | Real contract assertions, reproducible fixtures | Mocked-away boundaries, UI coupling |
| E2E | Stable selectors, state waits, failure artifacts | Sleeps, brittle selectors, happy-path-only |
| Regression | Reproduces named bug with pre-fix evidence | Generic test with no proof it guards bug |
| Eval | Fixed cohort, scored threshold, artifacts + reviewer | Subjective notes, cherry-picked easy cases |
| Hook | Fast, deterministic, actionable failures | Opaque failures, hidden deps, format errors |

## Human-in-the-Loop Control Points

Required human review triggers:

- fallback readability changes
- confidence/risk presentation changes
- prompt/validator rule additions
- release candidate deployment

Human review checklist:

- Would a doctor act correctly from this output?
- Is uncertainty explicit and not hidden?
- Are actions specific and chart-updatable?
- Is any visible text noisy, duplicated, or misleading?
- Does this match the declared risk tier gate?

## 3-Minute Reviewer Checklist

Before approval, verify:

1. Risk tier declared (`S1/S2/S3`) and justified.
2. New checks include risk covered + owner.
3. Failures are actionable from output alone.
4. No flaky behavior or hidden dependency smells.
5. Required gate for tier is satisfied.
