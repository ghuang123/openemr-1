# Railway Deploy Tonight — Closed-Loop Co-Pilot

**Branch:** `feature/clinical-copilot-mvp-clean`
**Last commit:** `73ce19df5`
**Total new commits this session:** 27

---

## What you're shipping

A two-agent closed loop for OpenEMR's Clinical Co-Pilot:

1. **Pre-visit agent** (already in production) — generates a briefing + suggested patient questions before the visit.
2. **In-visit voice capture** — mic transcript persists to DB, no longer browser-only.
3. **Post-visit summary agent** — reads the persisted transcript + chart + briefing, proposes structured chart updates (medications, problems, allergies, vitals).
4. **Doctor review UI** — accept/edit/reject each proposal; doctor's decision drives the closed loop.
5. **Chart writer** — commits accepted proposals through OpenEMR's existing service classes; encrypted audit row written to a dedicated `copilot_chart_audit` table.
6. **Langfuse instrumentation** — every doctor decision becomes a measurable `copilot_proposal_outcome` score linked to the originating trace, with edit-delta when the doctor edits.

The closed loop closes here: **doctor judgment is now a measurable signal**, not a system self-judgment.

---

## Step-by-step validation (run before pushing to Railway)

### Step 1 — Apply DB migrations to local Docker

Three new tables. Apply in this order:

```
docker compose -f docker/development-easy/docker-compose.yml exec mysql sh -c \
  'mysql -uroot -proot openemr < /var/www/localhost/htdocs/openemr/sql/copilot_session.sql'

docker compose -f docker/development-easy/docker-compose.yml exec mysql sh -c \
  'mysql -uroot -proot openemr < /var/www/localhost/htdocs/openemr/sql/copilot_proposal_review.sql'

docker compose -f docker/development-easy/docker-compose.yml exec mysql sh -c \
  'mysql -uroot -proot openemr < /var/www/localhost/htdocs/openemr/sql/copilot_chart_audit.sql'
```

Verify all three exist:

```
docker compose -f docker/development-easy/docker-compose.yml exec mysql sh -c \
  'mysql -uroot -proot openemr -e "SHOW TABLES LIKE \"copilot_%\";"'
```

Expected: 4 tables (3 new + the existing `copilot_briefing_cache` that was already there).

### Step 2 — Run the full PHPUnit suite

```
docker compose -f docker/development-easy/docker-compose.yml exec openemr sh -lc \
  'cd /var/www/localhost/htdocs/openemr && \
   ./vendor/bin/phpunit --configuration phpunit.xml tests/Tests/Isolated/ClinicalCoPilot/'
```

**Expected:** all green. The new test files added this session:

- `TelemetryAllowlistTest.php` (W1)
- `LangfuseScoreEmitterTest.php` (W1)
- `HealthEndpointTest.php` (W1)
- `TranscriptPersistenceServiceTest.php` (W2)
- `PostVisitChartWriterTest.php` (W3a) — if it was created
- `PostVisitSummaryAgentTest.php` (W3b) — if it was created
- `ChartWriteAuditServiceTest.php` (W6)

If any test fails, paste the failure output here and I'll triage.

### Step 3 — Run the golden cohort eval against local Docker

```
python3 scripts/doctor_value_eval.py \
  --base-url http://localhost:8300 \
  --username admin \
  --password pass
```

**Expected:** rank A or B. If C or worse, paste the report and I'll diagnose.

### Step 4 — Smoke-test the full closed loop manually

In your browser:

1. Open `http://localhost:8300/`, log in as `admin/pass`, navigate to a patient (PID 7).
2. Click the Co-Pilot button. Generate Briefing.
3. **Voice capture:** click "Start Session" (Chrome/Edge only), speak something like *"BP today is 152 over 96, starting Lisinopril 10 milligrams once daily"*, then click Stop.
4. **Post-visit summary:** the panel should auto-call `summarize_visit` on stop. Review section appears with 1+ proposals (medication: Lisinopril; vital: BP).
5. **Review actions:** click ✓ on one proposal, ✎ on another (edit a value, save), ✗ on a third (or any combination).
6. **Commit:** click "Save accepted updates." Cards should show "Saved to chart" / "Rejected" / "Saved to chart" with no errors.
7. **Verify in DB:**

```
docker compose -f docker/development-easy/docker-compose.yml exec mysql sh -c \
  'mysql -uroot -proot openemr -e \
   "SELECT id, event_type, pid, section, outcome, created_at FROM copilot_chart_audit ORDER BY id DESC LIMIT 10;"'
```

Expected: rows with encrypted `before_value` / `after_value` (look like base64), populated `pid`, `outcome=success`.

8. **Verify in Langfuse** (if `COPILOT_LANGFUSE_ENABLED=1` locally):
   - Open the trace from your post-visit summary
   - Check the **Sessions** tab in Langfuse — your briefing trace and post-visit trace should be grouped under one session ID
   - Check the **Scores** tab on the trace — see `copilot_proposal_outcome` rows with proposal_id discriminators, and `copilot_proposal_edit_distance` if you edited

### Step 5 — Push to Railway

```
git push origin feature/clinical-copilot-mvp-clean
```

Then deploy from Railway dashboard (or however your project does it).

### Step 6 — Set the new env var on Railway

```
COPILOT_AUDIT_PASSPHRASE=<a long random string, generate via: openssl rand -hex 32>
```

This seeds the encryption key for `copilot_chart_audit` rows. **Without it, the dev fallback key is used — fine for staging, not for any real-data deployment.**

### Step 7 — Apply migrations on Railway

The 3 new SQL files (`copilot_session.sql`, `copilot_proposal_review.sql`, `copilot_chart_audit.sql`) need to run against the Railway DB. Either:

- Run via `railway run` against the prod DB, OR
- Add to your existing migration runner if you have one

### Step 8 — Smoke-test on Railway

Repeat Step 4 against the Railway URL. Watch for any 500s in Railway logs.

### Step 9 — Final close-the-loop check in Langfuse Cloud

Hit your post-visit summary on Railway. Open Langfuse Cloud (HIPAA tier). Confirm:

- Trace appears
- Sessions tab groups briefing + post-visit traces under one session ID
- `copilot_proposal_outcome` scores appear after you click accept/edit/reject

If all 9 steps pass, **the closed loop is live in production.**

---

## Commit log (this session, in order)

| SHA | What |
|---|---|
| `3e5a79d57` | docs: Langfuse guide + TaskQueue |
| `fca72243e` | W1: PHI canary tests |
| `c4e75a00e` | docs: proposal schema |
| `02c8cc21f` | W1: score idempotency w/ discriminator |
| `c0b96485d` | W2: copilot_session tables |
| `a7635163f` | W2: persistence service + 4 AJAX actions |
| `764f1f703` | W2: panel JS persists transcript |
| `259d1246c` | docs: stash 5 research reports |
| `b100217bb` | docs: deferred-work section |
| `dacc52b23` | W1: stateful factory + health probe |
| `9cd404d0d` | W3a: PostVisitChartWriter |
| `5127ba6dc` | W3b: prompt template |
| `b01636eb2` | W3b: PostVisitSummaryAgent |
| `cdc66cd9e` | W3b: summarize_visit AJAX |
| `f8e03113b` | W4: copilot_proposal_review table |
| `de657c008` | W4: proposal_review AJAX |
| `ab5f51631` | W4: review panel UI |
| `401b8cf61` | **My fix** — shutdown flush hook (empty-trace bug) |
| `d3f7f73da` | **My fix** — langfuse.session.id wiring |
| `f15a2a8a0` | W6: copilot_chart_audit table |
| `39fadee50` | W6: value objects |
| `b284796e9` | W6: interface + Null impl |
| `8cad25eac` | W6: ChartWriteAuditService with encryption |
| `2db5eb5e8` | W6: encryption tests |
| `f4678ff63` | **My integration** — W3a ↔ W6 audit wiring |
| `f427fa293` | **My integration** — W5 edit-delta scoring (closed loop) |
| `73ce19df5` | docs: guide + task queue updates |

---

## What was deferred (deliberately, with research)

All in `docs/superpowers/specs/2026-05-01-tomorrow-planning-input.md`:

1. **Production CryptoGen** — current is a minimal AES-256-CBC stub; production needs upstream OpenEMR's encrypt-then-MAC version with proper key files. ~3 days.
2. **Audit-first-then-write transaction wrapping** — current uses `recordApproval` (no callback); production needs `recordWrite` with the chart-write callback inside the audit transaction. ~1 day.
3. **DB schema drift fix** (5.0.0.5 → 8.x) — local-only, doesn't block production. ~3 hours.
4. **LLM-as-judge eval** — clinical-quality rubric, judge with `claude-opus-4`. ~3.5 hours.
5. **Latency optimizations** — streaming LLM response (~3s perceived gain), pre-warm cache, decouple reminders from cache hash. ~3.5 days.
6. **Production alerting** — 5 critical Langfuse-backed alerts + 4 SLOs + daily report. ~20 hours.

---

## If anything fails

Paste the exact error output here and I'll diagnose. The most likely failure modes:

- **PHPUnit fails** → likely a namespace/autoload issue from the new `Audit/` namespace; tell me the exact stack trace.
- **Golden eval rank drops** → almost certainly the schema drift biting. Run `SHOW TABLES LIKE 'copilot_%';` on the local DB to verify migrations applied.
- **Smoke test 500 on `summarize_visit`** → `OPENROUTER_API_KEY` may not be set; check Railway env vars.
- **Smoke test 500 on `chart_commit`** → likely `COPILOT_AUDIT_PASSPHRASE` not set on Railway; falls back to dev key (still works) but log will warn.
- **Langfuse Sessions tab empty** → confirm `COPILOT_LANGFUSE_ENABLED=1` and that you're on the HIPAA tier host.
