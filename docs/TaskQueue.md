# Clinical Co-Pilot — Langfuse Closed-Loop TaskQueue

> **For agentic workers:** REQUIRED SUB-SKILL: Use `superpowers:subagent-driven-development`. Each Task is dispatched as a fresh Sonnet 4.6 subagent. Tier validation gates use the golden cohort eval (`scripts/doctor_value_eval.py`) — a Tier is not "done" until the gate passes.

**Goal:** Convert the Co-Pilot from "system that observes itself" to "system that learns from doctor judgment" via a closed feedback loop wired to Langfuse.

**Architecture:** Build incrementally on the existing OTel + Langfuse stack. Add doctor-feedback signals as new Langfuse score families (separate from runtime self-judgment scores). Run a Karpathy-style autoresearch loop: deploy → golden eval runs against Railway → eval scores emit to Langfuse → regression gate blocks merges that drop quality.

**Tech Stack:** PHP 8.x (OpenEMR backend), Vanilla JS + jQuery (panel), Python 3.x (eval runner), Langfuse Cloud HIPAA tier, OTel Batch Processor, GitHub Actions.

**Companion docs:**
- `docs/LANGFUSE_GUIDE.md` — what we currently track, why, sessions integration
- `docs/COPILOT_OBSERVABILITY_EXECUTION_PLAN.md` — original phased plan
- `docs/COPILOT_HELPFULNESS_EVAL_RESULTS.md` — golden cohort baseline
- `docs/COPILOT_PROPOSAL_SCHEMA.md` — canonical schema for the post-visit agent flow
- `docs/superpowers/specs/2026-05-01-tomorrow-planning-input.md` — **research stash for next planning session** (LLM-judge eval, schema drift, latency, audit-log hardening, alerting design)

---

## Production Verification Queue

> **Rule:** These items CANNOT be checked off until manually confirmed in the live Railway production environment. Code being correct is necessary but not sufficient — each requires a human eyeball on the deployed site.

- [ ] **P-1 Commit tooltip visible on Railway** — After clicking "Commit Accepted" on proposals, each card must show green text: `Updated by session summary • [date/time]`. Steps to verify: (1) ensure Railway rebuilt from commit `66e3981` (not just restarted); (2) open a patient, generate proposals, accept one, click Commit; (3) confirm green inline text appears below the proposal card. **Blocked until Railway redeploy from latest push completes.**

- [ ] **P-2 Langfuse model pricing configured** — No code change needed. In Langfuse Project Settings → Models, add input/output price per token for each model used (e.g. `claude-3-5-sonnet-20241022`). Langfuse auto-computes cost from token counts × price. After configuring, trigger a briefing and verify cost appears non-zero in Langfuse trace detail. **Blocked until operator adds model pricing in Langfuse dashboard.**

- [ ] **P-3 In-visit insights visible on Railway** — Requires `COPILOT_VOICE_SCRIBE_ENABLED=1` set in Railway dashboard → Variables. Without it, backend returns `voice_scribe_enabled: false`, JS disables the insight rail entirely. After setting and redeploying: start a session, speak for 15s, confirm insight cards appear in the "In-Visit Insights" rail. **Blocked until env var is set + Railway redeploy.**

- [ ] **P-4 STT quality delta + Langfuse tracking confirmed end-to-end** — Code in `TranscriptPersistenceService::recordTranscriptQuality()` and `copilot_transcript_quality` table is deployed. Verify by: (1) running `railway run php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php` and confirming all assertions pass; (2) checking Langfuse for trace spans that include `openemr.copilot.stt_similarity_score` attribute (if wired). **Blocked until Railway has latest image.**

---

## Deferred to next planning session (acknowledged, not lost)

These are intentionally **not done tonight**. Each has a research-backed plan in the planning-input doc above.

- [x] **Production audit-log hardening (MVP)** — `ChartWriteAuditService` shipped with W6 (`f15a2a8a0`..`2db5eb5e8`) and wired into `PostVisitChartWriter` (`f4678ff63`). Writes encrypted rows to `copilot_chart_audit` via a minimal `CryptoGen` stub (AES-256-CBC, no HMAC). **Production-grade hardening still required:** swap the stub for upstream OpenEMR's full `CryptoGen` (encrypt-then-MAC + key files in `sites/<site>/documents/logs_and_misc/methods/`), and refactor to use `recordWrite($write, callable)` instead of `recordApproval()` so audit-first-then-write transaction wrapping is enforced. **Required before real PHI.**
- [ ] **DB schema drift fix** — apply 12 sequential upgrade scripts (5.0.0 → 8.1.1) via standalone PHP runner to bring local Docker DB to schema parity with code. Preserves all 40 patients.
- [ ] **LLM-as-judge eval layer** — add 5-criterion clinical-quality rubric scored by `claude-opus-4`. Closes the gap between "system passes regression tests" and "output is clinically useful."
- [ ] **Latency optimizations** — top 3: streaming LLM response (~3,000ms perceived gain), pre-warm cache on nurse check-in, decouple reminders from cache hash.
- [ ] **Production alerting + monitors** — 5 critical Langfuse-backed alerts + 4 SLOs + daily health report.
- [ ] **Reminder text humanization (P1, surfaced 2026-05-01 from Railway test)** — `EvidenceAssembler::fetchClinicalReminders()` falls back to raw DB keys when `list_options` lookup misses, producing LLM output like "Clinical reminders: do past due" in the briefing. Fix: add a hardcoded fallback map for `act_cat_*` keys (~20 lines in `EvidenceAssembler.php` lines 455-467). Defensive against incomplete seed data. **Effort: 30-60 min.** **High priority** — directly affects doctor trust on first read of the briefing.
- [ ] **Clarify section labeling consistency (P3, cosmetic)** — section eyebrow says "Ask a Follow-Up" but textarea placeholder says "Ask a chart-grounded question…". Pick one phrasing. 1-line fix in `templates/patient/copilot/panel.html.twig:1239`. **Effort: 5 min.**
- [ ] **Color-coded urgency tiers in panel (P2)** — extend existing CSS palette with 3 tiers (critical/urgent/standard) for reminders + clinician actions + patient questions. Pair color with leading icon (◯/△/⚠) so color-blind users still discriminate. Sort items by tier descending. NOT a liability — visual hierarchy is AHRQ/ONC SAFER best practice — risks are accessibility (WCAG 2.2 AA contrast, 8% color-blind population), not legal. Constraint: cap at 3 tiers, never use red for non-critical items. Test with browser accessibility audit before merge. Effort includes verifier rule updates to emit a `tier` field per flag. **File scope:** `panel.html.twig` CSS + flag rendering, `VerificationLayer.php` to attach tier to ClaimFlag.
- [ ] **Persistent session store on Railway (P1)** — Railway redeploys nuke `/tmp` PHP sessions, forcing every active user to re-login (and triggering "Site ID is missing" errors when they hit URLs without `?site=default`). Fix: `railway add redis` + configure PHP session handler to use Redis. Small change in PHP config + the env var. Eliminates redeploy session loss entirely. Surfaced 2026-05-01.
- [ ] **Restored upstream OpenEMR files cleanup (P3)** — Path A restoration on 2026-05-01 added ~150 MB of upstream files to working tree as untracked. They make `git status` noisy. Decision: either (a) add specific paths to `.gitignore` with negative globs preserving fork-customized files, or (b) commit them as the fork's complete tree. Don't block production but should be addressed for hygiene.
- [ ] **FHIR hybrid plan** — see `docs/FHIR_TOMORROW_HANDOFF.md`. Track 1 (read interface refactor) + Track 7 #1 (token budget guard) are foundational prerequisites. v1 deliverable: read-only against external FHIR sandbox for 4 resources; writes stay SQL. Sequencing dependencies (not durations) defined in the handoff doc. Ships when DoD criteria are met for every track in the dependency graph.

---

## How to use this document

1. **Tasks are checkboxes.** Tick `[x]` only when the task's acceptance criteria pass.
2. **Tiers have validation gates.** Before moving to the next Tier, run the gate at the end of the Tier. If it fails, do not proceed.
3. **Subagent dispatch:** Each Task is a discrete unit of work. Dispatch as a fresh Sonnet 4.6 subagent with:
   - The Task's "Files" list as scope
   - The acceptance criteria as success contract
   - Strict instruction: "Do not modify files outside the listed scope. Do not add features beyond the steps."
4. **Validation:** After each Task, the orchestrator (you) reviews the diff and runs the verification command. Subagents do not self-approve.
5. **Frequent commits:** Each Task ends with one commit. Tier validation gates produce a separate commit (`chore: tier N validation evidence`).

---

## The autoresearch loop (Karpathy-style)

```
┌──────────────────────────────────────────────────────────┐
│  1. ENGINEER ships a change (prompt, model, code)         │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  2. DEPLOY to Railway (production-like environment)       │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  3. EVAL runs golden cohort against deployed system       │
│     - 10-patient Playwright sweep (current baseline)      │
│     - Per-patient pass/fail on 7 checks                   │
│     - Trace IDs captured                                  │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  4. SCORES emitted to Langfuse                            │
│     - Runtime scores (already live)                       │
│     - Eval scores: doctor_eval_pass, doctor_eval_checks   │
│     - Doctor feedback scores (after Tier 2)               │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  5. REGRESSION GATE compares to baseline                  │
│     - PASS: merge proceeds                                │
│     - FAIL: CI blocks merge, alerts engineer              │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  6. DOCTORS use the system in production                  │
│     - Per-action accept/reject/flag (Tier 2)              │
│     - Per-clarify thumbs up/down (Tier 2)                 │
│     - Each action emits a Langfuse score linked to trace  │
└──────────────────────────────────────────────────────────┘
                         │
                         ▼
┌──────────────────────────────────────────────────────────┐
│  7. LANGFUSE TRENDS surface drift                         │
│     - Doctor acceptance rate dropping?                    │
│     - Fallback rate climbing?                             │
│     - Specific verification status correlating with       │
│       low acceptance?                                     │
└──────────────────────────────────────────────────────────┘
                         │
                         └─────────► back to step 1
```

The system is "closed-loop" once steps 5 (regression gate) and 7 (doctor signal trends) are operational. Tier 1 + Tier 2 are the minimum to close the loop.

---

# TIER 1 — Safety + quick wins

**Tier goal:** Lock the PHI guard with tests, ship 3 high-leverage micro-fixes, prove the foundation is stable before expanding scope.

**Tier validation gate:**
1. Run `./vendor/bin/phpunit --configuration phpunit.xml tests/Tests/Isolated/ClinicalCoPilot/` — all green
2. Deploy to Railway, trigger one briefing + one clarify on PID 7
3. Confirm in Langfuse UI:
   - Trace appears with `langfuse.session.id` populated and visible in the Sessions tab
   - Each score has an `id` field set (no duplicates if re-run)
   - `gen_ai.response.finish_reason` attribute on `llm.complete` span

---

## Task 1.1 — PHI canary tests for telemetry allowlist

**Why:** `isAllowedTelemetryKey()` at `src/ClinicalCoPilot/Service/CoPilotService.php:1004-1064` is the single PHI guard on the telemetry path. It has zero test coverage. A typo in a future refactor could silently bypass the allowlist and leak PHI to Langfuse.

**Files:**
- Create: `tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php`
- Reference: `src/ClinicalCoPilot/Service/CoPilotService.php` (read `isAllowedTelemetryKey`, `ALLOWED_EVENT_NAMES`, `setSafeCurrentSpanAttributes`)

**Steps:**

- [ ] **1.1.1** Read `CoPilotService.php` lines 50-61 (event allowlist) and 1004-1064 (key allowlist) to confirm current behavior.

- [ ] **1.1.2** Write failing test file `tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use PHPUnit\Framework\TestCase;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use ReflectionMethod;

final class TelemetryAllowlistTest extends TestCase
{
    private function callIsAllowedKey(string $key): bool
    {
        $method = new ReflectionMethod(CoPilotService::class, 'isAllowedTelemetryKey');
        $method->setAccessible(true);
        return $method->invoke(null, $key);
    }

    /** @dataProvider allowedKeyProvider */
    public function testAllowedKeysPass(string $key): void
    {
        $this->assertTrue($this->callIsAllowedKey($key), "Expected $key to be allowed");
    }

    public static function allowedKeyProvider(): array
    {
        return [
            ['openemr.copilot.request_type'],
            ['openemr.copilot.confidence_score'],
            ['gen_ai.system'],
            ['gen_ai.usage.input_tokens'],
            ['gen_ai.request.model'],
        ];
    }

    /** @dataProvider forbiddenKeyProvider */
    public function testForbiddenKeysAreBlocked(string $key): void
    {
        $this->assertFalse($this->callIsAllowedKey($key), "Expected $key to be BLOCKED");
    }

    public static function forbiddenKeyProvider(): array
    {
        return [
            'patient name'        => ['patient.name'],
            'patient dob'         => ['patient.dob'],
            'patient mrn'         => ['patient.mrn'],
            'chart text'          => ['chart.note_text'],
            'prompt content'      => ['llm.prompt'],
            'completion content'  => ['llm.completion'],
            'arbitrary key'       => ['user.email'],
            'http body'           => ['http.request.body'],
            'sql query'           => ['db.statement'],
            'plain word'          => ['name'],
            'capital prefix'      => ['OPENEMR.copilot.x'],
            'whitespace'          => [' openemr.copilot.x'],
        ];
    }
}
```

- [ ] **1.1.3** Run the test and verify it FAILS (because `isAllowedTelemetryKey` is private and `setAccessible(true)` may not work on a static method without method binding):

```bash
docker compose -f docker/development-easy/docker-compose.yml exec openemr sh -lc \
  'cd /var/www/localhost/htdocs/openemr && \
   ./vendor/bin/phpunit --configuration phpunit.xml \
   tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php'
```

Expected: failures (either "method not found" or assertion failures depending on current implementation).

- [ ] **1.1.4** Adjust the test to match the actual signature. If `isAllowedTelemetryKey` is `private static` — call via `ReflectionMethod::invoke(null, ...)`. If it's instance-level, instantiate. Read the actual method signature in `CoPilotService.php` and align the test before declaring "fail."

- [ ] **1.1.5** Verify the test now passes for allowed keys and fails for forbidden keys.

- [ ] **1.1.6** Add an event-allowlist test in the same file:

```php
public function testForbiddenEventNamesAreBlocked(): void
{
    $allowed = (new ReflectionClass(CoPilotService::class))
        ->getConstant('ALLOWED_EVENT_NAMES');
    $this->assertNotContains('chart.read', $allowed);
    $this->assertNotContains('llm.prompt_sent', $allowed);
    $this->assertNotContains('user.login', $allowed);
}

public function testKnownEventNamesAreAllowed(): void
{
    $allowed = (new ReflectionClass(CoPilotService::class))
        ->getConstant('ALLOWED_EVENT_NAMES');
    $this->assertContains('clinical_copilot.briefing_generated', $allowed);
    $this->assertContains('clinical_copilot.fallback_used', $allowed);
    $this->assertContains('clinical_copilot.cache_hit', $allowed);
}
```

- [ ] **1.1.7** Run full ClinicalCoPilot test suite: `./vendor/bin/phpunit tests/Tests/Isolated/ClinicalCoPilot/` — all green.

- [ ] **1.1.8** Commit:

```bash
git add tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php
git commit -m "test(copilot): add PHI canary tests for telemetry allowlist"
```

**Acceptance:** All allowed keys pass, all forbidden keys blocked, 12+ test cases run green in CI.

---

## Task 1.2 — Langfuse Sessions integration

**Why:** Two-line change unlocks Langfuse's Sessions tab, session-level cost rollups, and session-scoped scores. The session ID we need (`workflowSessionId = sha256(token | userId | pid)`) is already computed correctly — we just need to set it under Langfuse's expected key name.

**Files:**
- Modify: `src/ClinicalCoPilot/Service/CoPilotService.php` (allowlist + 2 attribute set calls)

**Steps:**

- [ ] **1.2.1** Open `src/ClinicalCoPilot/Service/CoPilotService.php` and locate `isAllowedTelemetryKey()` near line 1062. Current logic:

```php
private static function isAllowedTelemetryKey(string $key): bool
{
    return str_starts_with($key, 'openemr.copilot.')
        || str_starts_with($key, 'gen_ai.');
}
```

- [ ] **1.2.2** Extend the allowlist to permit `langfuse.session.id` and `langfuse.user.id` (only those two keys, not the full `langfuse.*` prefix — narrow allowlist):

```php
private static function isAllowedTelemetryKey(string $key): bool
{
    if ($key === 'langfuse.session.id' || $key === 'langfuse.user.id') {
        return true;
    }
    return str_starts_with($key, 'openemr.copilot.')
        || str_starts_with($key, 'gen_ai.');
}
```

- [ ] **1.2.3** Update the allowlist test (Task 1.1) to assert `langfuse.session.id` is allowed and `langfuse.tag.foo` is blocked. Run tests.

- [ ] **1.2.4** Locate the briefing root span attribute map at `CoPilotService.php:414-419` (search for `'clinical_copilot.briefing'` and the `setSafeCurrentSpanAttributes` call inside that block). Add `langfuse.session.id`:

```php
$this->setSafeCurrentSpanAttributes([
    'openemr.copilot.trace_schema_version' => $traceSchemaVersion,
    'openemr.copilot.request_id' => $requestId,
    'openemr.copilot.workflow_session_id' => $workflowSessionId,
    'openemr.copilot.turn_index' => 0,
    'langfuse.session.id' => $workflowSessionId,   // NEW
    // ... existing attrs
]);
```

- [ ] **1.2.5** Locate the clarify equivalent block (search for `'clinical_copilot.clarify'` near line 671-678) and add the same `langfuse.session.id` attribute with value `$workflowSessionId` and `'turn_index' => 1`.

- [ ] **1.2.6** Verify the change does not break existing tests: `./vendor/bin/phpunit tests/Tests/Isolated/ClinicalCoPilot/`.

- [ ] **1.2.7** Deploy to Railway. Trigger a briefing on PID 7 and a clarify on the same PID.

- [ ] **1.2.8** Verify in Langfuse UI:
  - Open the new trace
  - Navigate to **Sessions** tab in the Langfuse sidebar
  - Confirm the session ID matches the response's `trace_metadata.copilot_workflow_session_id`
  - Confirm the briefing trace and the clarify trace are grouped under the same session
  - Confirm session cost = sum of both trace costs

- [ ] **1.2.9** Commit:

```bash
git add src/ClinicalCoPilot/Service/CoPilotService.php tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php
git commit -m "feat(copilot/observability): wire Langfuse Sessions via langfuse.session.id"
```

**Acceptance:** Two traces from one visit appear grouped in Langfuse Sessions tab. No new test failures. PHI canary tests still pass.

---

## Task 1.3 — Score idempotency keys

**Why:** `LangfuseScoreEmitter::emitTraceScore()` posts to `/api/public/scores` without an `id` field. Per Langfuse API, omitting `id` means each POST creates a new record. Retried requests (network blip, queue retry, eval `--loop` mode) currently produce duplicate score records that corrupt aggregates.

**Files:**
- Modify: `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php`
- Test: `tests/Tests/Isolated/ClinicalCoPilot/LangfuseScoreEmitterTest.php` (create if absent)

**Steps:**

- [ ] **1.3.1** Read `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php` lines 40-60 to confirm the current payload shape.

- [ ] **1.3.2** Modify `emitTraceScore()` to compute and set an idempotency `id`:

```php
public function emitTraceScore(string $traceId, string $name, ...): void
{
    // ...existing guards...
    $payload = [
        'id'        => $this->buildScoreId($traceId, $name),
        'traceId'   => $traceId,
        'name'      => $name,
        'value'     => $value,
        'dataType'  => $dataType,
    ];
    if ($comment !== null) {
        $payload['comment'] = $comment;
    }
    // ...existing POST...
}

private function buildScoreId(string $traceId, string $name): string
{
    // SHA-1 short-hash to keep id <= 64 chars and stable per (trace, score)
    return substr(sha1($traceId . '|' . $name), 0, 32);
}
```

- [ ] **1.3.3** Write a unit test that asserts the same `(traceId, name)` pair produces the same `id`:

```php
public function testIdempotencyKeyStableForSameTraceAndName(): void
{
    $emitter = new LangfuseScoreEmitter(/* ... */);
    $r = new ReflectionMethod(LangfuseScoreEmitter::class, 'buildScoreId');
    $r->setAccessible(true);
    $a = $r->invoke($emitter, 'trace-abc', 'copilot_confidence');
    $b = $r->invoke($emitter, 'trace-abc', 'copilot_confidence');
    $this->assertSame($a, $b);
}

public function testIdempotencyKeyDiffersByName(): void
{
    $emitter = new LangfuseScoreEmitter(/* ... */);
    $r = new ReflectionMethod(LangfuseScoreEmitter::class, 'buildScoreId');
    $r->setAccessible(true);
    $a = $r->invoke($emitter, 'trace-abc', 'copilot_confidence');
    $b = $r->invoke($emitter, 'trace-abc', 'copilot_used_fallback');
    $this->assertNotSame($a, $b);
}
```

- [ ] **1.3.4** Run tests, all green.

- [ ] **1.3.5** Deploy to Railway. Trigger one briefing twice in rapid succession (same PID, same token). Verify Langfuse shows ONE record per score per trace, not two.

- [ ] **1.3.6** Commit:

```bash
git add src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php tests/Tests/Isolated/ClinicalCoPilot/LangfuseScoreEmitterTest.php
git commit -m "fix(copilot/observability): add idempotency id to Langfuse score POSTs"
```

**Acceptance:** Same trace + score name produces same `id`; retries de-duplicate in Langfuse.

---

## Task 1.4 — LLM finish_reason + retry events

**Why:** `OpenRouterClient` never extracts `choices[0].finish_reason`, so we can't distinguish `stop` (normal) from `length` (truncated, possible safety gap) or `content_filter` (blocked) in Langfuse. The silent fallback model switch in `OpenRouterClient.php:76-88` is also invisible to traces.

**Files:**
- Modify: `src/ClinicalCoPilot/Llm/OpenRouterClient.php`
- Modify: `src/ClinicalCoPilot/Llm/LlmResponse.php` (or wherever the response struct lives — verify before editing)
- Modify: `src/ClinicalCoPilot/Service/CoPilotService.php` (add to `ALLOWED_EVENT_NAMES`, set span attribute)

**Steps:**

- [ ] **1.4.1** Read `src/ClinicalCoPilot/Llm/OpenRouterClient.php`. Locate the response parsing block (around line 172-175 per agent audit). Confirm where `choices[0]` is extracted.

- [ ] **1.4.2** Read the response DTO (likely `src/ClinicalCoPilot/Llm/LlmResponse.php`). Add a `finishReason` field if absent:

```php
public function __construct(
    public readonly string $modelId,
    public readonly string $content,
    public readonly int $inputTokens,
    public readonly int $outputTokens,
    public readonly ?string $finishReason = null,   // NEW
) {}
```

- [ ] **1.4.3** Update `OpenRouterClient` to parse `finish_reason` and pass it through:

```php
$finishReason = $body['choices'][0]['finish_reason'] ?? null;
return new LlmResponse(
    modelId: $modelId,
    content: $content,
    inputTokens: $usage['prompt_tokens'] ?? 0,
    outputTokens: $usage['completion_tokens'] ?? 0,
    finishReason: is_string($finishReason) ? $finishReason : null,
);
```

- [ ] **1.4.4** In `CoPilotService.php`, find the `ALLOWED_EVENT_NAMES` constant (lines 50-61) and add a new event:

```php
'clinical_copilot.llm_fallback_used',
```

- [ ] **1.4.5** In `CoPilotService.php`, after the LLM response is received in `briefing()` (search for where `gen_ai.response.model` is set — around line 343), add the finish_reason as an attribute:

```php
$this->setSafeCurrentSpanAttributes([
    // ... existing
    'gen_ai.response.finish_reason' => $llmResponse->finishReason ?? 'unknown',
]);
```

Repeat in the `clarify()` method's LLM result handling.

- [ ] **1.4.6** In `OpenRouterClient`, when the silent fallback model is used (around line 82-88), call into the observability service to emit `clinical_copilot.llm_fallback_used`. If the client doesn't have observability access, surface the fallback via the response (e.g., an `attemptedModels` array) and emit the event from `CoPilotService` instead. **Recommended: surface from response, emit from service.** Add to `LlmResponse`:

```php
public readonly array $attemptedModels = [],
```

In `OpenRouterClient`, populate `attemptedModels` whenever the fallback path executes.

In `CoPilotService::briefing()` and `clarify()`, after LLM call, check:

```php
if (count($llmResponse->attemptedModels) > 1) {
    $this->addSafeEvent('clinical_copilot.llm_fallback_used', [
        'openemr.copilot.request_type' => $requestType,
    ]);
}
```

- [ ] **1.4.7** Add a unit test in `tests/Tests/Isolated/ClinicalCoPilot/OpenRouterClientTest.php` (create if absent) that mocks an HTTP response with `finish_reason: "length"` and asserts `LlmResponse::$finishReason === "length"`.

- [ ] **1.4.8** Run tests, all green. Deploy to Railway. Verify in Langfuse the new attribute and event appear on at least one trace.

- [ ] **1.4.9** Commit:

```bash
git add src/ClinicalCoPilot/Llm/ src/ClinicalCoPilot/Service/CoPilotService.php tests/Tests/Isolated/ClinicalCoPilot/
git commit -m "feat(copilot/observability): capture LLM finish_reason and fallback events"
```

**Acceptance:** `gen_ai.response.finish_reason` visible on `llm.complete` spans. `clinical_copilot.llm_fallback_used` event fires when fallback model is used.

---

## ✅ TIER 1 VALIDATION GATE

- [ ] **1.G.1** Run full test suite: `./vendor/bin/phpunit tests/Tests/Isolated/ClinicalCoPilot/` — must pass.
- [ ] **1.G.2** Deploy to Railway via standard process.
- [ ] **1.G.3** Run golden cohort: `python3 scripts/doctor_value_eval.py --base-url $RAILWAY_URL --username admin --password pass --output output/evals/tier1.json`
- [ ] **1.G.4** Verify rank A in `output/evals/tier1.md`.
- [ ] **1.G.5** In Langfuse UI, confirm:
  - Sessions tab shows the visit grouped
  - No duplicate score records for any trace
  - `gen_ai.response.finish_reason` populated on at least one trace
- [ ] **1.G.6** Commit evidence: `git add output/evals/tier1.* && git commit -m "chore(eval): tier 1 validation evidence"`

---

# TIER 2 — Closed-loop MVP

**Tier goal:** Wire the five missing instrumentation points so Langfuse can measure doctor judgment, not just system self-judgment. Build the autoresearch loop's CI gate.

**Tier validation gate:**
1. Doctor thumbs-up emits `copilot_clarify_doctor_rating` to Langfuse (verify in UI)
2. Action accept emits `copilot_action_outcome` to Langfuse (verify in UI)
3. CI workflow runs golden eval on PR merge to feature branches
4. CI fails when baseline regression simulated (e.g., temporarily lower a check threshold)
5. Doctor eval scores visible in Langfuse alongside runtime scores

---

## Task 2.1 — `question_source` attribute on clarify

**Why:** Today, every clarify call looks identical to Langfuse — there's no way to know whether the doctor typed the question themselves, clicked a preset chip, or clicked a verifier-suggested gap. Adding this single attribute unlocks funnel analysis: which entry-points produce useful answers?

**Files:**
- Modify: `templates/patient/copilot/panel.html.twig` (JS that builds the clarify POST body)
- Modify: `interface/patient_file/summary/clinical_copilot_ajax.php` (forward to service)
- Modify: `src/ClinicalCoPilot/Service/CoPilotService.php` (set as span attribute)
- Modify: `src/ClinicalCoPilot/Dto/ClarifyResponse.php` if request struct exists (likely just a parameter)

**Steps:**

- [ ] **2.1.1** In `panel.html.twig`, locate `_sendClarify` (around line 1648). Add a `questionSource` parameter:

```javascript
_sendClarify: function(question, questionSource) {
    questionSource = questionSource || 'typed';
    // ...
    $.post(ajaxUrl, {
        csrf_token_form: CP.csrfToken,
        action: 'clarify',
        pid: CP.pid,
        token: CP.token,
        question: question,
        question_source: questionSource,  // NEW
    }, ...);
}
```

- [ ] **2.1.2** Update the form submit handler at line 1269 to pass `'typed'`. Update the chip click handler at line 1283 to pass `'preset_chip'`:

```javascript
CP.$followupPresets.on('click', '.cp-followup-chip', function() {
    var q = $(this).data('q');
    CP.$clarifyInput.val(q).trigger('input').focus();
    // mark this submission as preset-sourced (next submit uses this)
    CP._pendingSource = 'preset_chip';
});

CP.$clarifyForm.on('submit', function(e) {
    e.preventDefault();
    var q = $.trim(CP.$clarifyInput.val());
    if (!q) return;
    var src = CP._pendingSource || 'typed';
    CP._pendingSource = null;
    CP._sendClarify(q, src);
});
```

- [ ] **2.1.3** In `clinical_copilot_ajax.php`, after extracting `$question` (around line 162), extract and validate `question_source`:

```php
$questionSource = $_POST['question_source'] ?? 'typed';
$validSources = ['typed', 'preset_chip', 'verifier_suggested'];
if (!in_array($questionSource, $validSources, true)) {
    $questionSource = 'typed';
}
$response = $service->clarify($token, $userId, $pid, $question, $questionSource);
```

- [ ] **2.1.4** In `CoPilotService::clarify()`, accept the new parameter:

```php
public function clarify(
    string $token,
    int $userId,
    int $pid,
    string $question,
    string $questionSource = 'typed',
): ClarifyResponse
```

- [ ] **2.1.5** In `clarify()` after the root span is opened, add the attribute:

```php
$this->setSafeCurrentSpanAttributes([
    // ... existing
    'openemr.copilot.question_source' => $questionSource,
]);
```

- [ ] **2.1.6** Add a unit test that verifies the parameter is propagated and span attribute is set (mock observability service, assert call).

- [ ] **2.1.7** Deploy to Railway. Test all three paths:
  - Type a question and submit → trace shows `question_source = "typed"`
  - Click a preset chip and submit → trace shows `question_source = "preset_chip"`
  - (Will be wired in 2.2's verifier-suggested flow)

- [ ] **2.1.8** Commit:

```bash
git add templates/ interface/ src/ tests/
git commit -m "feat(copilot/observability): track question_source on clarify spans"
```

**Acceptance:** Three distinct values populate the attribute based on UI entry-point.

---

## Task 2.2 — Doctor thumbs-up/down on clarify answers

**Why:** This is **the single highest-value missing signal**. Today, `copilot_helpfulness_band` is computed deterministically from verifier output before the doctor reads anything. We have no signal of doctor agreement. Wiring thumbs converts our self-judgment into measured judgment.

**Files:**
- Modify: `templates/patient/copilot/panel.html.twig` (UI + JS handler)
- Modify: `interface/patient_file/summary/clinical_copilot_ajax.php` (new action)
- Create: `src/ClinicalCoPilot/Feedback/ClarifyFeedbackService.php`
- Modify: `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php` (no change if already supports arbitrary score names)

**Steps:**

- [ ] **2.2.1** In `panel.html.twig`, modify `_appendClarification` (around line 1800) to render thumbs buttons after the answer:

```html
<div class="cp-clarify-feedback" data-trace-id="${data.trace_metadata.trace_id}">
  <button type="button" class="cp-fb-btn cp-fb-up" aria-label="Helpful">👍</button>
  <button type="button" class="cp-fb-btn cp-fb-down" aria-label="Not helpful">👎</button>
  <span class="cp-fb-status" hidden>Thanks</span>
</div>
```

Add CSS for the buttons (small, subtle, right-aligned in the entry).

- [ ] **2.2.2** Add a click handler:

```javascript
CP.$clarifyLog.on('click', '.cp-fb-btn', function() {
    var $btn = $(this);
    var $wrap = $btn.closest('.cp-clarify-feedback');
    var rating = $btn.hasClass('cp-fb-up') ? 'helpful' : 'not_helpful';
    var traceId = $wrap.data('trace-id');
    if (!traceId || $wrap.hasClass('cp-fb-submitted')) return;
    $wrap.addClass('cp-fb-submitted');
    $.post(ajaxUrl, {
        csrf_token_form: CP.csrfToken,
        action: 'clarify_feedback',
        trace_id: traceId,
        rating: rating,
    }).done(function() {
        $wrap.find('.cp-fb-status').prop('hidden', false);
        $wrap.find('.cp-fb-btn').prop('disabled', true);
    });
});
```

- [ ] **2.2.3** In `clinical_copilot_ajax.php`, add a new action handler:

```php
case 'clarify_feedback':
    copilot_check_csrf();
    // ACL + squad checks (reuse existing helpers)
    $traceId = $_POST['trace_id'] ?? '';
    $rating = $_POST['rating'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $traceId)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_trace_id']);
        exit;
    }
    if (!in_array($rating, ['helpful', 'not_helpful'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_rating']);
        exit;
    }
    $feedbackService = new ClarifyFeedbackService(/* DI */);
    $feedbackService->record($traceId, $rating, $userId);
    echo json_encode(['ok' => true]);
    exit;
```

- [ ] **2.2.4** Create `src/ClinicalCoPilot/Feedback/ClarifyFeedbackService.php`:

```php
<?php
declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

use OpenEMR\ClinicalCoPilot\Observability\LangfuseScoreEmitterInterface;

final class ClarifyFeedbackService
{
    public function __construct(
        private readonly LangfuseScoreEmitterInterface $scoreEmitter,
    ) {}

    public function record(string $traceId, string $rating, int $userId): void
    {
        // Numeric mapping: helpful=1, not_helpful=0
        $value = $rating === 'helpful' ? 1 : 0;
        $this->scoreEmitter->emitTraceScore(
            traceId: $traceId,
            name: 'copilot_clarify_doctor_rating',
            value: $value,
            dataType: 'BOOLEAN',
            comment: sprintf('clarify | %s | user=%d', $rating, $userId),
        );
    }
}
```

- [ ] **2.2.5** Wire DI in the AJAX handler. The factory pattern in `LangfuseObservabilityFactory` should expose the score emitter — verify, add accessor if needed.

- [ ] **2.2.6** Write a unit test for `ClarifyFeedbackService` that mocks the emitter and asserts the call is made with the right score name and value.

- [ ] **2.2.7** Deploy. Test in browser: open clarify, click thumbs-up, verify `Thanks` appears, verify in Langfuse a new score `copilot_clarify_doctor_rating` is attached to that trace.

- [ ] **2.2.8** Commit:

```bash
git add ...
git commit -m "feat(copilot): doctor thumbs-up/down on clarify answers emits Langfuse score"
```

**Acceptance:** Clicking thumbs-up/down emits a Langfuse score within 5 seconds. Re-clicking is idempotent (button disables after first click).

---

## Task 2.3 — Per-action Accept/Dismiss/Flag buttons on clinician actions card

**Why:** Currently the clinician actions list is read-only `<li>` items. The doctor cannot signal which actions they took. This converts `copilot_doctor_actionability` from estimated (count of actions) to measured (count of accepted actions).

**Files:**
- Modify: `templates/patient/copilot/panel.html.twig` (UI affordance + handler)
- Modify: `interface/patient_file/summary/clinical_copilot_ajax.php` (new action `action_feedback`)
- Create: `src/ClinicalCoPilot/Feedback/ActionFeedbackService.php`

**Steps:**

- [ ] **2.3.1** Modify the clinician actions list rendering in `_renderActionLists` (panel.html.twig:1748). Each `<li>` must include trace_id, action_index, and three buttons:

```javascript
items.forEach(function(action, idx) {
    var $li = $('<li class="cp-action-item">')
        .attr('data-trace-id', traceId)
        .attr('data-action-index', idx)
        .text(action);
    var $controls = $('<div class="cp-action-controls">')
        .append('<button type="button" class="cp-act-btn cp-act-accept" aria-label="Done / Updated chart">✓</button>')
        .append('<button type="button" class="cp-act-btn cp-act-dismiss" aria-label="Not applicable">✗</button>')
        .append('<button type="button" class="cp-act-btn cp-act-flag" aria-label="This was wrong">⚑</button>');
    $li.append($controls);
    $list.append($li);
});
```

- [ ] **2.3.2** Add CSS so buttons are visible on hover/focus, hidden by default. Submitted state shows a confirmation chip.

- [ ] **2.3.3** Add click handler:

```javascript
CP.$clinicianActionsList.on('click', '.cp-act-btn', function() {
    var $btn = $(this);
    var $li = $btn.closest('.cp-action-item');
    if ($li.hasClass('cp-action-submitted')) return;
    var outcome = $btn.hasClass('cp-act-accept') ? 'accepted'
                : $btn.hasClass('cp-act-dismiss') ? 'rejected'
                : 'flagged_incorrect';
    var traceId = $li.data('trace-id');
    var idx = $li.data('action-index');
    $li.addClass('cp-action-submitted cp-action-' + outcome);
    $.post(ajaxUrl, {
        csrf_token_form: CP.csrfToken,
        action: 'action_feedback',
        trace_id: traceId,
        action_index: idx,
        outcome: outcome,
    });
});
```

- [ ] **2.3.4** In `clinical_copilot_ajax.php`, add the `action_feedback` handler. Mirror the structure of `clarify_feedback` from Task 2.2 but include action_index validation (integer, 0..50).

- [ ] **2.3.5** Create `src/ClinicalCoPilot/Feedback/ActionFeedbackService.php`:

```php
public function record(
    string $traceId,
    int $actionIndex,
    string $outcome,
    int $userId,
): void {
    $valueMap = ['accepted' => 1, 'rejected' => 0, 'flagged_incorrect' => -1];
    $this->scoreEmitter->emitTraceScore(
        traceId: $traceId,
        name: 'copilot_action_outcome',
        value: $valueMap[$outcome],
        dataType: 'NUMERIC',
        comment: sprintf('action[%d] | %s | user=%d', $actionIndex, $outcome, $userId),
    );
}
```

(The `id` is automatically computed by the emitter from Task 1.3, but here we want per-action uniqueness — extend the emitter to accept an optional discriminator suffix:

```php
public function emitTraceScore(string $traceId, string $name, ..., ?string $discriminator = null): void
{
    // id: sha1(traceId|name|discriminator)
}
```

Update the call: `$this->scoreEmitter->emitTraceScore(..., discriminator: 'action_' . $actionIndex)`.)

- [ ] **2.3.6** Tests for `ActionFeedbackService` and updated `LangfuseScoreEmitter`.

- [ ] **2.3.7** Deploy. Test all three buttons. Verify each emits a distinct Langfuse score (with stable ID per action_index, so re-clicking same action is idempotent).

- [ ] **2.3.8** Commit:

```bash
git commit -m "feat(copilot): per-action Accept/Dismiss/Flag buttons emit Langfuse scores"
```

**Acceptance:** Three buttons per action; click emits stable-id Langfuse score. UI shows submitted state. No double-submission.

---

## Task 2.4 — CI golden eval + baseline + regression gate

**Why:** Without an automated regression gate, any prompt or model change can silently degrade quality. Locks in the current A-rank baseline.

**Files:**
- Modify: `scripts/doctor_value_eval.py` (add `--baseline` flag)
- Create: `output/evals/baseline.json` (committed snapshot)
- Create: `.github/workflows/copilot-eval.yml`

**Steps:**

- [ ] **2.4.1** Run the current eval against Railway production and save:

```bash
python3 scripts/doctor_value_eval.py \
  --base-url https://<railway-url> \
  --username admin --password pass \
  --output output/evals/baseline.json
```

- [ ] **2.4.2** Read `scripts/doctor_value_eval.py`. Add a `--baseline` argument (path to a prior JSON):

```python
parser.add_argument('--baseline', help='Path to baseline JSON to compare against')
```

- [ ] **2.4.3** After the run completes, if `--baseline` is set, load the baseline and compare per-patient checks. Any check that previously passed but now fails = regression. Exit non-zero on regression OR overall-pass-rate drop:

```python
def compare_to_baseline(current: dict, baseline: dict) -> int:
    regressions = []
    for pid, prev in baseline['patients'].items():
        cur = current['patients'].get(pid)
        if not cur:
            continue
        for check, prev_val in prev['checks'].items():
            cur_val = cur['checks'].get(check)
            if prev_val is True and cur_val is False:
                regressions.append((pid, check))
    if regressions:
        print(f"REGRESSIONS: {regressions}")
        return 2
    if current['overall_pass_rate'] < baseline['overall_pass_rate']:
        print(f"PASS RATE DROP: {baseline['overall_pass_rate']} -> {current['overall_pass_rate']}")
        return 2
    return 0
```

- [ ] **2.4.4** Test locally: run the eval with `--baseline output/evals/baseline.json`. Confirm exit 0.

- [ ] **2.4.5** Create `.github/workflows/copilot-eval.yml`:

```yaml
name: Copilot Golden Eval
on:
  pull_request:
    branches: [master]
  push:
    branches: [feature/**]
jobs:
  eval:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-python@v5
        with:
          python-version: '3.11'
      - run: pip install -r scripts/requirements.txt
      - run: |
          python3 scripts/doctor_value_eval.py \
            --base-url ${{ secrets.RAILWAY_STAGING_URL }} \
            --username ${{ secrets.COPILOT_EVAL_USER }} \
            --password ${{ secrets.COPILOT_EVAL_PASS }} \
            --baseline output/evals/baseline.json \
            --output output/evals/ci.json
      - uses: actions/upload-artifact@v4
        if: always()
        with:
          name: copilot-eval-${{ github.run_id }}
          path: output/evals/ci.*
```

- [ ] **2.4.6** Add the three required secrets to the repo settings: `RAILWAY_STAGING_URL`, `COPILOT_EVAL_USER`, `COPILOT_EVAL_PASS`.

- [ ] **2.4.7** Test the gate by simulating a regression: temporarily lower the confidence threshold in one check, re-run baseline, confirm CI fails. Revert.

- [ ] **2.4.8** Commit:

```bash
git add scripts/doctor_value_eval.py output/evals/baseline.json .github/workflows/copilot-eval.yml
git commit -m "ci(copilot): golden eval regression gate against pinned baseline"
```

**Acceptance:** PR to master triggers eval; baseline regression fails the workflow; pass produces uploaded artifact.

---

## Task 2.5 — Emit eval scores to Langfuse

**Why:** Closes the autoresearch loop visibility. Eval scores live in the same dashboard as runtime scores, separate score family.

**Files:**
- Modify: `scripts/doctor_value_eval.py` (add `--emit-scores`)

**Steps:**

- [ ] **2.5.1** Add a `--emit-scores` flag and `--langfuse-host`/`--langfuse-key` env-driven Langfuse credentials.

- [ ] **2.5.2** After each patient's eval, POST scores to Langfuse linked to the trace_id captured from the briefing/clarify response:

```python
def emit_eval_score(host, secret_key, public_key, trace_id, name, value, dtype, comment):
    auth = base64.b64encode(f"{public_key}:{secret_key}".encode()).decode()
    payload = {
        "id": hashlib.sha1(f"{trace_id}|{name}".encode()).hexdigest()[:32],
        "traceId": trace_id,
        "name": name,
        "value": value,
        "dataType": dtype,
        "comment": comment,
    }
    requests.post(f"{host}/api/public/scores", json=payload,
                  headers={"Authorization": f"Basic {auth}"})
```

For each patient emit:
- `doctor_eval_pass` (BOOLEAN, 0/1)
- `doctor_eval_checks_passed` (NUMERIC, 0..7)
- `doctor_eval_rank` (CATEGORICAL, A/B/C/F)

- [ ] **2.5.3** Run locally with `--emit-scores`. Verify in Langfuse the new score names appear on the eval-run trace IDs.

- [ ] **2.5.4** Update the CI workflow to set `--emit-scores` and pass Langfuse credentials.

- [ ] **2.5.5** Commit:

```bash
git commit -m "feat(eval): emit doctor_eval_* scores to Langfuse linked to live trace IDs"
```

**Acceptance:** Langfuse shows three new score names on traces produced during the latest CI eval run.

---

## ✅ TIER 2 VALIDATION GATE

- [ ] **2.G.1** Run full PHP test suite — green.
- [ ] **2.G.2** Manual UI test:
  - Click thumbs-up on a clarify answer → Langfuse shows `copilot_clarify_doctor_rating = 1`
  - Click ✓ on an action → Langfuse shows `copilot_action_outcome = 1`
  - Click ✗ on a different action → Langfuse shows `copilot_action_outcome = 0`
  - Click ⚑ on a third action → Langfuse shows `copilot_action_outcome = -1`
- [ ] **2.G.3** Run CI workflow on a feature branch with no changes — green.
- [ ] **2.G.4** Simulate regression (lower confidence in one check) — CI fails.
- [ ] **2.G.5** Confirm Langfuse shows `doctor_eval_pass`, `doctor_eval_checks_passed`, `doctor_eval_rank` on the latest CI run's trace IDs.
- [ ] **2.G.6** Commit evidence: `chore(eval): tier 2 closed-loop validation evidence`.

**At this point the autoresearch loop is closed:** deploys are gated by golden eval, doctors generate measured judgment signals, both flow into Langfuse.

---

# TIER 3 — Score governance + UX polish

**Tier goal:** Make the system trustworthy to operators and clearer to doctors. Each task in this Tier is required for production-grade governance, but each is independent — they can run in parallel via subagents.

## Task 3.1 — Langfuse `ScoreConfig` for all score names

**Why:** Without ScoreConfigs, score names/types/categories are free-form strings in Langfuse. ScoreConfigs lock the schema platform-side.

**Scope:**
- Create one ScoreConfig per score name (8 total, after Tier 2): `copilot_confidence`, `copilot_confidence_normalized`, `copilot_verification_status`, `copilot_used_fallback`, `copilot_doctor_actionability`, `copilot_helpfulness_band`, `copilot_clarify_doctor_rating`, `copilot_action_outcome`, plus the three `doctor_eval_*` from Tier 2.
- Provisioning script in `scripts/langfuse_score_configs.py` that idempotently creates/updates configs via Langfuse Admin API.
- Run once per environment.

- [ ] **3.1.1** Inventory current score names from `LANGFUSE_GUIDE.md` §4.3.
- [ ] **3.1.2** Write `scripts/langfuse_score_configs.py` that reads from a YAML/JSON config and POSTs to `/api/public/score-configs`.
- [ ] **3.1.3** Define the configs (data type, range for NUMERIC, categories for CATEGORICAL).
- [ ] **3.1.4** Run against staging Langfuse, verify all configs appear.
- [ ] **3.1.5** Run against production Langfuse.
- [ ] **3.1.6** Update `LangfuseScoreEmitter` to optionally pass `configId` if available.
- [ ] **3.1.7** Commit.

**Acceptance:** All score names have a ScoreConfig in Langfuse production with correct types/ranges/categories.

---

## Task 3.2 — Trust rail split (clinical zone vs. operational zone)

**Why:** The trust rail mixes clinical signals (verification, confidence, fallback) with engineering metadata (model, tokens, cost, cache, trace ID) at equal visual weight. Doctors don't price API calls; the metadata is noise. Hide operational data behind a disclosure.

**Scope:**
- `templates/patient/copilot/panel.html.twig` only.
- Move `_renderTraceMeta` (around line 1962-1979) inside a collapsible `<details>` element labeled "Technical details."
- Increase confidence rationale typography to weight 500, color `#334155` (one step darker).

**Steps:**

- [ ] **3.2.1** Identify the rendering location of `cp-trace-meta` paragraph.
- [ ] **3.2.2** Wrap it in `<details><summary>⋯ Technical details</summary>...</details>`.
- [ ] **3.2.3** Add CSS so the summary line is small (12px), gray, no marker arrow customization.
- [ ] **3.2.4** Bump `cp-confidence-rationale` color and weight per Agent D's recommendation.
- [ ] **3.2.5** Manual UI test on Chrome and Safari (the two we support for doctors).
- [ ] **3.2.6** Commit.

**Acceptance:** Trace metadata hidden by default; one click reveals it. Confidence rationale visually primary in the trust rail.

---

## Task 3.3 — "N chart gaps found" plain-language count

**Why:** "Verification: supported with uncertainty" is opaque. "2 chart gaps" is direct.

**Scope:**
- Backend: expose `verification_flags_count` in `BriefingResponse::toArray()` (sourced from the verifier's flag list, not the validator).
- Frontend: render an inline element next to the verification badge: "2 chart gaps ↓" (linkifies to scroll the patient questions card into view). Hide when count is 0.

**Steps:**

- [ ] **3.3.1** Read `BriefingResponse.php` to understand the current shape.
- [ ] **3.3.2** Add `verificationFlagsCount` (int) field; populate from the existing `VerifiedBundle::flags()` count.
- [ ] **3.3.3** Add corresponding render code in `panel.html.twig`.
- [ ] **3.3.4** CSS for the badge.
- [ ] **3.3.5** Tests + UI verification.
- [ ] **3.3.6** Commit.

**Acceptance:** Badge appears with correct count when `flag_count > 0`; clicking scrolls to patient questions card; hidden when count is 0.

---

## Task 3.4 — Make suggested follow-up chip interactive

**Why:** After a clarify answer, `cp-suggested-follow` paragraph displays "Suggest asking: ..." as read-only italic text. Doctors must retype to use it. Making it tap-to-populate turns a passive suggestion into a measurable click.

**Scope:**
- `templates/patient/copilot/panel.html.twig` only.
- Replace the `<p class="cp-suggested-follow">` with a chip-styled button that, on click, populates the textarea (same behavior as the preset chips at line 1283).
- After tap, dim the chip (`opacity: 0.5; pointer-events: none`).

**Steps:**

- [ ] **3.4.1** Locate the suggested-follow rendering at `_appendClarification` (around line 1823-1826).
- [ ] **3.4.2** Replace with a `cp-followup-chip cp-followup-chip-suggested` button matching the preset-chip pattern.
- [ ] **3.4.3** Wire the click → populate textarea, mark as `verifier_suggested` so Task 2.1's `question_source` attribute fires correctly.
- [ ] **3.4.4** Dim after use.
- [ ] **3.4.5** UI test.
- [ ] **3.4.6** Commit.

**Acceptance:** Suggested follow-up renders as a tappable chip; tapping populates textarea; subsequent submit sends `question_source = "verifier_suggested"`.

---

## Task 3.5 — Published score taxonomy doc

**Why:** Score band boundaries currently live only in PHP source. Operators querying Langfuse can't independently interpret scores.

**Scope:**
- Create `docs/COPILOT_SCORE_TAXONOMY.md` with a table per score: name, data type, range, band boundaries, score family (runtime/eval/doctor), what it measures, version.
- Document the calibration formula for `copilot_confidence` (base − penalties).

**Steps:**

- [ ] **3.5.1** Read `CoPilotService.php:822-829` for band boundaries.
- [ ] **3.5.2** Read `LANGFUSE_GUIDE.md` §4.3 + Tier 2 additions.
- [ ] **3.5.3** Write the taxonomy doc with one section per score name.
- [ ] **3.5.4** Cross-link from `LANGFUSE_GUIDE.md` and `copilot-observability.md`.
- [ ] **3.5.5** Commit.

**Acceptance:** Single doc lists all 11 score names with full schema. Linked from the two existing observability docs.

---

## ✅ TIER 3 VALIDATION GATE

- [ ] **3.G.1** Run full PHP test suite — green.
- [ ] **3.G.2** Run golden cohort eval, confirm rank A unchanged.
- [ ] **3.G.3** Manual UI walkthrough: trust rail clean, gap count visible, suggested follow-up clickable.
- [ ] **3.G.4** Open Langfuse → Score Configs → confirm all 11 configs present.
- [ ] **3.G.5** Commit evidence.

---

# TIER 4 — Sessions persistence + production hardening

**Tier goal:** Persist in-visit transcripts so post-hoc review is possible, wire production alerts, fix mid-visit data-loss UX. Each task is an independent multi-day deliverable.

## Task 4.1 — Session recording persistence MVP

**Why:** Today, transcripts live only in browser memory. `CP._sessionText` clears on panel close. Zero in-visit ground truth survives.

**Scope (Phase 1 of `COPILOT_SESSION_RECORDING_PLAN.md`):**
- DB migration creating `copilot_session` and `copilot_transcript_event` tables.
- Two AJAX actions: `session_record_start` and `session_record_event`.
- A `RecordingService` that handles persistence with audit logging.
- UI toggle to opt-in to persistence (default off until physicians explicitly enable).
- Reload-surviving transcript display.

**Steps:**

- [ ] **4.1.1** Read `docs/COPILOT_SESSION_RECORDING_PLAN.md` Phase 1 section in full.
- [ ] **4.1.2** Write the schema migration in `sql/copilot_session.sql`.
- [ ] **4.1.3** Apply locally via `docker compose exec mysql ...`. Verify tables exist.
- [ ] **4.1.4** Create `src/ClinicalCoPilot/Recording/RecordingService.php` with `startSession()` and `recordEvent()` methods. Each writes a row with audit fields (`user_id`, `pid`, `created_at_utc`).
- [ ] **4.1.5** Add `session_record_start` and `session_record_event` action handlers in `clinical_copilot_ajax.php`. CSRF + ACL + squad-auth all enforced (mirror existing handlers).
- [ ] **4.1.6** Add UI toggle: a checkbox above the recording bar reading "Persist transcript to chart." Default unchecked.
- [ ] **4.1.7** When checkbox is checked at session start: POST `session_record_start`, capture session_id from response.
- [ ] **4.1.8** In the speech `onresult` handler, when persisting, debounce (every 2s OR on `final` chunk) and POST `session_record_event` with the latest text.
- [ ] **4.1.9** On panel reload: query the most recent persisted session for this `pid+user_id`, load events, render in the transcript area.
- [ ] **4.1.10** Telemetry: emit `openemr.copilot.recording.persisted` (bool) and `openemr.copilot.recording.event_count` (int) on relevant spans.
- [ ] **4.1.11** Tests + golden eval gate.
- [ ] **4.1.12** Commit.

**Acceptance:** With persistence on, refresh after 60s of recording — transcript reappears. With persistence off, behavior unchanged (browser-only). DB row count matches event count.

---

## Task 4.2 — Insight review actions as Langfuse scores

**Why:** Once transcripts persist, the next loop closes when LLM-generated insights from the transcript are reviewed and the review action is recorded.

**Scope:**
- Defined fully in `COPILOT_SESSION_RECORDING_PLAN.md` §3 (`copilot_insight_review` table).
- Implements Phase 1 of that plan minus the "applied to chart" linkage (deferred to Phase 2).

**Steps:**

- [ ] **4.2.1** Add the `copilot_insight_review` table to the existing migration.
- [ ] **4.2.2** Add an `insights` table or column to associate insights with a session.
- [ ] **4.2.3** Generate insights periodically from persisted transcript via the existing LLM client (small inference call, max once every 60s of new transcript).
- [ ] **4.2.4** Add UI: insight cards in a dedicated rail. Each has Accept/Edit/Dismiss buttons.
- [ ] **4.2.5** AJAX action `session_record_review` writes the review row.
- [ ] **4.2.6** Emit `copilot_insight_outcome` Langfuse score per review action, linked to the insight's source trace_id.
- [ ] **4.2.7** Tests + Langfuse verification.
- [ ] **4.2.8** Commit.

**Acceptance:** Each Accept/Dismiss/Edit on an insight emits a `copilot_insight_outcome` Langfuse score with stable id, viewable alongside other clarify/action scores.

---

## Task 4.3 — Frontend lifecycle events

**Why:** Phase 5 of the original plan. Without these, browser-side errors and timing data are invisible to backend traces.

**Scope:**
- Emit four events: `panel_open`, `generate_clicked`, `render_complete`, `error_shown`.
- Each carries `copilot_workflow_session_id` and timestamp; POSTed via `navigator.sendBeacon` to a new AJAX action `frontend_event`.
- Backend correlates by `workflow_session_id` (stored as a span attribute).

**Steps:**

- [ ] **4.3.1** Add the JS instrumentation at the four UI lifecycle points.
- [ ] **4.3.2** Add `frontend_event` AJAX action handler.
- [ ] **4.3.3** Backend writes the event as a Langfuse trace event under a synthetic span (or as standalone events on the existing root span if `workflow_session_id` matches).
- [ ] **4.3.4** Verify in Langfuse UI: each visit shows browser timing alongside backend timing.
- [ ] **4.3.5** Tests + commit.

**Acceptance:** Time-to-render visible in Langfuse per visit.

---

## Task 4.4 — Multi-turn clarify chaining

**Why:** Today, every clarify call has `turn_index = 1` and `parent_request_id = null`. Multi-turn conversations are flattened in Langfuse.

**Scope:**
- AJAX accepts optional `parent_request_id` from the JS layer.
- JS tracks the most recent clarify's `request_id` and sends it as `parent_request_id` on the next clarify.
- Service increments `turn_index` from the parent's value.

**Steps:**

- [ ] **4.4.1** JS: store `CP._lastClarifyRequestId` after each successful clarify.
- [ ] **4.4.2** Pass it as `parent_request_id` on subsequent clarify POSTs.
- [ ] **4.4.3** Service: read it, set `parent_request_id` and `turn_index = parent.turn_index + 1` (default `1` for first clarify).
- [ ] **4.4.4** Verify in Langfuse: 3-turn conversation shows `turn_index = 1, 2, 3` and `parent_request_id` chain.
- [ ] **4.4.5** Tests + commit.

**Acceptance:** Conversations of 3+ clarifies show correct turn_index and parent_request_id chain in Langfuse.

---

## Task 4.5 — Langfuse alerts (zero-observation, fallback spike, cost anomaly)

**Why:** Phase 6 of the original plan. Currently no alerts.

**Scope:**
- Three Langfuse monitors configured:
  - **Zero-observation**: alert if any trace in the last hour has zero child observations
  - **Fallback spike**: alert if `copilot_used_fallback = 1` rate exceeds 30% over 1h rolling window
  - **Cost anomaly**: alert if hourly cost exceeds 2× the 7-day average
- Notification channel: webhook to Slack or PagerDuty (TBD with operator).

**Steps:**

- [ ] **4.5.1** Configure monitors in Langfuse UI (one per alert).
- [ ] **4.5.2** Test each by triggering the condition (force a fallback in a synthetic patient, etc.).
- [ ] **4.5.3** Document the alerts and runbooks in `docs/INCIDENT_RESPONSE.md`.
- [ ] **4.5.4** Commit doc updates.

**Acceptance:** All three alerts fire in synthetic test conditions. Runbook entries exist.

---

## Task 4.6 — Persist briefing across session expiry

**Why:** When the 5-min session token expires mid-visit, `_resetState()` destroys the briefing and clarify log. Doctors lose their work.

**Scope:**
- Split `_resetState()` into `_resetHard()` (used on panel close) and `_resetSession()` (used on token renewal).
- On expiry: show overlay banner, keep briefing visible.
- On renewal: restore briefing without re-running the pipeline; show "Data last refreshed N minutes ago" notice.

**Steps:**

- [ ] **4.6.1** Refactor `_resetState` into the two functions.
- [ ] **4.6.2** Modify `_renewSession` to call `_resetSession`.
- [ ] **4.6.3** Add overlay banner for expired state that doesn't blank the briefing area.
- [ ] **4.6.4** Add "Data last refreshed" notice on restore.
- [ ] **4.6.5** Manual UI test: simulate expiry by setting a short token TTL, verify briefing survives.
- [ ] **4.6.6** Commit.

**Acceptance:** Briefing and clarify log survive token expiry + renewal cycle.

---

## ✅ TIER 4 VALIDATION GATE

- [ ] **4.G.1** Run full PHP test suite — green.
- [ ] **4.G.2** Run golden cohort eval — rank A.
- [ ] **4.G.3** End-to-end manual test:
  - Persist a 2-minute recording, refresh page, transcript reappears
  - Generate insights, accept one, Langfuse shows score
  - Open Co-Pilot in a fresh tab; multi-turn clarify with 3 questions; turn_index increments correctly
  - Force token expiry mid-visit; briefing survives; renewal works
- [ ] **4.G.4** All three alerts confirmed firing in synthetic tests.
- [ ] **4.G.5** Final commit: `chore(eval): tier 4 final closed-loop evidence`.

---

## Task 4.7 — In-visit insights closed loop: edit → confirm → chart write → Langfuse delta

**Why:** Today in-visit insights appear in the UI but are read-only and silently discarded when the session ends. The doctor has no way to confirm, edit, or send an insight to the chart. The AI has no signal about which insights were useful. This task closes both gaps: (1) confirmed insights land in the chart; (2) the original-vs-edited delta is scored in Langfuse so the system can learn which insight types need editing.

**Flow:**
```
AI generates insight → doctor sees it in rail → doctor:
  (a) Accepts as-is → write original text to chart (pnotes) → score copilot_insight_outcome=accepted
  (b) Edits → textarea → Save to Chart → compute edit_delta → write confirmed text → score copilot_insight_outcome=edited
  (c) Dismisses → no chart write → score copilot_insight_outcome=dismissed
```

**Files:**
- Create: `sql/copilot_insight_confirmed.sql`
- Create: `src/ClinicalCoPilot/Recording/InsightReviewService.php`
- Modify: `interface/patient_file/summary/clinical_copilot_ajax.php` (new action `session_record_insight_review`)
- Modify: `templates/patient/copilot/panel.html.twig` (insight card Accept/Edit/Dismiss buttons + edit textarea)
- Modify: `docker/copilot-start.sh` (add `copilot_insight_confirmed.sql` to schema loop)
- Modify: `Dockerfile` (COPY the new SQL file)

**DB schema (`sql/copilot_insight_confirmed.sql`):**
```sql
CREATE TABLE IF NOT EXISTS `copilot_insight_confirmed` (
    `id`               BIGINT       NOT NULL AUTO_INCREMENT,
    `session_id`       VARCHAR(36)  NOT NULL,
    `insight_id`       VARCHAR(36)  NOT NULL,
    `kind`             VARCHAR(32)  NOT NULL DEFAULT '',
    `pid`              BIGINT       NOT NULL,
    `user_id`          BIGINT       NOT NULL,
    `action`           ENUM('accepted','edited','dismissed') NOT NULL,
    `original_text`    TEXT         NOT NULL,
    `confirmed_text`   TEXT         NOT NULL DEFAULT '',
    `edit_delta_pct`   DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    `chart_note_id`    BIGINT       NULL,
    `confirmed_at_utc` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_insight` (`session_id`, `insight_id`),
    INDEX `idx_pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

**Steps:**

- [ ] **4.7.1** Create `sql/copilot_insight_confirmed.sql` with the schema above. Apply locally via `docker compose exec openemr mysql -u root openemr < /var/www/.../sql/copilot_insight_confirmed.sql`. Verify table exists.

- [ ] **4.7.2** Create `src/ClinicalCoPilot/Recording/InsightReviewService.php`:
```php
<?php
declare(strict_types=1);
namespace OpenEMR\ClinicalCoPilot\Recording;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class InsightReviewService
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function record(
        string $sessionId,
        string $insightId,
        string $kind,
        int $pid,
        int $userId,
        string $action,        // 'accepted' | 'edited' | 'dismissed'
        string $originalText,
        string $confirmedText, // same as originalText if accepted/dismissed
    ): int {
        $deltaPercent = 0.0;
        if ($action === 'edited' && $originalText !== '') {
            similar_text($originalText, $confirmedText, $deltaPercent);
            $deltaPercent = round(100.0 - $deltaPercent, 2); // distance, not similarity
        }

        $noteId = null;
        if ($action !== 'dismissed') {
            $noteId = $this->writeToChart($pid, $userId, $kind, $confirmedText);
        }

        QueryUtils::sqlStatementThrowException(
            'INSERT INTO copilot_insight_confirmed'
            . ' (session_id, insight_id, kind, pid, user_id, action, original_text,'
            . '  confirmed_text, edit_delta_pct, chart_note_id)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE action = VALUES(action),'
            . '   confirmed_text = VALUES(confirmed_text),'
            . '   edit_delta_pct = VALUES(edit_delta_pct),'
            . '   chart_note_id  = VALUES(chart_note_id)',
            [$sessionId, $insightId, $kind, $pid, $userId, $action,
             $originalText, $confirmedText, $deltaPercent, $noteId],
        );

        return (int) QueryUtils::lastInsertId();
    }

    private function writeToChart(int $pid, int $userId, string $kind, string $text): ?int
    {
        try {
            $title = 'AI Co-Pilot Insight (' . $kind . ')';
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO pnotes (pid, user, groupname, date, body, title, authorized, activity)"
                . " VALUES (?, ?, 'Default', NOW(), ?, ?, 1, 1)",
                [$pid, $userId, $text, $title],
            );
            return (int) QueryUtils::lastInsertId();
        } catch (\Throwable $e) {
            $this->logger->warning('InsightReviewService: pnotes write failed', ['exception' => $e]);
            return null;
        }
    }
}
```

- [ ] **4.7.3** Write a unit test `tests/Tests/Isolated/ClinicalCoPilot/InsightReviewServiceTest.php` that mocks `QueryUtils` (or uses a test DB) and asserts: (a) `edit_delta_pct > 0` when confirmed differs from original; (b) `edit_delta_pct = 0` when confirmed = original; (c) no chart write when `action = 'dismissed'`.

- [ ] **4.7.4** In `clinical_copilot_ajax.php`, add the `session_record_insight_review` action:
```php
case 'session_record_insight_review':
    copilot_check_csrf();
    $insightId    = $_POST['insight_id']    ?? '';
    $kind         = $_POST['kind']          ?? '';
    $action       = $_POST['action']        ?? '';
    $originalText = $_POST['original_text'] ?? '';
    $confirmedText= $_POST['confirmed_text'] ?? $originalText;
    $sessionIdIn  = $_POST['session_id']    ?? '';

    if (!in_array($action, ['accepted', 'edited', 'dismissed'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_action']);
        exit;
    }
    if (!preg_match('/^[0-9a-f-]{36}$/', $insightId)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_insight_id']);
        exit;
    }

    $reviewService = new InsightReviewService(CoPilotLogger::get());
    $reviewService->record($sessionIdIn, $insightId, $kind, $pid, $userId,
                           $action, $originalText, $confirmedText);
    echo json_encode(['ok' => true, 'action' => $action]);
    exit;
```

- [ ] **4.7.5** In `panel.html.twig`, update `_renderInsights` (around line 2500+) to add three buttons on each insight card:
```javascript
var $actions = $('<div class="cp-insight-actions">');
$actions.append(
    $('<button type="button" class="cp-insight-btn cp-insight-accept">Accept to Chart</button>'),
    $('<button type="button" class="cp-insight-btn cp-insight-edit">Edit & Save</button>'),
    $('<button type="button" class="cp-insight-btn cp-insight-dismiss">Dismiss</button>')
);
var $editArea = $('<div class="cp-insight-edit-area">').append(
    $('<textarea class="cp-insight-edit-textarea">').val(insight.text),
    $('<button type="button" class="cp-insight-save-btn">Save to Chart</button>')
);
$card.append($actions).append($editArea);
```

- [ ] **4.7.6** Add the click handlers:
```javascript
CP.$insightList.on('click', '.cp-insight-accept', function () {
    var $card = $(this).closest('.cp-insight-item');
    var id    = $card.data('insight-id');
    var kind  = $card.data('kind');
    var text  = $card.find('.cp-insight-text').text();
    CP._submitInsightReview(id, kind, 'accepted', text, text);
});

CP.$insightList.on('click', '.cp-insight-edit', function () {
    var $card = $(this).closest('.cp-insight-item');
    $card.find('.cp-insight-edit-area').toggleClass('cp-insight-edit-area--open');
});

CP.$insightList.on('click', '.cp-insight-save-btn', function () {
    var $card = $(this).closest('.cp-insight-item');
    var id    = $card.data('insight-id');
    var kind  = $card.data('kind');
    var original  = $card.find('.cp-insight-text').text();
    var confirmed = $card.find('.cp-insight-edit-textarea').val();
    CP._submitInsightReview(id, kind, 'edited', original, confirmed);
});

CP.$insightList.on('click', '.cp-insight-dismiss', function () {
    var $card = $(this).closest('.cp-insight-item');
    var id   = $card.data('insight-id');
    var kind = $card.data('kind');
    var text = $card.find('.cp-insight-text').text();
    CP._submitInsightReview(id, kind, 'dismissed', text, text);
});

CP._submitInsightReview = function (insightId, kind, action, originalText, confirmedText) {
    $.post(ajaxUrl, {
        csrf_token_form: CP.csrfToken,
        action: 'session_record_insight_review',
        session_id: CP._currentSessionId,
        insight_id: insightId,
        kind: kind,
        action: action,
        original_text: originalText,
        confirmed_text: confirmedText,
    }).done(function () {
        // Mark card as acted on
        var $card = CP.$insightList.find('[data-insight-id="' + insightId + '"]');
        $card.addClass('cp-insight-item--' + action);
        $card.find('.cp-insight-actions button').prop('disabled', true);
        $card.find('.cp-insight-edit-area').removeClass('cp-insight-edit-area--open');
    });
};
```

- [ ] **4.7.7** Add `copilot_insight_confirmed.sql` to `docker/copilot-start.sh`'s `apply_copilot_schema()` loop. Add the COPY line to `Dockerfile`.

- [ ] **4.7.8** Run isolated tests: `composer phpunit-isolated` — green.

- [ ] **4.7.9** Manual test in local Docker: open a patient, enable voice scribe, speak, let an insight generate, click Accept — verify (a) the card shows accepted state; (b) `pnotes` has a new row; (c) `copilot_insight_confirmed` has a row with `action='accepted'`.

- [ ] **4.7.10** Commit:
```bash
git add sql/copilot_insight_confirmed.sql src/ClinicalCoPilot/Recording/InsightReviewService.php \
        interface/patient_file/summary/clinical_copilot_ajax.php \
        templates/patient/copilot/panel.html.twig \
        docker/copilot-start.sh Dockerfile
git commit -m "feat(copilot/insights): accept/edit/dismiss insight → chart write + delta tracking"
```

**Acceptance criteria:**
- Accept: pnotes row created; `copilot_insight_confirmed.action = 'accepted'`; card shows accepted state
- Edit: pnotes row created with confirmed (edited) text; `edit_delta_pct > 0` when text changed; card shows edited state
- Dismiss: no pnotes row; `copilot_insight_confirmed.action = 'dismissed'`; card shows dismissed state
- Re-clicking is idempotent (card buttons disabled after first action)
- All isolated tests green

> **Langfuse scoring (Phase 2 — deferred):** Once this task ships, add `copilot_insight_outcome` score emission (see Task 4.2 pattern) and `copilot_insight_edit_delta_pct` numeric score so Langfuse can surface which insight kinds require the most editing.

---

## Task 4.8 — Track insight + transcript deltas in Langfuse

**Why:** We store both the STT correction delta (`copilot_transcript_quality`) and the insight edit delta (`copilot_insight_confirmed.edit_delta_pct`) in the DB, but neither surfaces in Langfuse. Wiring these creates the full closed loop: the system can see, per session, how much the doctor trusted the AI's output.

**Scope:**
- After `recordTranscriptQuality()` succeeds, emit `copilot_stt_similarity_score` Langfuse score linked to the session's briefing trace_id
- After `InsightReviewService::record()` succeeds for `accepted` or `edited`, emit `copilot_insight_outcome` (CATEGORICAL) and `copilot_insight_edit_delta_pct` (NUMERIC) Langfuse scores
- Both scores use stable idempotency ids (pattern from Task 1.3)

**Files:**
- Modify: `src/ClinicalCoPilot/VisitCapture/TranscriptPersistenceService.php`
- Modify: `src/ClinicalCoPilot/Recording/InsightReviewService.php`
- Modify: `src/ClinicalCoPilot/Observability/LangfuseScoreEmitter.php` (add interface if absent)

**Steps:**

- [ ] **4.8.1** Inject `LangfuseScoreEmitter` into `TranscriptPersistenceService` (or pass trace_id to `recordTranscriptQuality`). Emit `copilot_stt_similarity_score` after successful insert.

- [ ] **4.8.2** Inject `LangfuseScoreEmitter` into `InsightReviewService`. After successful insert emit:
  - `copilot_insight_outcome` (CATEGORICAL: `accepted`/`edited`/`dismissed`)
  - `copilot_insight_edit_delta_pct` (NUMERIC, only for `edited`)

- [ ] **4.8.3** Tests: assert emitter calls with correct score names and values.

- [ ] **4.8.4** Deploy, trigger a correction and an insight review, verify both scores appear in Langfuse.

- [ ] **4.8.5** Add both score names to the Production Verification Queue (P-4 above).

- [ ] **4.8.6** Commit: `feat(copilot/observability): emit STT similarity + insight edit delta to Langfuse`

**Acceptance:** Two new score families visible in Langfuse under the session's trace IDs.

---

## ✅ TIER 4 VALIDATION GATE

- [ ] **4.G.1** Run full PHP test suite — green.
- [ ] **4.G.2** Run golden cohort eval — rank A.
- [ ] **4.G.3** End-to-end manual test:
  - Persist a 2-minute recording, refresh page, transcript reappears
  - Generate insights, accept one → pnotes row appears; Langfuse shows `copilot_insight_outcome=accepted`
  - Edit an insight → Langfuse shows `copilot_insight_edit_delta_pct > 0`
  - Open Co-Pilot in a fresh tab; multi-turn clarify with 3 questions; turn_index increments correctly
  - Force token expiry mid-visit; briefing survives; renewal works
- [ ] **4.G.4** All three alerts confirmed firing in synthetic tests.
- [ ] **4.G.5** Production Verification Queue: all P-1 through P-4 checked.
- [ ] **4.G.6** Final commit: `chore(eval): tier 4 final closed-loop evidence`.

---

# Subagent dispatch protocol

For each Task above, the orchestrator dispatches a subagent with this template:

```
Subagent type: general-purpose
Model: claude-sonnet-4-6
Scope: <Task's "Files" list>
Goal: <Task's title + acceptance criteria>
Constraints:
  - Modify ONLY files in scope. Do not introduce unrelated changes.
  - Follow the Step-by-step instructions in the Task. Do not skip TDD.
  - Run the verification command after the implementation step. Report exact output.
  - Do NOT run `git push` or open PRs.
  - Do NOT mark the task complete; report back so the orchestrator validates.
Return:
  - Diff summary (which files changed, line counts)
  - Verification command output (paste verbatim)
  - Any deviation from the steps + rationale
```

The orchestrator then:
1. Reads the diff
2. Re-runs the verification command independently
3. Manually validates the acceptance criteria (e.g., loads Langfuse UI to confirm)
4. If green: ticks the box, moves on
5. If not: dispatches a follow-up subagent with the specific failure as context

---

# Definition of done (whole document)

The Co-Pilot is "closed-loop production-grade" when **all four Tier validation gates pass** and:

- ✅ Every doctor click on accept/dismiss/flag/thumbs produces a measurable Langfuse score within 5 seconds
- ✅ Every PR triggers golden eval and blocks on regression
- ✅ Langfuse Sessions tab groups all traces from one visit
- ✅ Score taxonomy is published and ScoreConfigs lock the schema
- ✅ Session recording persists, with insight review wired to Langfuse scores
- ✅ Frontend lifecycle events visible in Langfuse alongside backend
- ✅ All three production alerts (zero-observation, fallback spike, cost anomaly) verified firing
- ✅ Mid-visit token expiry never destroys doctor work
- ✅ PHI canary tests guard the allowlist in CI

When all checkboxes are ticked, the system has graduated from "we observe what we did" to "we learn from what doctors did."
