# Railway Deploy Checklist — Clinical Co-Pilot

**Version:** 0.1
**Audience:** anyone running `railway up` against the openemr-app deployment
**Goal:** zero-surprise deploys. If everything below is green, the deploy is safe to ship.

---

## Pre-deploy verification (local)

Run from `docker/development-easy/` against the local Docker stack:

| # | Check | Command | Expected |
|---|---|---|---|
| 1 | PHP syntax on changed files | `for f in <changed.php>; do docker compose exec -T openemr php -l "/var/www/localhost/htdocs/openemr/$f"; done` | "No syntax errors detected" for every file |
| 2 | Isolated tests pass | `docker compose exec -T openemr bash -c "cd /var/www/localhost/htdocs/openemr && composer phpunit-isolated -- --filter 'ClinicalCoPilot'"` | All ClinicalCoPilot tests green |
| 3 | Twig templates compile | `docker compose exec -T openemr bash -c "cd /var/www/localhost/htdocs/openemr && composer phpunit-isolated -- --filter 'Twig'"` | All 281+ Twig tests green |
| 4 | Phpstan on changed files | `docker compose exec -T openemr bash -c "cd /var/www/localhost/htdocs/openemr && composer phpstan -- --memory-limit=2G <changed-paths>"` | 0 errors in **changed** files (pre-existing baseline noise OK) |
| 5 | Browser smoke (local) | Login at https://localhost:9300, open a patient, click Co-Pilot, generate briefing | Briefing renders; patient-questions and clinician-actions cards behave correctly |

---

## Database migrations

Run these SQL files **in order** before deploying. The feature branch introduces 3 new tables (plus the existing `copilot_briefing_cache`).

| Order | File | Creates |
|---|---|---|
| 1 | `sql/copilot_session.sql` | `copilot_session` + `copilot_transcript_event` |
| 2 | `sql/copilot_proposal_review.sql` | `copilot_proposal_review` |
| 3 | `sql/copilot_chart_audit.sql` | `copilot_chart_audit` |

**Order matters:** `copilot_proposal_review` and `copilot_chart_audit` have foreign-key-style references that assume `copilot_session` exists first.

Verification command — should show **4 rows** (3 new + existing `copilot_briefing_cache`):

```bash
mariadb -uroot -proot openemr -e "SHOW TABLES LIKE 'copilot_%';"
```

For the full step-by-step deploy recipe (including pre-migration backup and rollback SQL), see `docs/RAILWAY_DEPLOY_TONIGHT.md`.

---

## Required env vars (Railway dashboard)

These must already be set; the deploy assumes them.

| Var | Required? | Purpose | Notes |
|---|---|---|---|
| `COPILOT_SESSION_KEY` | **Yes — fail-closed** | HMAC signing key for co-pilot tokens | If missing, Co-Pilot returns 503 with `ERR_CONFIG_MISSING` at first request |
| `ANTHROPIC_API_KEY` | **Yes** for cloud LLM path | Anthropic Messages API credential | If missing, briefing returns 503 |
| `COPILOT_MODEL` | Optional | Override default model | Defaults to `claude-sonnet-4-6`. Use the bare Anthropic model id (no `anthropic/` prefix); legacy values with the prefix are still normalised by `AnthropicClient` |
| `COPILOT_LLM_BASE_URL` | Optional | Custom LLM endpoint | If unset, calls `https://api.anthropic.com/v1/messages` directly. Set only for local testing against an Anthropic-compatible mock |
| `COPILOT_LANGFUSE_ENABLED` | `1` if tracing enabled | Tracing toggle | Demo posture: `1` with Langfuse Cloud (synthetic data only). Production-PHI posture: `1` with Cloud HIPAA tier under BAA |
| `LANGFUSE_HOST` | When `COPILOT_LANGFUSE_ENABLED=1` | Langfuse endpoint | Three options: `https://cloud.langfuse.com` (EU regular), `https://us.cloud.langfuse.com` (US regular), `https://hipaa.cloud.langfuse.com` (HIPAA tier — requires BAA), or `http://langfuse-web:3000` (self-host on same Docker network) |
| `LANGFUSE_PUBLIC_KEY` / `LANGFUSE_SECRET_KEY` / `LANGFUSE_OTEL_ENDPOINT` | When `COPILOT_LANGFUSE_ENABLED=1` | Langfuse credentials + OTel ingestion endpoint | Generate keys per project in the Langfuse UI. `LANGFUSE_OTEL_ENDPOINT` is `${LANGFUSE_HOST}/api/public/otel/v1/traces` |
| `COPILOT_SESSION_TTL_SECONDS` | Optional | Session token lifetime in seconds | Default `900` (15 min), valid range 60–7200. Bumped from 300 in commit `dc0a2ee4a` to cover typical primary-care visit duration. |
| `COPILOT_AUDIT_PASSPHRASE` | Optional for staging/synthetic data; **required for any real-data deployment** | Seeds AES-256 encryption key for `copilot_chart_audit` | Falls back to a dev key when absent — **never use the dev fallback with real patient data**. |

---

## File coverage in Dockerfile

Every changed file is covered by an existing `COPY` directive:

| Changed path | Covered by |
|---|---|
| `src/ClinicalCoPilot/**` (validator, verifier, service, DTOs, claim flags) | `COPY src/ClinicalCoPilot/ ...` |
| `templates/patient/copilot/panel.html.twig` | `COPY templates/patient/copilot/ ...` |
| `interface/patient_file/summary/clinical_copilot_ajax.php` | `COPY interface/patient_file/summary/clinical_copilot_ajax.php ...` |
| `docs/*` (compliance, incident response, tradeoffs, etc.) | Not deployed (docs only) |
| `.github/workflows/copilot-eval.yml` | Not deployed (CI only) |
| `docker/development-easy/docker-compose.langfuse.yml` | Not deployed (local-only stack) |
| `docker/copilot-start.sh` | `COPY docker/copilot-start.sh /copilot-start.sh` |

---

## Deploy command

```bash
# From repo root
railway up
```

Railway rebuilds the Docker image from the current branch state and redeploys.
First request after deploy may be slow as caches warm.

---

## Post-deploy smoke (Railway)

Run **immediately** after deploy completes; do not move on until all green.

| # | Smoke step | URL / Action | Expected |
|---|---|---|---|
| 1 | App boots | https://openemr-app-production.up.railway.app/ | Login page renders |
| 2 | LoggingSafetyGate passes | Watch Railway logs during boot | No `ERR_LOGGING_UNSAFE`; if present, Co-Pilot will not serve |
| 3 | Login | admin / admin (or whatever creds are in Railway env) | Patient finder loads |
| 4 | Patient opens in new tab | Click any persona | New tab `pat_<pid>` opens; finder stays open |
| 5 | Co-Pilot button visible | Top of patient chart | Button renders in header |
| 6 | Session active | Click Co-Pilot | Badge shows "Session active" within 3s |
| 7 | Briefing renders | Click Generate Briefing (auto-fires after session) | Briefing prose appears; status badge correct |
| 8 | **Patient questions card** | After briefing | Card visible if verifier produced flags; hidden if not |
| 9 | **Clinician actions card** | After briefing | Card visible if validator flagged anything; hidden if not |
| 10 | **Show more toggle** | If either card has > 3 items | "Show N more" button reveals; "Show fewer" collapses |
| 11 | Clarify | Type a question, submit | Answer appears in clarify log |
| 12 | Token expiry | Wait > 15 min (default TTL), attempt clarify | "Session expired" — re-open Co-Pilot |

If any step fails, **roll back immediately**: Railway deployment history → restore previous successful deploy.

---

## Rollback

```bash
# Via Railway dashboard:
# Deployments → previous successful deploy → Redeploy
```

Rollback time: under 1 minute. The image is already built; Railway just routes
traffic back.

---

## Known caveats / edge cases

| Caveat | Impact | Mitigation |
|---|---|---|
| Cached briefings from before this deploy may not have `clinician_actions` field | UI defaults to empty list; cards stay hidden — no error | The JS guards with `Array.isArray(...)` |
| Anthropic rate limits the configured model (429) | `AnthropicClient` raises `CoPilotException`; controller renders `PostGenerationValidator`'s deterministic three-section fallback so the doctor sees a degraded-mode briefing rather than an error; trace records the failed model | None needed; the deterministic fallback is by design. Watch Langfuse for sustained 429 rate and adjust account limits if it persists. |
| Langfuse exporter temporarily unavailable | Traces/scores may be delayed or missing for affected requests | Check Railway logs for `ClinicalCoPilot` observability warnings, then re-run a briefing/clarify smoke |
| First request after cold deploy is slow | Initial briefing latency higher than steady-state | Acceptable; subsequent requests are within latency targets |
| Database state drift between Railway and local | Persona data may differ | Re-run seed if needed (see `docker/copilot-start.sh`) |

---

## What's NOT deployed by `railway up`

These are local-only or repo artifacts:

- `docker/development-easy/docker-compose.langfuse.yml` and its companion files
- All files under `docs/`
- All files under `.github/workflows/`
- All files under `tests/`

The Railway deploy is application code only.

---

## Sign-off line

Once steps 1–12 above are green, the deploy is shipped. Add a note to
`docs/STATUS.md` or commit-log indicating the deploy has been verified and
when. If something fails, document the failure in `docs/INCIDENTS.md`
(redacted as needed) per `docs/INCIDENT_RESPONSE.md`.
