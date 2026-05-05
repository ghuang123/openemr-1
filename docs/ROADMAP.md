# Clinical Co-Pilot — Roadmap from Research Prototype to Acquisition-Ready

**Version:** 0.1
**Date:** 2026-04-30
**Audience:** Stage 4 reviewers and acquisition-track diligence
**Purpose:** describe what the system is today (research prototype on
synthetic data), what it would take to be sellable to an EMR vendor, and
what we deliberately are not building.

This is not an engineering backlog. It is a productization map: every
item below is something a buyer would expect to see addressed before
acquisition. Where we already have the architectural shape but need
operational completion, we say so. Where the gap is real, we name it.

---

## 1. Where we are today

The Clinical Co-Pilot is a research prototype:

- Single-tenant OpenEMR fork, deployed to one Railway environment
- Synthetic patient personas only — no real PHI has ever been processed
- Observability: Langfuse Cloud (regular tier, `cloud.langfuse.com`) for
  the synthetic-data demo; self-host compose ready in repo as a
  documented alternative for environments that cannot use Cloud
- LLM access via the Anthropic Messages API directly (default model
  `claude-sonnet-4-6`) — API-key authenticated, no PHI sent in current
  build, no third-party LLM router in the path
- Architecture is HIPAA-shaped (whitelist trace contract, patient-neutral
  bundle, HMAC tokens, LoggingSafetyGate, deterministic verification +
  validation) but **no BAAs are signed** with any vendor
- All clinical-safety machinery (verifier, validator, two question
  pipelines, deterministic fallback) is built and tested

This is the right state for a research demonstration. It is not the
right state to deploy against a covered entity, and that is by design.

---

## 2. The acquisition-readiness gap

Each subsection describes what changes when we move from research
prototype to a system a buyer would acquire and deploy.

### 2.1 LLM provider — sign the Anthropic BAA

**Today:** `AnthropicClient` is the only LLM client and it calls the
Anthropic Messages API directly (default model `claude-sonnet-4-6`,
configurable via `COPILOT_MODEL`). The previous OpenRouter routing layer
has been removed from the codebase. No third-party LLM router sits in
the path; cost is computed deterministically from token counts × the
published Anthropic pricing.

**For production:**
- Sign Anthropic Enterprise BAA (covers the Messages API; does not cover
  Workbench / Console / Free / Pro / Max / Team plans)
- Optional second provider behind a shared interface for failover
  diversity (AWS Bedrock or Azure OpenAI both offer BAAs); not needed
  for the demo posture

**Why the architecture supports this cleanly:** the LLM call site is
the only place a provider lives. Adding a second BAA-covered provider
behind the same surface is a contained change; the verifier, validator,
and prompt registry do not change.

### 2.2 Observability — switch to Langfuse Cloud HIPAA tier under BAA

**Today:** Langfuse Cloud (regular tier, `cloud.langfuse.com`) carries
synthetic-data traces. No BAA, no PHI, no problem. The self-host compose
file (`docker-compose.langfuse.yml`) is in the repo as a documented
alternative for air-gapped environments.

**For production with real PHI:** Langfuse Cloud HIPAA region
(`hipaa.cloud.langfuse.com`):
- Available on Pro ($199/mo) and Enterprise ($2,499/mo) plans; comes
  with a signed BAA
- Separate data region from US/EU clouds; fresh account required (no
  migration of trace data)
- SOC 2 Type II + ISO 27001 included; annual penetration testing on
  Enterprise

**What changes in the code:** nothing. The OTel exporter points at a
different `LANGFUSE_HOST` and a new BAA-governed key pair is used. The
whitelist trace contract and all Co-Pilot code are unchanged. Three
postures share one code path.

### 2.3 Hosting — Railway Enterprise BAA or migration path

**Today:** Railway hobby/pro tier; no BAA.

**For production:** two paths:
- **Stay on Railway**: upgrade to Railway Enterprise. BAA available with
  a paid monthly spend commitment, SOC 2 Type II, encryption at rest,
  SSO, DDoS protection, 99.99% SLA. Lowest-friction path.
- **Migrate to a HIPAA-eligible cloud** (AWS HIPAA, Azure for Health,
  GCP) if the acquisition buyer's existing infra runs there. Higher
  one-time cost, but consolidates BAA chain inside the buyer's
  established compliance posture.

The decision is buyer-driven. Both paths are compatible with the
architecture; the Co-Pilot ships as Docker images that run anywhere.

### 2.4 Compliance certifications — what the buyer expects

The system today is HIPAA-aware but not certified. For acquisition
diligence, expect a buyer to ask about:

- **HIPAA BAA chain** — every data path must be covered by a BAA with
  every vendor that touches it (host + observability + LLM provider +
  any future tools). This is the minimum bar.
- **SOC 2 Type II** — most acquisition buyers expect to see this or a
  credible plan to obtain it. Common pre-Series-A bar.
- **HITRUST CSF** — higher bar; expected by larger acquirers and many
  hospital-system customers. Investment is significant; usually
  obtained after acquisition unless we anticipate selling to large
  health systems directly.
- **ONC HIT certification (HTI-1, effective Jan 2026)** — relevant if
  the buyer wants to integrate the Co-Pilot into a certified EHR
  product. New requirements include AI transparency disclosure and
  the Decision Support Interface (DSI) certification criterion which
  explicitly covers predictive AI in clinical decision support. We do
  not pursue ONC certification ourselves — that is the buyer's path —
  but the architecture should be compatible with it. Two specific
  things matter:
  - **AI transparency**: we already disclose model provider and
    prompt version in every response (`prompt_version` field). This
    aligns with HTI-1 transparency requirements.
  - **Decision Support Interface (DSI)**: our system is
    architecturally a predictive DSI (it surfaces information to
    clinicians from chart data). The architecture does not yet emit
    the structured DSI metadata HTI-1 requires (intervention type,
    inputs, outputs, fairness assessment). This is implementable
    when a buyer requires it.

### 2.5 Engineering hardening

Concrete code-level changes that matter before real PHI:

- **Typed attribute whitelist for OTel spans.** Today the trace
  contract is enforced by reviewer discipline; a typed wrapper around
  the tracer (or a custom PHPStan rule) would fail the build if a
  non-whitelisted attribute is added.
- **Prompt-version regression test.** If `PromptRegistry::VERSION`
  bumps without a corresponding eval-results artifact, fail CI.
- **Real-data eval pipeline.** Today's eval uses synthetic personas;
  any covered-entity pilot needs an evaluation set built from real
  (de-identified) clinical data with held-out ground truth.
- **Sentence-level claim grounding** — the spec direction (every
  generated sentence linked to a claim ID). Higher cost; better
  defensibility. Worth pursuing post-acquisition once production
  traffic justifies the redesign.
- **Cross-record contradiction rules** — drug-allergy, drug-drug,
  prescription-order linkage. Requires a curated knowledge base;
  natural to add when integrated into a buyer's existing clinical
  rules engine.

### 2.6 Operational maturity

Things a buyer expects to be running, not just documented:

- Backup encryption at rest and tested restore drills
  (provider-managed when on Langfuse Cloud; operator-managed for
  Postgres/Clickhouse/MinIO when self-hosted)
- 24/7 on-call rotation with named roles per `docs/INCIDENT_RESPONSE.md`
- Quarterly tabletop exercise simulating a SEV-1
- 7-year retention of audit logs and post-mortems (HIPAA standard)
- Production access provisioning + revocation procedures
- External penetration test before any covered-entity pilot
- Status page with public uptime history

Today we have the policy documents (`COMPLIANCE.md`,
`INCIDENT_RESPONSE.md`); we do not have the procedures running. That
gap is named, not hidden.

### 2.7 UI: voice-takeover surface (post-defense)

**Today:** the voice session is a partial overlay inside the briefing
panel — Start Session button at the top, transcript area at the bottom,
auto-insight cards appended into the same scroll column.

**The gap:** during a real conversation, auto-insight cards (the system's
chart-grounded answers to detected questions) get lost in transcript
scroll noise. The doctor speaks → question is detected → card appears
several lines below the active transcript line, where they're not
looking. The HITL signal that justifies the in-visit auto-insight design
becomes operationally invisible.

**The fix:** when the doctor starts a voice session, the panel switches
into a takeover mode — briefing collapses, blue header takes over, the
transcript becomes the primary surface, auto-insight cards inline-attach
to the transcript line that triggered them. The architecture supports
this cleanly (the same `clarify` endpoint, the same trace contract, the
same auto-insight detector), but it requires non-trivial state-machine
work in the panel JS to swap the active surface without losing recording
state.

**Why deferred:** rewiring the Web Speech state machine is a real risk
in the pre-defense window, and the partial overlay works well enough for
a 30-second demo of the auto-insight path. Ship the takeover after the
defense lands.

**Revisit trigger:** first real-clinic usability test where a clinician
misses an auto-insight card during conversation, **or** the auto-insight
hit-rate metric (post-defense, once we instrument it) drops below
expected because cards aren't being read.

### 2.8 Clinical credibility

Acquisition buyers — especially clinical ones — value:

- A clinical advisory board with sign-off on the verifier rule set,
  prompt structure, and out-of-scope policy
- Peer-reviewed validation of safety properties (e.g., a published
  evaluation against a curated dataset)
- Clinician usability testing beyond the synthetic-personas demo
- Clear documentation of what the system **deliberately does not do**
  (we have this — `docs/TRADEOFFS.md` and the anti-roadmap below)

This is not engineering work, but the architecture's defensibility
depends on someone with clinical credentials having reviewed it.

---

## 3. Anti-roadmap — what we deliberately do not build

These are out of scope and should remain so. If a future user request
asks for any of these, redesign as a separate flow with its own trust
model — not bolted onto the existing system.

| Item | Why we will not build it |
|---|---|
| General clinical question-answering | The agent is not a Q&A bot; the verifier-controlled evidence set is the safety property |
| Population-level analytics | Single-patient context is the trust boundary |
| HIE / external-record reasoning | Outside the OpenEMR trust boundary |
| Diagnostic suggestions or treatment recommendations | Out-of-scope clinical claim — Rule 3 actively blocks these |
| Autonomous chart write-back without per-field approval | Read-only is the architectural invariant |
| Multi-patient batch workflows | The single-PID-per-session pin prevents cross-patient leakage |
| Persistent agent memory across sessions | Token TTL is the architectural flow control |
| Plug-in tool calling outside the verifier-controlled evidence set | The tool boundary is determined by code, not the model |
| Standalone EMR vendor product (full ONC certification path) | Not our path; if a buyer wants a certified EMR product, that is their stack |

---

## 4. Acquisition diligence pre-answers

Anticipated buyer questions, with where each answer lives:

| Question | Answer source |
|---|---|
| Has any PHI ever been processed? | `docs/COMPLIANCE.md` — no, synthetic personas only |
| Where can PHI flow once enabled? | `docs/COMPLIANCE.md` §2 trust boundary diagram |
| What prevents PHI from leaking to traces? | `docs/COMPLIANCE.md` §5 whitelist; `docs/COVERAGE_MATRIX.md` |
| What is the BAA chain status? | `docs/COMPLIANCE.md` §6 preconditions; this document §2.1–2.4 |
| What happens on a security incident? | `docs/INCIDENT_RESPONSE.md` |
| What is the architecture's safety story? | `ARCHITECTURE.md` §Four-Outcome Invariant + §Two Question Pipelines |
| What did you deliberately not build, and why? | `docs/TRADEOFFS.md` + this document §3 |
| How do you know the system is correct? | `docs/COVERAGE_MATRIX.md` — every failure mode has a rule and a test |
| What's the path to production? | This document, §2 |
| What clinical credibility do you have? | This document, §2.7 (acknowledges gap) |

---

## 5. Revisit cadence

This document is reviewed and updated:

- After every BAA signature
- After every successful production deploy
- Quarterly during architecture reviews
- Whenever a buyer-driven scope change shifts items between §2 and §3

---

## Sources for production-EMR research

The 2.x sections cite real vendor terms, not estimates. Sources:

- [Langfuse HIPAA](https://langfuse.com/security/hipaa) — Pro tier
  ($199/mo) and Enterprise ($2,499/mo) include HIPAA BAA via separate
  data region at `hipaa.cloud.langfuse.com`
- [Railway HIPAA BAAs](https://railway.com/changelog/2024-07-12-hipaa-baas)
  + [Railway Enterprise](https://railway.com/enterprise) — BAA available
  on Enterprise track with paid spend commitment
- [Anthropic BAA for Commercial Customers](https://privacy.claude.com/en/articles/8114513-business-associate-agreements-baa-for-commercial-customers)
  — sales-assisted Enterprise; Messages API covered; not Workbench /
  Console / Free / Pro / Max / Team plans
- OpenRouter was removed from the codebase in W2 — the previously cited
  data-retention reference is left out by intent; the production path
  now talks to Anthropic directly
- [HHS-ONC HTI-1 final rule](https://www.ropesgray.com/en/insights/alerts/2023/12/hhs-onc-finalizes-rule-with-new-requirements-for-use-of-ai-in-certified-health-it)
  — Decision Support Interface (DSI) criterion replaces CDS, covers
  predictive AI; AI transparency requirements effective Jan 2026
- [OpenEMR ONC HTI-1 wiki](https://www.open-emr.org/wiki/index.php/OpenEMR_Certification_ONC_HTI-1_Final_Rule)
  — community-funded path; not our path under acquisition strategy
