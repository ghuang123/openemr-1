# Track 3 — Implementation Prompt (SMART-on-FHIR Outbound Client)

> **Audience:** A fresh coding subagent (Sonnet 4.6 or Opus 4.7) dispatched by the orchestrator AFTER Track 7 #1 has fully landed.
>
> **Status:** DRAFT — pre-staged while Track 7 #1 implementation runs. Orchestrator will re-verify CoPilotService.php and clinical_copilot_ajax.php line references before dispatch.
>
> **Source spec:** `docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md`.

---

## SUBAGENT PROMPT — copy from here ↓

You are implementing Track 3 of the Clinical Co-Pilot FHIR hybrid plan: an OUTBOUND SMART-on-FHIR client that authenticates to the SMART Health IT sandbox and fetches FHIR R4 resources for the Track 2 FHIR adapter to consume. OpenEMR today is a SMART **Authorization Server** (`src/RestControllers/SMART/`); you are building the **client side** from scratch in a separate namespace (`src/ClinicalCoPilot/Smart/`). The two roles MUST NOT share types, routes, or session state.

You are NOT building the FHIR adapter (Track 2), the hybrid orchestrator (Track 5), or the UI for the launch button (deferred to Track 6 / Track 5). You ARE building the auth dance + token store + Guzzle-based FHIR fetcher + the entry/callback routes.

### REQUIRED READING (in order; do not skip)

1. `docs/FHIR_TOMORROW_HANDOFF.md` — locked decisions, dependency graph, DoD template.
2. `docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md` — source spec.
3. `src/RestControllers/SMART/SMARTAuthorizationController.php` — confirms OpenEMR is the AS. Your code must NOT touch this file or import from its namespace.
4. `interface/smart/admin-client.php`, `interface/smart/ehr-launch-client.php`, `interface/smart/register-app.php` — existing SMART entry-point convention. New files (`launch.php`, `callback.php`) match this pattern.
5. `composer.json` — confirm Guzzle is present (per locked decision).
6. `src/Common/Crypto/CryptoGen.php` (or wherever the `CryptoInterface` lives — orchestrator confirmed it's in `src/Common/Crypto/`) — token encryption pattern.
7. `src/ClinicalCoPilot/Audit/ChartWriteAuditService.php` (W6 audit pattern) — reference for the encrypted-storage + dev-stub pattern used here.
8. `CLAUDE.md` — coding standards.

### LOCKED DECISIONS (do NOT relitigate)

- **Single-tenant v1.** No per-tenant token segregation. One OpenEMR install, one set of registered clients.
- **SMART Health IT sandbox first** (`https://launch.smarthealthit.org`). Engineering target is the sandbox. Epic App Orchard is a parallel paper track; engineering does NOT block on it.
- **Roll-your-own client over Guzzle.** No external SMART client library.
- **R4 only.**
- **Sessions on `/tmp` for now.** Redis deferred. Track 3 functions correctly within a single browser session on a single PHP-FPM worker. Document the limitation.
- **EHR-launched flow only.** Standalone launch is out of scope.
- **PKCE mandatory.** Both SMART Health IT and Epic require it.

### ORCHESTRATOR SIMPLIFICATIONS (relative to source spec)

Five simplifications — follow the prompt, not the spec, where they differ:

1. **Single-commit implementation, no Phase 1/Phase 2 split.** Nothing consumes the client until Track 2 lands; there's no production hot-path to be careful of phasing. Ship the whole client in one focused commit.

2. **Skip the dedicated `copilot_smart_discovery_cache` DB table.** Cache `.well-known/smart-configuration` responses in APCU (PHP in-memory, TTL 24h) if available; if not, refetch each request (sandbox tolerates this; SMART configuration responses are small). Reason: one EHR (sandbox) doesn't justify a DB table. When 2+ EHRs land, the orchestrator will add the table as a separate task.

3. **Skip the "Reconnect to <EHR>" user-modal fallback.** Throw `SmartReauthRequiredException` and let Track 2's FHIR adapter convert it to `VerificationStatus::CannotAnswer` (existing fallback path). UI modal is a Track 6 / Track 5 deliverable when the launch button + reconnect flow get wired into the panel template. Reason: modal requires Twig + JS work that isn't Track 3 scope.

4. **Skip the `COPILOT_SMART_FAKE_EHR` config knob.** Use real env vars for sandbox vs production (different `COPILOT_SMART_ISS` values, etc.). Reason: the "fake EHR" is a deployment shortcut adding code complexity; staging/production already differ via env, no extra knob needed.

5. **Skip the appendix Epic App Orchard checklist as engineering work.** That's paperwork for the business owner; reference the source spec's appendix where the paper-track items live, but do not write code or scripts for it.

If a future PR review asks for any of these cuts, point to this paragraph.

### FILES (concrete paths)

**New files:**

- `src/ClinicalCoPilot/Smart/SmartLaunchInitiator.php`
- `src/ClinicalCoPilot/Smart/SmartCallbackHandler.php`
- `src/ClinicalCoPilot/Smart/SmartTokenStore.php` (encrypted DB-backed)
- `src/ClinicalCoPilot/Smart/SmartFhirClient.php` (Guzzle wrapper + auto-refresh on 401)
- `src/ClinicalCoPilot/Smart/SmartDiscoveryCache.php` (APCU-backed; refetches on miss)
- `src/ClinicalCoPilot/Smart/SmartClientConfig.php` (env-driven config; redacts secrets in `__debugInfo()`)
- `src/ClinicalCoPilot/Smart/Exception/SmartReauthRequiredException.php`
- `src/ClinicalCoPilot/Smart/Exception/SmartRateLimitException.php`
- `src/ClinicalCoPilot/Smart/Exception/SmartUpstreamException.php`
- `src/ClinicalCoPilot/Smart/Exception/SmartDisabledException.php`
- `src/ClinicalCoPilot/Smart/Exception/SmartLaunchFailedException.php`
- `interface/smart/launch.php` (thin entry-point matching existing convention)
- `interface/smart/callback.php` (thin entry-point matching existing convention)
- `src/Migrations/Version<TIMESTAMP>AddCopilotSmartTokenTable.php` (Doctrine migration creating `copilot_smart_token`)
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartLaunchInitiatorTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartCallbackHandlerTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartTokenStoreTest.php` (mock crypto + DB)
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartFhirClientTest.php` (mock Guzzle handler)
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartDiscoveryCacheTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/SmartClientConfigTest.php`
- `tests/Tests/Isolated/ClinicalCoPilot/Smart/HapiSmokeTest.php` (single connectivity test, runs only with `SMART_RUN_NETWORK_TESTS=1` env)

**No modifications to existing production code in this track.** The client is a self-contained capability that Track 2 will consume.

**DO NOT MODIFY:**
- `docs/ARCHITECTURE.md` — DEFERRED per user rule.
- `docs/COVERAGE_MATRIX.md` (M)
- `src/ClinicalCoPilot/Dto/BriefingResponse.php` (M)
- `src/ClinicalCoPilot/Dto/ClarifyResponse.php` (M)
- `src/RestControllers/SMART/*` — that's the Authorization Server; you are building the CLIENT in a separate namespace. Cross-importing is a code-review rejection.

### DB migration: `copilot_smart_token`

```sql
CREATE TABLE copilot_smart_token (
    id              BIGINT UNSIGNED      NOT NULL AUTO_INCREMENT,
    user_id         BIGINT UNSIGNED      NOT NULL,
    fhir_iss        VARCHAR(512)         NOT NULL,
    patient_fhir_id VARCHAR(128)         NULL,
    access_token_encrypted   MEDIUMBLOB  NOT NULL,
    refresh_token_encrypted  MEDIUMBLOB  NULL,
    id_token_encrypted       MEDIUMBLOB  NULL,
    expires_at      DATETIME             NOT NULL,
    scopes_json     TEXT                 NOT NULL,
    last_refresh_at DATETIME             NULL,
    refresh_failed  TINYINT(1)           NOT NULL DEFAULT 0,
    created_at      DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_user_iss (user_id, fhir_iss),
    KEY idx_expires_at (expires_at),
    CONSTRAINT fk_copilot_smart_token_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Token columns are `MEDIUMBLOB` because CryptoGen ciphertext is binary. No plaintext on disk ever.

### Required scopes (v1)

```
launch openid fhirUser
patient/Patient.read
patient/Condition.read
patient/AllergyIntolerance.read
patient/Observation.read
```

`offline_access` MAY be added if needed for refresh; verify against SMART Health IT sandbox behavior.

### SMART launch flow (EHR launch, R4 — verbatim from spec §2)

1. **Pre-registration** (one-time, per-EHR): record `client_id`, `client_secret` (encrypted), `redirect_uri`, default `iss`. Read from env: `COPILOT_SMART_CLIENT_ID_<ISS_SLUG>`, `COPILOT_SMART_CLIENT_SECRET_<ISS_SLUG>`.
2. **Launch entry point**: external EHR redirects to `https://<host>/interface/smart/launch.php?iss=<fhir-base>&launch=<launch-token>`. `SmartLaunchInitiator` validates `iss` against env-allowlist, stores launch context in PHP session.
3. **Endpoint discovery**: GET `${iss}/.well-known/smart-configuration`. Cache in APCU (TTL 24h) keyed by `iss`.
4. **Authorization request**: redirect user to `authorization_endpoint` with `response_type=code`, `client_id`, `redirect_uri`, `launch`, `scope` (the v1 set above), `state` (HMAC-bound to PHP session id + iss), `aud=<iss>`, `code_challenge` (PKCE-S256), `code_challenge_method=S256`.
5. **User authenticates at the EHR**, redirects back to `redirect_uri` with `?code=&state=`.
6. **Callback validation + code exchange**: `SmartCallbackHandler` validates `state` (CSRF + iss-binding), POSTs to `token_endpoint` with `grant_type=authorization_code`, `code`, `redirect_uri`, `client_id`, `client_secret`, `code_verifier`. Response: `access_token`, `refresh_token`, `expires_in`, `scope`, `patient`, `id_token`. Validate `id_token` (`iss`, `aud`, `sub`, `exp`, `iat`, signature against EHR's JWKS).
7. **Token storage**: encrypted via `CryptoGen` (production) or stub (dev) — match the W6 audit pattern. Persist via `SmartTokenStore`.
8. **Redirect into Co-Pilot panel**: with SMART context attached to session.

### Token refresh / 401 retry / silent re-auth

- **Proactive (silent)**: `SmartFhirClient::ensureFreshToken()` runs before every request. If `expires_at - now() < 60s`, refresh synchronously. Span attribute `refresh_event=proactive`.
- **Reactive (401)**: refresh once, retry once. If retry succeeds, normal return. If retry fails, throw `SmartReauthRequiredException`. Span attribute `refresh_event=reactive_401`.
- **Refresh failure**: mark `refresh_failed=1` in token row, throw `SmartReauthRequiredException`.
- **429**: honor `Retry-After`. Single retry. Second 429 → `SmartRateLimitException`.
- **5xx**: single retry with 500 ms jitter. Then `SmartUpstreamException`.
- **Network/timeout**: no retry on non-idempotent calls; single retry on GET. Default Guzzle: 10 s connect, 20 s total.

### Telemetry (PHI-clean — explicit allowlist)

OTel + Langfuse spans under namespace `openemr.copilot.smart.*`:

| Attribute | Type |
|---|---|
| `openemr.copilot.smart.request_id` | string (UUIDv4 per request) |
| `openemr.copilot.smart.fhir_iss` | string |
| `openemr.copilot.smart.token_state` | enum `fresh\|refreshed\|reauth_required` |
| `openemr.copilot.smart.refresh_event` | enum `proactive\|reactive_401\|failed` |
| `openemr.copilot.smart.http_status` | int |
| `openemr.copilot.smart.resource_type` | string (e.g. `Patient`) — NEVER the resource id |
| `openemr.copilot.smart.duration_ms` | int |
| `openemr.copilot.smart.error_class` | string (exception class name, no message) |

**FORBIDDEN attributes** (CI lint will flag): `access_token`, `refresh_token`, `id_token`, `code`, `state`, `code_verifier`, `client_secret`, any FHIR resource body, any PHI identifier (mrn, ssn, phone, name, dob).

The Co-Pilot allowlist already covers `openemr.copilot.*` prefix — no allowlist change required. Add an explicit positive test in `tests/Tests/Isolated/ClinicalCoPilot/TelemetryAllowlistTest.php` for `openemr.copilot.smart.token_state`.

### Feature flag

`COPILOT_FHIR_CLIENT_ENABLED` (default `0`). When `0`:
- `interface/smart/launch.php` returns 404
- `SmartFhirClient` constructor throws `SmartDisabledException` if anyone instantiates it
- The token store + migrations exist (additive only) but no code path uses them

This is the off-by-default kill switch.

### Verification (run from repo root via Docker, after `cd docker/development-easy/`)

```bash
docker compose exec -T openemr sh -c 'cd /var/www/localhost/htdocs/openemr && vendor/bin/phpunit'
docker compose exec -T openemr sh -c 'cd /var/www/localhost/htdocs/openemr && composer phpcs 2>&1 | tail -20'
```

NOTE: `composer phpstan` and `devtools unit-test`/`api-test` may report pre-existing config issues. The Track 1 + Track 7 #1 agents documented this. Substitute `vendor/bin/phpunit` directly. Verify your changes don't introduce NEW failures vs the pre-Track-3 baseline.

`vendor/bin/phpunit` should report > 129 passes (Track 1 added 11; Track 7 #1 added more; you add ~30 for the SMART client suite).

`HapiSmokeTest` runs only when `SMART_RUN_NETWORK_TESTS=1` is set; otherwise it `markTestSkipped`. Reason: CI shouldn't depend on external network.

### Single commit message

```
feat(copilot/smart): add outbound SMART-on-FHIR client (sandbox-first, EHR-launch only)

Track 3 — outbound SMART/FHIR client built from scratch under
src/ClinicalCoPilot/Smart/. OpenEMR is a SMART Authorization Server
(src/RestControllers/SMART/); this is the CLIENT side, separate
namespace, separate session state. Single-tenant, R4-only,
EHR-launch-only, PKCE-mandatory.

Components: SmartLaunchInitiator (iss validation + authorize
redirect), SmartCallbackHandler (state validation + code exchange),
SmartTokenStore (encrypted DB), SmartFhirClient (Guzzle wrapper with
proactive + reactive refresh), SmartDiscoveryCache (APCU-backed,
24h TTL), SmartClientConfig (env-driven, redacts secrets).

Routes: interface/smart/launch.php and interface/smart/callback.php
(thin entry points matching existing OpenEMR SMART convention).

Feature flag: COPILOT_FHIR_CLIENT_ENABLED (default 0). When 0,
launch.php returns 404 and SmartFhirClient throws.

Three orchestrator simplifications relative to source spec:
- Skip dedicated discovery cache DB table (APCU is sufficient for v1)
- Skip user-modal reconnect (deferred to Track 6 UI work)
- Skip COPILOT_SMART_FAKE_EHR knob (env config differentiates
  staging vs production)

Refs: docs/superpowers/specs/2026-05-02-track3-smart-on-fhir-client.md
Assisted-by: Claude Code
```

### Definition of Done

1. **Off-by-default flag** — `COPILOT_FHIR_CLIENT_ENABLED=0` default. ✓ done by design.
2. **Tests green** — `vendor/bin/phpunit` passes ≥ Track-2-baseline + 30 new tests. ✓ verifiable in session.
3. **Field-level parity** — N/A for this track (no read/write of OpenEMR data; this is the OUTBOUND client). Note in risk register.
4. **Telemetry** — span attributes per the table above. PHI canary tests cover the new prefix. ✓ in session.
5. **ARCHITECTURE.md / COVERAGE_MATRIX.md** — DEFERRED per user rule.
6. **Railway smoke** — DEFERRED. Track 3 alone has no consumer; smoke happens when Track 2 lands and uses the client. Mark in return report.
7. **Performance benchmark** — DEFERRED. Same reason: no consumer yet.
8. **Code review** — DEFERRED. Review happens at PR phase.
9. **Rollback** — verified in session by setting `COPILOT_FHIR_CLIENT_ENABLED=0` (default) → launch.php 404, SmartFhirClient throws if instantiated.
10. **Risk register** — update `docs/COPILOT_FHIR_RISK_REGISTER.md` row #3 (SMART AS-vs-client confusion) to `mitigated by Track 3 (commit <sha>)`. Risk register is exempt from the ARCHITECTURE.md gate (per orchestrator memory).

### Return contract

When complete, report (under 600 words):

1. Commit SHA + diff summary (file count + line counts)
2. Verification command outputs (verbatim, last 30 lines):
   - `vendor/bin/phpunit`
   - `composer phpcs`
3. **DoD checklist** — each criterion `done | deferred | blocked` with one-sentence justification.
4. **Deviations** — anything you executed differently. Zero deviations = "no deviations."
5. **Open questions** — anything that surfaced needing orchestrator judgment.
6. **The DB migration was applied?** Note whether you ran the migration locally or whether it's pending. The orchestrator handles per-environment migration runs.

Do NOT push. Do NOT open a PR. Do NOT modify ARCHITECTURE.md or the protected M files.

## SUBAGENT PROMPT — copy from above ↑
