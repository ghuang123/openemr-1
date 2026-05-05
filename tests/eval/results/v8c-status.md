# V8c — Co-Pilot Drawer UI (sources sub-panel) — STATUS

**Status:** OK (stub-mode green; integration with V8b pending merge)
**Branch:** `feature/v8c-drawer-ui` (worktree at `.claude/worktrees/v8c-drawer-ui`)
**Date:** 2026-05-04
**Time spent:** ~75 min
**Cost:** $0 (no LLM calls; UI-only build verified against stub data)

## What was built

A new sources sub-panel inside the existing W1 Co-Pilot drawer. When the drawer
opens, the panel shows badges and fact chips driven by a stub-or-real
`?action=list_sources` JSON response. The W1 briefing prose is untouched.

### Files (worktree → these paths in `feature/v8c-drawer-ui`)

| Path | Kind | Purpose |
|------|------|---------|
| `templates/patient/copilot/panel.html.twig` | MODIFIED | Add new `<section id="cp-sources">` after `cp-briefing-text`. Add `<link>` for new CSS, inline stub-loader, and `<script>` for new JS. **W1 markup untouched.** |
| `public/copilot/css/copilot-sources.css` | NEW | Sub-panel styles, namespaced under `.cp-sources*`. |
| `public/copilot/js/copilot-sources.js` | NEW | State controller (LOADING / EMPTY / HAS_NEW / HAS_RETRIEVED / MIXED / ERROR), fact-chip renderer with V8i citation hooks, extract-flow with confirmation modal. |
| `public/copilot/js/__test_stubs__/list_sources_stub.js` | NEW | Hard-coded JSON for pid 30/37/39 matching the V8a seed shape. Loaded only when `?stub=1` URL param is set. |
| `tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` | NEW | Panther test: login → finder → open patient → click drawer → assert sub-panel state and chip data attrs → screenshot. Runs against an inline stub (no V8b dependency). |

### State coverage

The controller renders all six states from the brief:

- **LOADING** — spinner + "Detecting sources…"
- **EMPTY** — "No documents attached. Upload via the Documents tab to enable extraction."
- **HAS_NEW** — "📄 N new source(s) detected: <filename>" + `[Extract & cite]` button
- **HAS_RETRIEVED** — "✅ N source(s) retrieved" + collapsed fact chips
- **MIXED** — both badges
- **ERROR** — "Couldn’t load sources. Retry?" + retry button (sanitized message; raw error stays in `console.warn`)

### Fact-chip data attributes (V8i hook surface)

Each chip carries: `data-source-type`, `data-source-id`, `data-page`,
`data-region`, `data-quote`. V8i's `pdf-citation-modal.js` (already in trunk
under `public/copilot/js/`) can attach a click handler at any point — V8c
deliberately does not bind a click handler so V8i owns the modal interaction.

### Extract flow

1. Click `[Extract & cite]`
2. Confirmation modal: "Extract <filename>? (~$0.025, ~10s)" — yes / cancel
3. On yes: button replaced with spinner + "Extracting… ~10s"
4. POST `?action=attach_and_extract` with `csrf_token_form` + `document_id` + `doc_type` + `pid`
5. On 200 ok: re-load list, then call `window.CP._regenerateBriefing()` if exposed, otherwise click `#cp-generate-btn`. Fail-soft on regen errors.
6. On error: re-enable button, show toast with sanitized message, log raw error via `console.warn`.

### Stub mode

Two ways to flip into stub mode:
- URL query `?stub=1` (or `?stub=true`) — the inline twig loader picks up the stub script automatically. No code change needed in production.
- `window.__COPILOT_TEST_STUB__ = true` — set before the drawer opens. The controller reads `useStub` lazily at `load()` time so test code can flip the toggle after page init.

The lazy-evaluation choice means the runtime cost in production is exactly one
URLSearchParams lookup per drawer-open. After V8b merges, removing stub support
is a one-line change.

## Verification

| Check | Command | Result |
|-------|---------|--------|
| PHP syntax | `php -l tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` | green |
| Twig parse | `php -r "Twig::parse(file_get_contents(panel.html.twig))"` | green |
| PHPCS | `vendor/bin/phpcs --standard=phpcs.xml.dist tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` | green (0 errors) |
| PHPStan level 10 | `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` | green (0 errors, **no new baseline entries**) |
| ESLint | `node_modules/.bin/eslint --quiet public/copilot/js/copilot-sources.js public/copilot/js/__test_stubs__/list_sources_stub.js` | green (0 errors) |
| Stylelint | `node_modules/.bin/stylelint public/copilot/css/copilot-sources.css` | green (0 errors) |
| Panther test (stub mode) | `vendor/bin/phpunit --testsuite e2e tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` | **6/6 PASS** (Login + 3 patient tests + W1-still-works + JS-console-clean) |
| Apache error log | `tail -60 /var/log/apache2/error.log` | no NEW v8c-specific warnings (existing W1 noise unchanged) |

### Panther test output

```
Co Pilot Sources Panel
 ✔ Login authorized
 ✔ Sources panel for pid 30 bosco
 ✔ Sources panel for pid 37 bailey
 ✔ Sources panel for pid 39 bergstrom
 ✔ W 1 briefing markup still present
 ✔ Js console clean

OK (6 tests, 14 assertions)
```

### Screenshots captured

- `tests/eval/screenshots/v8c-pid30-sources.png` (HAS_RETRIEVED state, 2 sources, fact chips)
- `tests/eval/screenshots/v8c-pid37-sources.png` (HAS_NEW state, 1 source, extract button)
- `tests/eval/screenshots/v8c-pid39-sources.png` (EMPTY state)

## What's pending

1. **V8b integration test** — once V8b lands `?action=list_sources` and `?action=attach_and_extract`, re-run the Panther suite WITHOUT `__COPILOT_TEST_STUB__` to confirm the controller talks to the real endpoint shape correctly. The expected JSON shape is documented in V8b's section of OVERNIGHT_BRIEF.md and matches the stub.
2. **V8i citation modal binding** — V8c renders chips with all five data-* attributes; V8i adds the click handler. No coordination beyond the data-attr contract is needed.
3. **W1 briefing-regen hook** — current code prefers `window.CP._regenerateBriefing()` if defined, otherwise clicks `#cp-generate-btn`. The latter is the safe fallback; the former is a hint W1 may add later.

## Decisions worth flagging

- **Lazy stub-mode detection.** `useStub` is recomputed on every `load()` so tests can flip `window.__COPILOT_TEST_STUB__` after init. Production cost: one URLSearchParams lookup per drawer-open.
- **Helper `execStringScript()` / `execIntScript()` / `execBoolScript()`** in the test class. Centralizes the `mixed → typed` narrowing so we avoid 30+ baseline entries against PHPStan level 10.
- **`WebDriverException` instead of `\Throwable`** for non-rethrow catches. Avoids the project's `forbiddenCatchType` rule while staying narrow enough that an unrelated `Error` would surface.
- **No new top-level public folder convention introduced** — `public/copilot/js/` and `public/copilot/css/` already exist (V8i lives there). V8c adds `copilot-sources.js`, `copilot-sources.css`, and `__test_stubs__/list_sources_stub.js` alongside V8i's files.

## How to integrate

1. Merge V8a (seed) → trunk.
2. Merge V8b (AJAX endpoints) → trunk.
3. Merge V8c (this branch).
4. Re-run `vendor/bin/phpunit --testsuite e2e tests/Tests/E2e/ClinicalCoPilot/CoPilotSourcesPanelTest.php` to confirm it still passes against the real `list_sources` response. The stub-injection in the test makes this a no-op (the test pins itself to stub data), so a follow-up task should add a `--without-stub` variant once V8b is stable.
