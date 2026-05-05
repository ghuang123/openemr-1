# Clinical Co-Pilot — Compliance Posture

**Version:** 0.1 (draft)
**Date:** 2026-04-30
**Status:** Research-only build; preparing for acquisition-track diligence
**Scope:** This memo describes the HIPAA-aware posture of the Clinical Co-Pilot
MVP. It is not a legal document. It is a structural description of where PHI
can and cannot flow, and what would have to be true to handle real PHI.

---

## 1. Regulatory Position

The current build is **research-only**:

- No real Protected Health Information (PHI) is handled.
- All demo data is synthetic personas (Arthur, Brenda, Edward, Dorothy, etc.).
- The team is **not** acting as a HIPAA covered entity or business associate
  in this phase.
- We are building toward acquisition-readiness, which is why the architecture
  is HIPAA-shaped today even though regulation does not yet attach.

This is a deliberate posture: it is cheaper and safer to build in the
constraints from day one than to retrofit them after a covered-entity
customer arrives.

---

## 2. Trust Boundaries (recap)

```
┌──────────────────────────┐   ┌────────────────────────────────┐   ┌──────────────────┐
│ Browser                  │   │ OpenEMR trust boundary          │   │ Model zone       │
│ (physician's machine)    │   │ (server-side, single network)   │   │ (LLM provider)   │
│                          │   │                                 │   │                  │
│ - Active chart pid       │──▶│ - Session validation            │──▶│ - Receives        │
│ - HMAC co-pilot token    │   │ - EvidenceAssembler (SQL)        │   │   verified bundle │
│ - Briefing render        │   │ - VerificationLayer (5 rules)   │   │   + system prompt │
│                          │◀──│ - BriefingCache                 │◀──│ - Returns prose   │
│                          │   │ - PostGenerationValidator (15)  │   │                  │
│                          │   │ - LoggingSafetyGate             │   │                  │
│                          │   │ - Observability (OTel) ──────────────────────┐
└──────────────────────────┘   └─────────────────────────────────┘             │
                                                                                │
                                ┌─────────────────────────────────┐             │
                                │ Langfuse Cloud (synthetic data) │◀────────────┘
                                │ - or Cloud HIPAA tier under BAA │
                                │ - or self-host (compose ready)  │
                                │ - Receives metadata-only spans  │
                                └─────────────────────────────────┘
```

**Today's posture:** synthetic-data demo emits traces to Langfuse Cloud
(`cloud.langfuse.com`). Because no PHI is involved, Cloud is the simplest
correct choice — no BAA needed, no ops burden, immediate UI access. The
self-host compose file (`docker/development-easy/docker-compose.langfuse.yml`)
remains in the repo as a documented alternative for environments that
cannot use Cloud.

**Production-PHI posture (post-BAA):** switch
`LANGFUSE_HOST` to `https://hipaa.cloud.langfuse.com` and execute a BAA
under Langfuse's Pro or Enterprise plan. Architecture, code, and trace
contract do not change.

**Invariant 1.** Raw OpenEMR session (`PHPSESSID`) never leaves the OpenEMR
boundary. The browser uses an HMAC co-pilot token with 5-minute TTL, bound
to `(user_id, pid)`.

**Invariant 2.** The model zone receives a **patient-neutral** evidence
bundle (no name, DOB, MRN, address, phone). The bundle keeps `pid` only
inside the OpenEMR boundary.

**Invariant 3.** Langfuse receives **metadata-only** spans. Whitelisted
attributes only. Free text from notes, prompts, completions, and SQL bodies
**must never** appear as a span attribute. This is enforced by code review
discipline today; a typed attribute whitelist is a near-term hardening item.

---

## 3. PHI Flow Decision Table

| Surface | Can it hold PHI today? | Why / Why not |
|---|---|---|
| OpenEMR DB | Yes (synthetic only in current build) | System of record |
| OpenEMR app server logs | No | `LoggingSafetyGate` blocks boot if `audit_events_query=1` or `api_log_option=2` |
| LLM request body to Anthropic Messages API | Yes (synthetic only) | Bundle is patient-neutral; clinical facts only |
| Anthropic-side request/response logs | Out of our control | Treated as third-party; signed BAA with Anthropic required for real PHI |
| Langfuse Postgres / Clickhouse | **No** | Trace contract is metadata-only; no payload capture |
| Browser memory | Yes (active chart only) | Token + bundle + briefing while panel is open |
| Backups (DB, Langfuse) | Operator-defined | Volumes encrypted at rest is operator's responsibility |
| CI artifacts | No | Eval runs use synthetic personas only |

### New tables introduced in this feature branch

| Data store | Contents | PHI? | Where it lives | Encryption |
|---|---|---|---|---|
| `copilot_session` | Session metadata (pid, user_id, timestamps, status) | Indirect (links to PHI but no clinical content) | Local OpenEMR DB | None (metadata only) |
| `copilot_transcript_event` | **Raw voice transcript of doctor-patient dialogue** | **YES — clinical content. HIGHEST NEW PHI RISK SURFACE introduced this session.** | Local OpenEMR DB | None today; **requires BAA before any real-data deployment** |
| `copilot_proposal_review` | Doctor accept/edit/reject decisions per AI proposal, including the doctor's edited values | Yes — chart-content adjacent | Local OpenEMR DB | None today |
| `copilot_chart_audit` | Encrypted before/after values for every chart write, plus user_id, timestamp, trace_id | Yes — but stored encrypted | Local OpenEMR DB | **AES-256 via CryptoGen** |

---

## 4. Three Postures, Mapped to Data Sensitivity

The right posture depends on what data flows. Match the posture to the
data, not blanket policy.

| Posture | When to use | HIPAA risk | Eng | Ops | Decision |
|---|---|---|---|---|---|
| **Langfuse Cloud (regular)** | Synthetic / de-identified data only | None for synthetic | Lowest | Lowest | ✅ **Today's demo** |
| **Langfuse Cloud HIPAA tier** (`hipaa.cloud.langfuse.com`) | Real PHI, BAA in place | Low under BAA | Lowest | Lowest | ✅ **Production with covered-entity customer** |
| **Self-hosted Langfuse** (compose in repo) | Air-gapped or no-cloud-allowed environments | Low (operator-controlled) | Low | Med-High | ✅ **Documented alternative** |
| Langfuse Cloud + content masking | Never | High | Med | Low | ❌ Reject |
| No observability | Last-resort fallback only | Lowest | None | None | ⚠️ Reduces operability |

The team confirms Langfuse Cloud offers a HIPAA-eligible tier, and
Railway signs BAAs at Enterprise tier ($1k/mo minimum). Today's demo
runs on synthetic personas, so the regular Cloud tier is the simplest
correct choice — no PHI flows, no BAA needed. The architecture supports
switching between all three Langfuse postures via environment variables
only; no code change is required.

---

## 5. What "Metadata-Only" Means Concretely

**Allowed span attributes (whitelist):**

```
user_id           : int
pid               : int
request_type      : string  (briefing|clarify|session)
endpoint          : string
latency_ms        : int
verifier_status   : string  (supported|supported_with_uncertainty|partial|cannot_answer)
flag_count        : int
violation_kinds   : list<string>  (enum names only)
prompt_version    : string
input_tokens      : int
output_tokens     : int
model_id          : string
http_status       : int
status            : string  (ok|partial|denied|error)
```

**Forbidden under any circumstance:**
- Free text from notes, problems, allergies, medications
- Patient name, DOB, MRN, address, phone, email, SSN
- Raw prompts, raw completions
- SQL query bodies
- LLM request/response payload bodies
- Browser session identifiers

**Risk of drift:** today, the trace contract is enforced by reviewer
discipline. Hardening this to a typed attribute whitelist (so a typo or a
leaky `setAttribute` call fails the build) is a near-term roadmap item.

---

## 6. What Has To Be True Before Real PHI Is Allowed

| Precondition | Owner | Status |
|---|---|---|
| Signed BAA with hosting provider (Railway Enterprise or alternative) | Compliance lead | Not signed |
| Signed BAA with Langfuse (HIPAA tier) | Compliance lead | Not signed |
| Signed BAA with model provider (Anthropic) | Compliance lead | Not signed |
| Typed attribute whitelist enforced in code | Eng | Not implemented |
| Backups encrypted at rest, restore-tested | Ops | Not configured |
| Incident response policy ratified (see `INCIDENT_RESPONSE.md`) | Compliance lead | Drafted |
| Annual HIPAA training for everyone with access | Compliance lead | Not required yet |
| 7-year retention of audit logs and post-mortems | Ops | Not provisioned |
| Production access provisioning + revocation procedures | Ops | Not provisioned |
| Periodic penetration testing | Ops | Not scheduled |

Until **all** of these are true, **no real PHI is permitted in any
environment**, including dev. The architecture's value is that all of them
are additive — none requires a redesign.

---

## 7. Acquisition Diligence — Pre-Answers

| Question we expect | Answer |
|---|---|
| Has any PHI ever been stored or processed? | No. All demo data synthetic. |
| Where can PHI flow once enabled? | Three boundaries: OpenEMR DB, model provider, observability backend. Documented above. |
| What prevents PHI from leaking to traces? | Whitelist-only attribute contract; LoggingSafetyGate boots safely; bundle is patient-neutral by construction. |
| What is the path to BAA-governed posture? | Section 6. All preconditions are additive. |
| What happens on incident? | See `INCIDENT_RESPONSE.md`. |
| What is the minimum customer environment? | Railway Enterprise + Langfuse HIPAA tier + signed Anthropic BAA. Documented. |
| What is the data residency story? | Today: Langfuse Cloud (EU region, `cloud.langfuse.com`) for traces; Railway us-east for app. Configurable via Langfuse region (US/EU/HIPAA), Railway region, or self-host. |
| What is the data retention policy? | Briefing cache: 1 hour TTL. Trace data: configurable, defaults to 30 days for research. Audit logs: 7 years pre-prod. |

---

## 8. Revisit Triggers

This memo must be revisited when any of the following occurs:

- BAAs signed with any of: Railway, Langfuse, Anthropic
- A covered-entity customer signs a pilot agreement
- Verifier or post-validator is changed in a way that affects what reaches
  the model
- Observability surface expands beyond the whitelist in §5
- Any external audit (SOC 2, HITRUST) is undertaken
- Acquisition diligence begins formally
- Any new DB table or service that stores clinical conversation content or chart-write audit data is added — reassess PHI flow table and encryption posture

---

## 9. Open Questions

1. Does Railway Enterprise BAA cover the Postgres/Clickhouse volumes used
   by self-hosted Langfuse, or do we need a separate hosting BAA?
2. The production path now calls Anthropic directly, so a single Anthropic
   BAA is sufficient for the model layer. Does any future stretch path
   (e.g. a fall-back to a second provider) require renegotiating that
   chain?
3. What is the minimum staffing level for incident response in a
   post-acquisition scenario?
4. Will the typed attribute whitelist be enforced via PHPStan custom rule
   or via a wrapper around the OTel tracer?
