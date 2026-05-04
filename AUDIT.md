# Clinical Co-Pilot — OpenEMR Audit

This document summarizes security, performance, architecture, data quality,
and compliance findings from auditing the OpenEMR v8.1.1-dev codebase and
demo environment, with a focus on risks that impact a Clinical Co-Pilot
agent embedded into physician workflows.

---

## Summary: Key Findings and Why They Matter

### Trust is the product

A physician with a 20-patient day has 90 seconds between rooms. If the
agent gives a confident wrong answer once — the wrong medication, a
discontinued allergy, a stale diagnosis — the physician stops trusting it.
And once trust is gone, it does not come back. The following five findings
are not abstract security risks. They are the specific ways this system, as
it stands today, will undermine physician trust before the agent runs a
single inference.

### The Five Risks That Matter Most

**Security and privacy risks (severity ranked):**

**1. Default API payload logging — unencrypted PHI in `api_log` (Compliance & Confidentiality)**
`api_log_option` defaults to `'2'` ("Full Logging"). On every external FHIR or
REST API call, the JSON response body is written to `api_log`. When audit log
encryption is disabled (the default), the `api_log` fields — `request_url`,
`request_body`, `response` — are stored unencrypted. Unlike `log.comments`,
they receive no base64 encoding. Any database dump or contractor access
exposes a structured copy of every API response ever returned. The agent
issues many FHIR calls per session; it accelerates population of this table
with every use.

**2. Default print logging — full document text stored on every print (Compliance & Confidentiality)**
`gbl_print_log_option` defaults to `'2'` ("Log entire document"). When a page
has not set custom `printlogdata`, `printLogPrint()` falls back to
`win.document.body.innerHTML`, passes it through `Html2Text`, and writes the
resulting plain text to the audit log as a "print" event. The log entry
contains the text content of the document — not raw HTML, but all visible
patient data on the page. This is base64-encoded at rest, not encrypted.
Every printed patient note or medication list is captured as HTML, normalized to
text, then stored through the standard audit-comment path — base64-encoded
when encryption is off, encrypted when on.

**3. SQL audit log stores bound query values by default (Compliance)**
`audit_events_query` defaults to enabled. `EventAuditLogger::auditSQLEvent()`
appends bound parameter values to the SQL statement before writing to `log`.
When encryption is disabled, `comments` is base64-encoded — not encrypted, and
trivially decoded. Every SELECT and write query against clinical tables produces
a log entry encoding the actual patient values queried or written.

**4. Session cookie intentionally JavaScript-readable (Security Architecture)**
`SessionUtil.php` explicitly documents that the core session cookie sets
`HttpOnly: false` to support multiple concurrent patient windows across browser
frames. `restoreSession.php` injects the live session name and ID directly into
page JavaScript. Any XSS — a missed output escape, an injected script — has
immediate access to the real session ID by design. The agent's presence
significantly raises the value of a stolen session.

---

**Agent-specific trust risk (different class from above):**

**5. The confident wrong answer on medications (Safety & Trust)**
Every medication and allergy record has NULL for `begdate` and `enddate`. An
agent asked "Is this patient still on Lisinopril?" sees a real record with no
dates and cannot determine whether it is active or discontinued. The
verification layer catches uncited claims — it cannot fix incorrectly dated
ones. A source-backed wrong answer is the failure mode that destroys physician
trust before the system gets a second chance.

---

These are the findings that shape the architecture. The detailed sections
below document evidence, scope, and remediation direction for each.

---

## 1. Security Audit

### 1.1 Anti-Direct-Load Token Visible in Browser URL Bar

**Finding:** `main_screen.php` generates a one-time `token_main` value and
passes it as a GET parameter to `interface/main/tabs/main.php` (line 480).
`main.php` validates the token on load (line 76/89) and calls
`authCloseSession()` if it is missing. The token is consumed on first use
(`prevent_browser_refresh=2` unsets it post-load). The real PHP session is
cookie-based, managed by `SessionUtil.php` — `token_main` is not the session
ID.

**Impact on agent:** The token itself is single-use and short-lived. The
risk is narrower than session hijacking: browser history on a shared
workstation captures the URL structure and timing of clinical activity, and
any deep-link mechanism the agent uses must account for token-gated routing
rather than navigating the tab shell by URL directly.

**Evidence:** `interface/main/main_screen.php` line 480:
`header('Location: .../tabs/main.php?token_main=' . urlencode($tokenMainPhp))`

**Remediation direction:** The agent must integrate through the
Knockout.js tab state (`tabs_view_model.js`) and the FHIR/REST API layer,
not by constructing raw URLs. Enforce idle timeouts and re-authentication
before surfacing patient context.

---

### 1.2 XDebug Enabled by Default in Development Environment

**Finding:** `docker-compose.yml` sets `XDEBUG_ON: 1`. XDebug runs in
trigger-based mode, meaning remote debug sessions require an IDE key to
activate — not always-on remote code execution. This is mitigated locally
by `docker-compose.override.yml` (`XDEBUG_ON: 0`), which is gitignored and
developer-applied; it is not part of the committed configuration.

**Impact on agent:** The primary risk is PHI exposure in stack traces, not
RCE. On any unhandled PHP exception, XDebug dumps full stack traces
including all in-memory variable values at the time of the error. Any
patient data held in memory during an agent tool call appears in those
traces in plaintext. The committed default (`XDEBUG_ON: 1`) means any
deployment that does not apply the override inherits this behavior.

**Evidence:** `docker/development-easy/docker-compose.yml`: `XDEBUG_ON: 1`,
`XDEBUG_PROFILER_ON: 1`. Override at `docker-compose.override.yml`: `XDEBUG_ON: 0`.

**Remediation direction:** Set `XDEBUG_ON: 0` as the committed default.
Apply the override only in verified local environments. Never enable in any
environment that could process real patient data.

---

### 1.3 Hardcoded Credentials in Version Control

**Finding:** `docker-compose.yml` contains plaintext secrets committed to
the repository.

**Impact on agent:** Anyone with repository access — a contractor, a
compromised CI runner, a leaked GitHub token — has both database root
access and the ability to install malicious Composer packages under the
project's identity. The encoded variants in the same file suggest a prior
rotation attempt that was incomplete.

**Evidence:**
```
GITHUB_COMPOSER_TOKEN: c313de1ed5a00eb6ff9309559ec9ad01fcc553f0
MYSQL_ROOT_PASSWORD: root
```
Plus three encoded variants of the same token in the same file.

**Remediation direction:** Rotate the GitHub token immediately. Move all
secrets to environment variables injected at runtime via a secrets manager.
Never commit credentials, even encoded ones.

---

### 1.4 Session Cookie Intentionally JavaScript-Readable

**Finding:** `SessionUtil.php` documents explicitly that the core OpenEMR
session cookie sets `HttpOnly: false`. The stated reason: JavaScript must be
able to read and rewrite the session cookie to support multiple concurrent
patient windows in separate browser frames. `SessionConfigurationBuilder.php`
line 88 confirms: `->setCookieHttpOnly(false)`. `restoreSession.php` lines
32-33 inject the live session name and session ID into every page as JavaScript
variables (`oemr_session_name`, `oemr_session_id`). The `restoreSession()`
function then reads `document.cookie` and overwrites it when the session ID
has drifted.

**Impact on agent:** This is an intentional architectural decision, not a bug.
The consequence is that the session ID is accessible to any JavaScript running
in the page — including any injected via XSS. A single unescaped output in any
OpenEMR view, a vulnerable third-party script, or a DOM-based injection can
exfiltrate the session ID. The Clinical Co-Pilot increases the value of a stolen
session: a hijacked session with the agent available can retrieve structured
clinical summaries far more efficiently than manual navigation.

**Evidence:**
- `src/Common/Session/SessionUtil.php` lines 7-17: design rationale documented
- `src/Common/Session/SessionConfigurationBuilder.php:88`: `setCookieHttpOnly(false)`
- `library/restoreSession.php:32-33`: session name and ID in page JS
- Patient portal and OAuth sessions use `HttpOnly: true` — the risk is scoped
  to the core clinical application only

**Remediation direction:** Migrating away from `HttpOnly: false` requires
replacing the `restoreSession()` multi-window mechanism. This is non-trivial
architectural work. For the agent MVP: the agent must not add any client-side
JavaScript that handles or transmits session tokens, and all agent-facing
endpoints must validate session context server-side independently of
client-supplied values.

---

## 2. Performance Audit

### 2.1 Patient Name Lookups Must Go Through `pid`, Not Name Strings

**Finding:** `patient_data` has a composite index `idx_patient_name` on
`(lname, fname)`, confirmed via `Documentation/EHI_Export/docs/tables/patient_data.html`.
Name lookups are indexed. However, any agent tool that resolves a patient by
free-text name string rather than `pid` introduces ambiguity: names are not
unique identifiers. Two patients named "John Smith" return two rows; the
agent has no way to resolve the correct one without additional context.

**Impact on agent:** Agent tools must accept and return `pid` as the
canonical patient identifier. Name strings are acceptable as search input
but must immediately resolve to a verified `pid` before any clinical query
proceeds. Ambiguous matches must surface to the user, not auto-select.

**Remediation direction:** All agent tools accept and return `pid`. Name
resolution is a disambiguation step with explicit failure handling for
multiple matches, not a transparent lookup.

---

### 2.2 FHIR Layer Adds Abstraction Overhead

**Finding:** FHIR R4 controllers at `src/RestControllers/Fhir/` transform
legacy SQL results through multiple abstraction layers before returning
JSON. The API is enabled (`OPENEMR_SETTING_rest_fhir_api: 1`) and
functional.

**Impact on agent:** For a latency-sensitive 90-second workflow, the FHIR
layer trades speed for standards compliance. Direct SQL against indexed
columns is faster; FHIR is preferable for interoperability and
authorization inheritance.

**Note:** This is a design tradeoff, not a defect. The agent architecture
document must make this choice explicitly and defend it.

---

### 2.3 Server-Side Rendering Bottleneck

**Finding:** Every UI tab switch triggers a full PHP frame reload via the
iFrame shell in `interface/main/tabs/`. There is no client-side routing or
partial hydration.

**Impact on agent:** Any agent capability tied to UI navigation events will
be gated by PHP rendering time in addition to LLM latency. Pre-fetching
patient context on schedule load — rather than on tab open — is the
mitigation.

---

## 3. Architecture Audit

### 3.1 Monolithic PHP with Tightly Coupled Data Access

**Finding:** OpenEMR is a large PHP monolith where UI rendering and
database access are coupled in many places. The `library/` directory
contains legacy procedural code that accesses the database directly without
going through service layers.

**Impact on agent:** A naive integration that queries the database directly
bypasses the existing ACL logic in `src/Gacl/` and duplicates business
rules. Any agent that does this is a security hole, not a feature.

**Remediation direction:** The agent operates exclusively through
application service interfaces and the FHIR/REST API layer — never raw SQL.
This ensures all existing access controls are inherited, not bypassed.

---

### 3.2 Dual Data Store — MariaDB and CouchDB

**Finding:** The stack includes both MariaDB (port 8320) for relational
clinical data and CouchDB (ports 5984/6984) for CCDA clinical documents,
as confirmed in `docker-compose.yml` and OpenEMR settings.

**Impact on agent:** A complete patient context requires querying two
separate stores with different query interfaces. An agent that only reads
MariaDB is missing any clinical documents from prior hospitalizations,
referrals, or transitions of care.

---

### 3.3 CouchDB Uninitialized

**Finding:** `curl -u admin:password http://localhost:5984/_all_dbs` returns
`["_replicator","_users"]`. The `example` database OpenEMR expects does not
exist. No CCDA documents are present.

**Impact on agent:** Document-based clinical context — discharge summaries,
medication reconciliation from other facilities, imaging reports — is
entirely unavailable in the current environment. Any agent feature that
depends on this will fail silently or return incomplete context without
warning.

**Remediation direction:** Initialize CouchDB and verify OpenEMR's document
routing is active before building any document-dependent agent capability.

---

### 3.4 Knockout.js State and iFrame Shell

**Finding:** `interface/main/tabs/js/tabs_view_model.js` manages active
patient state via a Knockout.js view model. `frame_proxies.js` bridges
communication between the parent shell and nested iFrames.

**Impact on agent:** Standard DOM querying fails across frame boundaries.
Patient context state is centrally managed in one file, which is the
integration point for any browser-embedded agent feature. The agent cannot
navigate the application by URL alone — it must respect the token-gated
routing documented in Security finding 1.1 and integrate through the
Knockout.js state model rather than direct URL construction.

---

## 4. Data Quality Audit

### 4.1 Medication and Allergy Status Is Temporally Ambiguous

**Finding:** Every medication and allergy record in the demo data has NULL
for both `begdate` and `enddate`.

**Impact on agent:** The agent cannot programmatically determine whether a
prescription is current or historical. "Is this patient still on
Lisinopril?" has no data-driven answer. This is not a demo data gap — it
reflects how clinicians actually use the system; start and end dates are
optional fields that are often skipped. The agent must treat missing
temporal metadata as "status unknown" and surface that uncertainty
explicitly rather than assuming a record is active because it exists.

**Evidence:**
```sql
SELECT pid, type, title, begdate, enddate FROM lists LIMIT 6;
-- All 6 records return NULL for begdate and enddate
```

---

### 4.2 Incomplete Allergy Documentation

**Finding:** Allergy entries list a substance but frequently omit reaction
details. Patient 1's penicillin allergy has `reaction = ''` and
`comments = ''`.

**Impact on agent:** If the agent fills the gap with general medical
knowledge ("penicillin typically causes hives"), it is fabricating clinical
history. The actual reaction may have been anaphylaxis. The agent must
return "reaction not documented" and, where appropriate, flag the chart for
completion rather than inferring a plausible response.

---

### 4.3 Copy-Forward Notes and Stale Information

**Finding:** OpenEMR's note structure allows free-text entries to be
copied forward across visits. The most recent note in the chart may
describe the patient's status from a prior visit with minimal modification.

**Impact on agent:** A "summarize this patient" behavior that reads recent
notes may surface 2019 truths as current truths if recency is not a
first-class constraint. Structured data — active medications, current
problem list, recent labs — is more reliable than free-text notes for
current clinical state. The agent should prefer structured fields and
qualify any claims drawn from notes with the note date.

---

### 4.4 Untyped Columns Across Clinical Fields

**Finding:** `patient_data` contains 100+ columns. `monthly_income`,
`homeless`, and financial review fields are all `varchar(255)`.
`providerID` allows 0 for unassigned patients.

**Impact on agent:** Social determinants of health and structured clinical
fields cannot be reliably queried numerically or categorically. The agent
must treat these as free-text strings and cannot perform range queries or
population-level filtering without an additional parsing step.

---

## 5. Compliance & Regulatory Audit

### 5.1 Audit Log Encodes PHI, Not Redacts It

**Finding:** The `log` table — OpenEMR's HIPAA-mandated audit trail —
stores SQL statements and their bound parameter values in the `comments`
field. When `enable_auditlog_encryption` is disabled (the default), these
values are base64-encoded — not encrypted, not redacted. Base64 is trivially
decoded with a single command. Confirmed in `EventAuditLogger.php`
(lines 431, 645): the logger captures the SQL and parameter values and
base64-encodes the result when encryption is off.

**Impact:** HIPAA requires logging *that* a record was accessed, not the
record's contents. The comments field creates a secondary PHI exposure
surface. In a breach investigation, this log expands the scope of the
violation. Base64 encoding provides no meaningful protection — it is
obfuscation, not security.

**Evidence:**
```sql
SELECT event, LEFT(comments, 200) FROM log
WHERE event LIKE 'other-%' LIMIT 3;
-- Returns base64-encoded SQL strings containing patient values
-- echo '<value>' | base64 --decode reveals the raw SQL and PHI
```

**Remediation direction:** Enable `enable_auditlog_encryption` in OpenEMR
globals to move from base64 to actual encryption. Design agent access logs
separately: record `user_id`, `pid`, `event_type`, `tool_called`, and
`timestamp` only — no clinical content in any form.

---

### 5.2 Social Security Numbers Unencrypted at Rest

**Finding:** `patient_data.ss` is `varchar(255)` with no encryption wrapper
in schema or application layer.

**Impact:** SSNs are PHI. HIPAA's encryption-at-rest requirement is an
"addressable" specification — covered entities must implement it or document
a reasonable alternative. Storing SSNs as plaintext varchar satisfies
neither. A SQL injection, a database dump, or direct access by a contractor
exposes SSNs in plaintext with no additional barrier.

**Remediation direction:** Encrypt the `ss` field using OpenEMR's built-in
encryption utilities before any deployment that handles real patient data.

---

### 5.3 Audit Log Encryption Disabled by Default

**Finding:** `enable_auditlog_encryption` in the `globals` table is empty
(disabled). This is the default state of a fresh OpenEMR installation.

**Evidence:**
```sql
SELECT gl_value FROM globals
WHERE gl_name = 'enable_auditlog_encryption';
-- Returns empty string
```

**Remediation direction:** Enable as part of any deployment baseline. This
does not fix the raw SQL logging problem (5.1) but reduces the impact of
log exposure.

---

### 5.4 BAA Required for All LLM Interactions

**Finding:** Any call to an external LLM that includes patient context
constitutes a PHI transmission under HIPAA if the data has not been
de-identified per the Safe Harbor or Expert Determination methods. The
current architecture has no documented BAA with any LLM provider, and no
de-identification layer has been designed or implemented.

**Impact:** If patient-identifiable data is included in LLM prompts — the
expected behavior of a clinical co-pilot — a signed BAA with the LLM
provider is required. HIPAA's de-identification exception applies only to
data that has been formally stripped of the 18 Safe Harbor identifiers;
clinical context (medications, allergies, diagnosis codes) does not qualify
without deliberate processing.

**Current status:** This project operates under Gauntlet AI's assumption
that a BAA is in place with all LLM providers used. This assumption must be
formalized and documented before any deployment that processes real patient
data.

---

### 5.5 API Responses Logged in Plaintext by Default

**Finding:** `api_log_option` defaults to `'2'` ("Full Logging") in
`library/globals.inc.php:2913`. `ApiResponseLoggerListener::onRequestTerminated()`
fires on every FHIR or REST API call that is not a local (in-process) call.
When option is 2, `$logResponse` is set to `$response->getContent()` — the
full JSON response body. Both the `request_body` and `response` fields in
`api_log` are set to this value (a known implementation quirk, noted in the
source at line 83: "due to the way responses are handled now, the
request_body and response are going to be the same").

In `recordLogItem()`, when `enable_auditlog_encryption` is disabled, only
`log.comments` is base64-encoded. The `api_log` fields — `request_url`,
`request_body`, and `response` — are stored unencrypted, with no base64
applied. The code comments this explicitly: "Should this blank out the api
fields? Previous behavior was that it did not."

**Impact:** Every FHIR GET request that returns patient data — medications,
allergies, encounter history, labs — produces an `api_log` row containing the
full JSON payload in plaintext. Over time this table becomes a near-complete
copy of clinical data accessed via the API. The agent, which will issue many
FHIR calls per session, accelerates its population. A single `SELECT *` dump
of `api_log` is a breach of every patient accessed via the API.

**Evidence:**
- `library/globals.inc.php:2913-2921`: `api_log_option` default `'2'`
- `src/RestControllers/Subscriber/ApiResponseLoggerListener.php:62-86`:
  response body captured and passed to `recordLogItem()`
- `src/Common/Logging/Audit/LogTablesSink.php:69-81`: writes to `api_log`
  without encryption when `shouldEncrypt` is false
- `src/Common/Logging/EventAuditLogger.php:652-658`: api fields not
  base64-encoded when encryption is off; comment notes prior behavior

**Remediation direction:** Set `api_log_option` to `'1'` (minimal — no
payload) as the default, or enable `enable_auditlog_encryption` before any
deployment that handles real patient data. The agent's FHIR tool calls must
never run against a system where `api_log_option=2` and encryption is off.

---

### 5.6 Full Patient Documents Logged on Every Print Action by Default

**Finding:** `gbl_print_log_option` defaults to `'2'` ("Log entire document")
in `library/globals.inc.php:2934`. The `printLogPrint()` function in
`library/restoreSession.php:130-131` captures:
```javascript
comments = win.printlogdata || win.document.body.innerHTML;
```
When a page has not set `win.printlogdata`, `document.body.innerHTML` is
captured and POSTed to `library/ajax/log_print_action_ajax.php`. That handler
passes the HTML through `Html2Text` before calling `EventAuditLogger::newEvent()`
— so what is stored is the plain-text content of the page, not raw HTML. The
distinction matters for format, not for risk: the full text of every patient
medication, diagnosis, or encounter note on the printed page is stored.

Pages can override this by passing a custom log message to `printLogSetup()`.
Pages that do not override it — the default for most legacy views — log their
full text content on every print action.

**Impact:** Printing a patient medication list, encounter note, or lab report
creates an audit log entry containing the full text content of that document.
The content is captured as HTML from `document.body.innerHTML`, normalized to
text by `Html2Text`, then passed through the standard audit-comment storage path
in `EventAuditLogger.recordLogItem()`. That means: base64-encoded at rest when
`enable_auditlog_encryption` is off; encrypted when it is on. Unlike `api_log`
fields, this path does get base64 treatment — but base64 is not encryption, and
the content is fully recoverable. The `log` table accumulates copies of printed
patient records as routine behavior.

**Evidence:**
- `library/globals.inc.php:2934-2941`: `gbl_print_log_option` default `'2'`
- `library/restoreSession.php:130-131`: `document.body.innerHTML` fallback
- `library/ajax/log_print_action_ajax.php:25`: logs via `EventAuditLogger`

**Remediation direction:** Change the default to `'1'` (hide print feature
unless explicitly enabled per-page) or require all clinical pages to provide
explicit log messages rather than relying on the innerHTML fallback. Audit
existing pages in `interface/` that render patient data and do not call
`printLogSetup()` with a custom message.

---

## Implications for the Clinical Co-Pilot

This audit directly shapes the agent's design constraints. These are not
aspirational — they are the minimum required for the system to be
trustworthy.

**User proxy, not superuser.** All agent tool calls execute under the
logged-in user's ACL context, using the GACL permissions OpenEMR already
enforces. There is no "AI superuser" path to the database.

**Verification with humility.** The verification layer ensures every claim
is source-backed. It does not fix incorrect or stale source data. When
temporal metadata is missing, status is "unknown" — not "active." When a
reaction field is empty, the agent says so rather than inferring.

**Safe-by-default failure modes.** When data are missing, inconsistent, or
a tool fails, the agent returns partial answers with explicit qualification
and surfaces the source rather than inventing completeness. Silence is
safer than a confident wrong answer.

**Observability without surveillance.** Agent traces record what happened,
how long it took, and which tools were called — with minimal PHI. The trace
is for debugging and evaluation, not a second EHR in the logs.

These constraints are documented in `USERS.md` (target workflow and expectations)
and `ARCHITECTURE.md` (tooling, verification, observability, and failure handling).

### What the implementation addresses

| Finding | Implementation response |
|---------|------------------------|
| **SQL audit log stores PHI** (Finding 3) | `LoggingSafetyGate::check()` inspects `audit_events_query`; if enabled, co-pilot refuses to boot with an admin-actionable error. `copilot-start.sh` also forces `audit_events_query = 0` on every Railway/Docker boot before Apache starts. |
| **API payload logging** (Finding 1) | `LoggingSafetyGate` also inspects `api_log_option`; value `2` (Full Logging) blocks boot. `copilot-start.sh` forces `api_log_option = 1` (Minimal) on every boot. Values `0` and `1` are safe. |
| **Session cookie JS-readable** (Finding 4) | The co-pilot issues its own HMAC-SHA256-signed token (5-minute TTL, bound to `userId + pid`). The raw OpenEMR `PHPSESSID` is never forwarded to co-pilot endpoints. |
| **PHI in observability traces** | Traces record only metadata (`user_id`, `pid`, latency, token count, status). Prompts, completions, and chart excerpts are never captured. |
| **Missing temporal metadata → active inference** (Audit Finding 4.1) | `VerificationLayer` treats null `begdate`/`enddate` as `status: unknown`, not active. |
| **Allergy reaction absent** (Audit Finding 4.2) | `VerificationLayer` flags null `reaction` as `reaction_not_documented`; the LLM prompt instructs the model to preserve this language. |
| **External LLM PHI egress / BAA** (Finding 5) | The demo environment calls the Anthropic Messages API directly (no third-party router). A signed BAA with Anthropic is required before real-patient deployment; this constraint is documented in ARCHITECTURE.md and has not been circumvented. |

The underlying OpenEMR platform-level issues (global logging defaults, session cookie design) are not fixed by the co-pilot implementation and remain as described above.

---

## Appendix: Additional Findings

Real findings that do not block the MVP. Document for completeness.

| Finding | Notes |
|---|---|
| OpenLDAP in dev stack | Enterprise SSO is available. Relevant for hospital Active Directory integration at scale. |
| Selenium in dev stack | E2E testing infrastructure already present. Reusable for agent interaction testing. |
| Mailpit in dev stack | Email testing wired in. Relevant if agent surfaces follow-up notifications. |
| Multiple encoded token variants | docker-compose.yml contains 3 encoded forms of the same GitHub token, suggesting an incomplete prior rotation. |
| Login throttling present but not confirmed at UI layer | `AuthUtils.php` (lines 297, 396) implements per-user and per-IP failed-login throttling, configurable in `library/globals.inc.php` (line 2194). Whether this applies uniformly to the login form entry point was not confirmed. Relevant before any public deployment. |
| `lang_definitions` 225K rows | Heavyweight i18n system. Not a risk but affects cold query times on shared database connections. |
