# Track 3 — SMART-on-FHIR Outbound Client (v1, R4, Single-Tenant)

**Status:** Spec — not yet implemented
**Owner placeholder:** TBD
**Branch target:** `feature/clinical-copilot-mvp-clean`
**Starting commit:** `f9ffdffcd`
**Locked decisions honored:** single-tenant v1; SMART Health IT sandbox first; roll-your-own (Guzzle) FHIR client; R4 only; Redis deferred.

---

## 1. Goal

Clinical Co-Pilot needs an **outbound** SMART-on-FHIR client capable of authenticating to the SMART Health IT sandbox (`https://launch.smarthealthit.org`) — and eventually Epic App Orchard, gated on paper-track approval — fetching FHIR R4 resources (Patient, Condition, AllergyIntolerance, Observation) for use by the Track 2 FHIR adapter, with token refresh, 401 retry, and graceful user-facing degradation when re-authentication is required. OpenEMR today is a SMART **Authorization Server** (see `src/RestControllers/SMART/SMARTAuthorizationController.php`); it has never been a SMART **client**. This track builds the client side from scratch under `src/ClinicalCoPilot/Smart/` so the two roles never share types, routes, or session state. The deliverable is read-only, EHR-launched, single-tenant, and feature-flagged off by default. It is the hard prerequisite for Track 2 — without auth tokens, the FHIR adapter is dead code.

---

## 2. SMART Launch Flow (EHR launch, R4)

Standalone launch is **out of scope**; only the EHR-launched profile is supported in v1.

### Step 0 — Pre-registration (one-time, per-EHR)
For each external EHR (sandbox or production) the OpenEMR instance is registered as a confidential client. Recorded values: `client_id`, `client_secret` (encrypted), `redirect_uri`, default `iss` (the EHR's FHIR base URL). For SMART Health IT, registration is implicit (the sandbox accepts any redirect_uri matching what's passed during launch).

### Step 1 — Launch entry point
External EHR redirects user's browser to:
```
https://<openemr-host>/interface/smart/launch?iss=<fhir-base>&launch=<opaque-launch-token>
```
`SmartLaunchInitiator` captures `iss` + `launch`, validates `iss` against an allowlist (sandbox + any registered Epic instance), and stores the launch context in the user's PHP session.

### Step 2 — Endpoint discovery
GET `${iss}/.well-known/smart-configuration` → cache the result in DB (TTL 24h) keyed by `iss`. Required fields extracted: `authorization_endpoint`, `token_endpoint`, `capabilities`, `scopes_supported`. Fallback: if `smart-configuration` is absent, fall back to the `CapabilityStatement.rest.security.extension` per SMART v1 spec.

### Step 3 — Authorization request
Redirect user to `authorization_endpoint` with:
```
response_type=code
client_id=<our-id>
redirect_uri=https://<openemr-host>/interface/smart/callback
launch=<launch-token>
scope=launch openid fhirUser patient/Patient.read patient/Condition.read patient/AllergyIntolerance.read patient/Observation.read
state=<csrf-bound-random>
aud=<iss>
code_challenge=<PKCE-S256>
code_challenge_method=S256
```
`state` is HMAC-bound to the user's PHP session id and the `iss`. PKCE is mandatory even for confidential clients (Epic and SMART Health IT both require it).

### Step 4 — User authenticates at the EHR
User authenticates at the EHR, grants requested scopes, and is redirected to our `redirect_uri` with `?code=<auth-code>&state=<state>`.

### Step 5 — Callback validation + code exchange
`SmartCallbackHandler` validates `state` (CSRF + iss-binding), then POSTs to `token_endpoint`:
```
grant_type=authorization_code
code=<auth-code>
redirect_uri=<same as before>
client_id=<our-id>
client_secret=<our-secret>     # confidential client; HTTP Basic also acceptable
code_verifier=<pkce-verifier>
```
Response contains `access_token`, `refresh_token`, `expires_in`, `scope`, `patient` (FHIR resource id), `id_token` (validated for `iss`/`aud`/`sub`).

### Step 6 — Token storage + redirect into Co-Pilot
Tokens are encrypted and persisted via `SmartTokenStore`. User is redirected to the Co-Pilot panel for the bound patient with the SMART context attached to the session.

### Required scopes for v1
```
launch openid fhirUser
patient/Patient.read
patient/Condition.read
patient/AllergyIntolerance.read
patient/Observation.read
```
Practitioner-level (`user/...`) scopes are out of scope for v1. Standalone launch (`launch/patient`) is out of scope.

---

## 3. Component Design

All new files live under `src/ClinicalCoPilot/Smart/` so they are namespacing-isolated from the existing `src/RestControllers/SMART/` (Authorization Server) code. PSR-4: `OpenEMR\ClinicalCoPilot\Smart\*`.

| Component | Path | Responsibility |
|---|---|---|
| Launch initiator | `src/ClinicalCoPilot/Smart/SmartLaunchInitiator.php` | Parse `iss` + `launch`, validate against allowlist, fetch/cache discovery doc, build authorize URL with PKCE + state, redirect. |
| Callback handler | `src/ClinicalCoPilot/Smart/SmartCallbackHandler.php` | Validate `state`, exchange `code` for tokens, persist tokens, redirect into Co-Pilot. |
| Token store | `src/ClinicalCoPilot/Smart/SmartTokenStore.php` | Encrypted DB-backed read/write (CryptoGen). Methods: `store()`, `loadForUser()`, `markRefreshFailed()`, `revoke()`. |
| FHIR client | `src/ClinicalCoPilot/Smart/SmartFhirClient.php` | Guzzle wrapper: `getResource(string $type, string $id)`, `searchResource(string $type, array $params)`. Auto-refresh on 401, respects `429` (Retry-After), OTel-instrumented, never logs token values. |
| Discovery cache | `src/ClinicalCoPilot/Smart/SmartDiscoveryCache.php` | DB-backed cache of `.well-known/smart-configuration` keyed by `iss`, TTL 24h. |
| Config | `src/ClinicalCoPilot/Smart/SmartClientConfig.php` | Reads env: client id/secret per registered EHR, allowed `iss` list, fake_ehr toggle, feature flag. |
| Routes | `interface/smart/launch.php`, `interface/smart/callback.php` | Thin entry-point scripts that bootstrap the OpenEMR kernel, instantiate the controllers, and dispatch. (Pattern matches existing `interface/smart/admin-client.php`, `ehr-launch-client.php`, `register-app.php`.) |

### DB migration: `copilot_smart_token`

Doctrine migration (new file under `src/Migrations/`). DDL:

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

CREATE TABLE copilot_smart_discovery_cache (
    fhir_iss        VARCHAR(512)         NOT NULL,
    document_json   MEDIUMTEXT           NOT NULL,
    fetched_at      DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME             NOT NULL,
    PRIMARY KEY (fhir_iss(255))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Token columns are `MEDIUMBLOB` because CryptoGen ciphertext is binary (envelope + IV + HMAC). Per locked decision, no token plaintext is ever written to disk.

### Routes — verified path convention

`interface/smart/admin-client.php`, `interface/smart/ehr-launch-client.php`, `interface/smart/register-app.php` already exist as thin entry-point PHP files under `interface/smart/`. The new files (`launch.php`, `callback.php`) follow the same convention: a 20-line bootstrapping script that resolves the controller from the container and invokes it. **Sub-decision (chosen for simplicity):** stay with classic `interface/smart/*.php` entry points rather than introducing a new front-controller route, because the existing SMART Authorization Server flow already uses this pattern and our infra doesn't need a registry change.

**Public URLs:**
- Launch: `https://<host>/interface/smart/launch.php`
- Callback: `https://<host>/interface/smart/callback.php`

The redirect_uri registered with each EHR is the `callback.php` URL exactly (no query parameters; `iss` is recovered from session state).

---

## 4. Token Refresh, 401 Retry, Silent Re-Auth, User-Modal Fallback

### 4.1 Proactive (silent) refresh
`SmartFhirClient::ensureFreshToken()` runs before every request. If `expires_at - now() < 60s`, the client refreshes synchronously using the stored `refresh_token`. On success, write-back to `SmartTokenStore` updates `access_token`, `expires_at`, `last_refresh_at`. Emits OTel span `openemr.copilot.smart.refresh` with attribute `refresh_event=proactive`.

### 4.2 Reactive (401) retry
On a 401 from the FHIR endpoint, the client attempts refresh **once**, then retries the original request **once**. If the retry succeeds, the call returns normally and the user never sees the bump. Span attribute `refresh_event=reactive_401`.

### 4.3 Refresh failure — user-modal fallback
If refresh fails (HTTP 400/401 from token endpoint, or refresh_token missing/expired), the client:
1. Marks `refresh_failed=1` on the token row.
2. Throws `SmartReauthRequiredException`.
3. The caller (Co-Pilot UI layer) catches and shows a modal: **"Reconnect to <EHR display name> to refresh chart data"** with a button that re-initiates the SMART launch (clearing the failed token row on success).

The modal is the **only** user-visible failure mode. No silent partial-data display — Track 2's FHIR adapter must treat this exception as a hard fault and let the orchestrator decide whether to fall back to the SQL evidence path (governed by `COPILOT_EVIDENCE_SOURCE` from Track 1).

### 4.4 Backoff + retry rules
| Status | Behavior |
|---|---|
| 401 (first time) | Refresh + retry once. |
| 401 (after refresh) | Throw `SmartReauthRequiredException`. |
| 429 | Honor `Retry-After` header. Single retry. If second 429, throw `SmartRateLimitException`. |
| 5xx | Single retry with 500 ms jitter. Then throw `SmartUpstreamException`. |
| Network / timeout | No retry on non-idempotent calls; single retry on GET. Default Guzzle timeout: 10 s connect, 20 s total. |

### 4.5 No PHI in spans
All auth events emit OTel spans under `openemr.copilot.smart.*` with attributes `request_id`, `token_state` (`fresh|refreshed|reauth_required`), `refresh_event`, `fhir_iss`, `http_status`. **Never** `access_token`, `refresh_token`, `code`, `state`, `id_token`, or any `Patient`/`Condition` resource bodies.

---

## 5. Sandbox-First Design

### 5.1 Primary target: SMART Health IT sandbox
- Discovery URL: `https://launch.smarthealthit.org/v/r4/sim/<launch-context>/.well-known/smart-configuration`
- FHIR base: `https://launch.smarthealthit.org/v/r4/fhir`
- No paperwork required. R4. US Core compliant. Free.
- The sandbox is the **only** dev/test target. Track 3 ships when SMART Health IT works end-to-end.

### 5.2 `fake_ehr` config knob
Env: `COPILOT_SMART_FAKE_EHR=1` enables a deployment that auto-launches against the SMART Health IT sandbox without requiring an EHR-side launch. This lets us demo the full Co-Pilot read flow on Railway without an Epic instance. **It is not a mock** — it routes through the real SMART Health IT sandbox; it just bypasses the "user clicks launch in their EHR" step in our staging environment. UI is unchanged; only the launch entry point's source-of-launch differs.

### 5.3 Epic App Orchard — paper track
Engineering does NOT block on Epic registration. Paper track runs in parallel and surfaces in the appendix at the end of this spec. The first time Epic credentials are available, we change one config row in `SmartClientConfig` (allowed `iss` + client_id/secret env vars) and the same code paths handle it. No code change.

### 5.4 Pilot-before-customer-facing rule
Even after SMART Health IT works end-to-end, **no customer-facing release** until at least one external pilot EHR (Epic sandbox or a customer's Epic test environment) has been exercised end-to-end with field-level parity tests passing (per Track 1 / Track 2 DoD). Sandbox parity is a smoke test, not a vendor-parity guarantee.

---

## 6. Telemetry

OTel span namespace: `openemr.copilot.smart.*`. Attribute allowlist (added to the existing Co-Pilot allowlist in `docs/copilot-observability.md`):

| Attribute | Type | Notes |
|---|---|---|
| `openemr.copilot.smart.request_id` | string | UUIDv4 per outbound request. |
| `openemr.copilot.smart.fhir_iss` | string | The FHIR base URL. Not PHI. |
| `openemr.copilot.smart.token_state` | enum | `fresh \| refreshed \| reauth_required` |
| `openemr.copilot.smart.refresh_event` | enum | `proactive \| reactive_401 \| failed` |
| `openemr.copilot.smart.http_status` | int | HTTP status of the FHIR call. |
| `openemr.copilot.smart.resource_type` | string | e.g., `Patient`, `Condition`. NOT the resource id. |
| `openemr.copilot.smart.duration_ms` | int | End-to-end including refresh. |
| `openemr.copilot.smart.error_class` | string | Exception class name (no message). |

**Forbidden attributes** (CI lint check): `access_token`, `refresh_token`, `id_token`, `code`, `state`, `code_verifier`, `client_secret`, any FHIR resource body, any PHI identifier (mrn, ssn, phone, name, dob).

Spans emit at: launch start, callback success, callback failure, every FHIR fetch, every refresh, every reauth-required event.

---

## 7. PHI / Secret Guards

- Tokens encrypted at rest using OpenEMR's existing `CryptoGen` pattern (production) — the same primitive in `src/Common/Crypto/`. In dev/local, follow the W6 audit pattern: a stub key from `.env` allows roundtrip without setup pain. **Production deployments must fail-fast** if `CryptoGen` keys aren't initialized — no plaintext fallback.
- Token values never appear in logs (`Psr\Log\LoggerInterface` calls), spans, exception messages, or user-facing output.
- `state` and `code_verifier` live only in the user's PHP session; expire with the session.
- `client_secret` is loaded from env (`COPILOT_SMART_CLIENT_SECRET_<ISS_SLUG>`) and never logged. Config classes redact it in `__debugInfo()`.
- Discovery cache is cleartext (it's public information by definition) — but it must NOT be cached past `expires_at`, and any cached `token_endpoint` is re-validated against TLS pinning if Epic enables it.
- All outbound HTTP uses TLS 1.2+. Guzzle `verify=true` is non-negotiable; no `verify=false` even for sandbox.

---

## 8. Risks and Rollback

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| R1 | Code review confuses our **outbound client** code with the existing **SMART AS** code in `src/RestControllers/SMART/`. | Medium | Medium | Strict naming convention: outbound code lives ONLY under `src/ClinicalCoPilot/Smart/`. PR description must call out the AS-vs-client distinction. PHPStan custom rule (Track 7) forbids cross-import between the two namespaces. |
| R2 | SMART Health IT sandbox parity ≠ Epic parity. Lossy mappings or edge cases not present in sandbox blow up at first customer site. | High | High | Pilot-before-release rule (§5.4). Field-level parity tests (Track 1 DoD) run against both sandbox and at least one Epic test instance before customer-facing release. |
| R3 | Session ephemerality on Railway: if a worker restart happens between launch redirect and callback, the user's `state` + PKCE verifier are lost; the launch fails. | High | Low (UX bump only, no data loss) | **Documented limitation.** Track 3 functions correctly within a single browser session on a single worker. Redis session store is deferred per locked decision and tracked in `docs/TaskQueue.md`. UI displays a friendly "session expired, please relaunch" message. |
| R4 | EHR returns malformed `id_token` or skips PKCE validation. | Low | High | Strict JWT validation: `iss`, `aud`, `sub`, `exp`, `iat`, signature against EHR's published JWKS. Reject and log if any check fails. PKCE is enforced in our code regardless of EHR support — non-PKCE EHRs are explicitly out of scope. |
| R5 | Token refresh storm: many users reauth at once after a Railway redeploy invalidates session state. | Low | Medium | Token refresh path is per-user; no shared state. DB unique key on `(user_id, fhir_iss)` prevents double-write. Rate-limit token endpoint calls per user (max 4 / minute). |
| R6 | An admin accidentally enables `COPILOT_SMART_FAKE_EHR=1` in production. | Low | Medium | Production env explicitly sets `COPILOT_SMART_FAKE_EHR=0` and a startup assertion fails-fast if `APP_ENV=production` and `COPILOT_SMART_FAKE_EHR=1`. |

### Rollback
Feature flag `COPILOT_FHIR_CLIENT_ENABLED=0` (default) hides the SMART launch UI entry, makes `interface/smart/launch.php` 404, and short-circuits `SmartFhirClient` to throw `SmartDisabledException` if anything calls it. Existing SQL-based evidence path is unaffected because Track 2 (the FHIR adapter that consumes this client) is gated by its own flag. Database migrations are forward-only but additive — turning the flag off does not require a down-migration.

---

## 9. Definition of Done (verbatim from `docs/FHIR_TOMORROW_HANDOFF.md`)

1. Code merged to master, behind off-by-default feature flag
2. Unit + integration + parity tests green; coverage delta ≥ 0
3. Field-level parity tests where the track touches read/write paths (with `KNOWN_FHIR_LOSSY_FIELDS` registry entries for any lossy mapping)
4. Telemetry — Langfuse spans + OTel traces emitting for new code paths
5. Documentation — `ARCHITECTURE.md` + `COVERAGE_MATRIX.md` updated
6. Smoke-tested on Railway with screenshot or video evidence
7. Performance benchmark recorded (p50 + p95 latency before/after) in `docs/copilot-observability.md`
8. Code review (1 approval; 2 for safety-critical files: `VerificationLayer`, `PostVisitChartWriter`, `EvidenceSourceInterface`)
9. Rollback validated by flipping the feature flag off
10. Risk-register entry closed or carried with explicit status

For Track 3 specifically, the safety-critical file count is zero (this code does not touch `VerificationLayer`, `PostVisitChartWriter`, or `EvidenceSourceInterface` directly), so 1 reviewer approval is sufficient, but the reviewer must confirm the AS-vs-client separation (R1) explicitly in the review comment.

---

## 10. Out of Scope (explicit)

- Standalone launch (`launch/patient` scope, no EHR-initiated launch token).
- SMART backend services / `system/*` scopes (no JWT client assertion flow).
- Multi-tenant token segregation (single-tenant v1; one OpenEMR install = one set of registered clients).
- FHIR bundle transactions (`POST /` with `type=transaction`).
- FHIR write paths (per locked decision; v2 only).
- Resources beyond Patient / Condition / AllergyIntolerance / Observation (Track 2 scope).
- Any PHP SMART client library evaluation or import — roll-your-own with Guzzle is locked.
- Redis-backed session store (deferred to separate P1 task).
- R5 support.
- Cross-EHR token portability (each `(user_id, fhir_iss)` pair is independent).

---

## 11. Appendix — Epic App Orchard Paper-Track Checklist

This runs in parallel to engineering. Engineering does NOT wait on it. Owner: TBD (not engineering).

### Form fields to capture during registration
- App name: **OpenEMR Clinical Co-Pilot**
- Vendor: <to be filled by business>
- App type: **Confidential client (with refresh tokens)**
- App audience: **Provider-facing**
- FHIR version: **R4**
- Launch type: **EHR launch** (no standalone launch in v1)

### Scopes requested (must match §2 exactly)
```
launch openid fhirUser
patient/Patient.read
patient/Condition.read
patient/AllergyIntolerance.read
patient/Observation.read
```

### URLs to register
- Redirect URI (production): `https://<production-host>/interface/smart/callback.php`
- Redirect URI (staging): `https://openemr-app-production.up.railway.app/interface/smart/callback.php`
- Launch URL: `https://<production-host>/interface/smart/launch.php` (Epic uses this only if they ever support out-of-EHR-launch UX; v1 doesn't need it but Epic asks)
- Logo URL, terms URL, privacy URL: TBD by business
- Public JWKS URL: not required for v1 (we use `client_secret`, not JWT auth). May be required if Epic forces backend-services-style auth for some scopes — revisit then.

### Redirect URLs to whitelist
Both staging (`openemr-app-production.up.railway.app/interface/smart/callback.php`) and the eventual production host. Epic's whitelist is exact-match including scheme and trailing path.

### Expected approval window
Epic App Orchard publishes 4–8 weeks for production credentials, 1–3 days for sandbox. Engineering does NOT block on this; the SMART Health IT sandbox covers all engineering and parity testing needs until production credentials arrive.

### Items engineering needs from the paper track (and not before)
1. Sandbox `client_id` + `client_secret` for Epic sandbox (to begin parity testing per §5.4).
2. Production `client_id` + `client_secret` (for first customer pilot only).
3. Confirmed list of allowed `iss` values per customer Epic instance.

### Items the paper track does NOT need from engineering
Engineering ships SMART Health IT support standalone. The Epic-specific config row is one env var away.

---

**End of Track 3 spec.**
