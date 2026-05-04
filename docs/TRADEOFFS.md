# Clinical Co-Pilot — Architectural Trade-offs

**Version:** 0.1
**Date:** 2026-04-30
**Purpose:** Single document where every contestable design choice is named,
the alternative is named, and the reason for the chosen path is recorded.
This is a defense artifact — every entry is something a reviewer is
expected to challenge, and every entry has an answer ready.

---

## How to read this

Each entry has the same shape:

- **Decision** — what we chose
- **Alternative** — what we did not choose
- **Why** — the reason
- **Risk we accepted** — the cost of the decision
- **Revisit trigger** — what would change our mind

---

## 1. Single-shot pipeline, not a multi-agent system

- **Decision.** A deterministic five-stage pipeline (assemble → verify →
  generate → validate → render). No tool selection by the model, no agent
  spawning agents, no ReAct loop.
- **Alternative.** LangGraph or a multi-agent orchestrator that lets the
  model decide which retrievers and tools to call.
- **Why.** In a clinical context, the boundary of "what counts as evidence"
  is a safety property, not a flexibility property. A multi-agent system
  delegates that boundary to the model. A single-shot pipeline owns it in
  code.
- **Risk we accepted.** Less flexibility for ambiguous, multi-hop queries.
  In MVP that is acceptable because we explicitly do not answer general
  clinical questions.
- **Revisit trigger.** If the user need expands to multi-step clinical
  reasoning **and** the verifier and validator can be extended to govern
  intermediate tool calls, multi-step orchestration becomes worth
  reconsidering.

---

## 2. Deterministic verification before generation

- **Decision.** Five rule classes run on the evidence bundle before the LLM
  sees anything. Output then runs through a separate post-validator with
  fifteen rule classes.
- **Alternative.** Trust the LLM to handle uncertainty when prompted to,
  and check correctness only via evals.
- **Why.** Prompt drift can defeat verifier prompting silently. Structural
  enforcement is the only thing a future code change cannot accidentally
  weaken.
- **Risk we accepted.** Some valid LLM phrasings get flagged. We mitigate
  by tuning patterns and providing a deterministic safe-fallback render.
- **Revisit trigger.** If false-positive rate on the live eval set exceeds
  10 % across two consecutive weeks, re-tune patterns or move from regex
  to a typed claim-checker.

---

## 3. Raw SQL via QueryUtils, not FHIR (for MVP)

- **Decision.** EvidenceAssembler reads patient data via raw SQL through
  OpenEMR's `QueryUtils` abstraction.
- **Alternative.** OpenEMR FHIR resource services.
- **Why.** The current FHIR layer does not expose `lists.begdate`,
  `lists.enddate`, and `lists.reaction` — the three fields the verifier
  needs to drive uncertainty. Adding them upstream is a multi-week task
  that cannot block MVP.
- **Risk we accepted.** A bigger migration cost later, and a defense risk
  ("you're not using the standard"). We answer this with the **FHIR
  Migration Plan** in `ARCHITECTURE.md`, which is committed and
  time-boxed.
- **Revisit trigger.** OpenEMR FHIR layer surfaces the three uncertainty
  fields **or** a customer requires standards-based interop.

---

## 4. Langfuse Cloud for synthetic-data demos; self-host as documented alternative

- **Decision.** Today's demo emits traces to Langfuse Cloud
  (`cloud.langfuse.com`). The architecture supports three postures behind
  a single env var — regular Cloud, Cloud HIPAA tier
  (`hipaa.cloud.langfuse.com`), and self-host (compose file in repo).
- **Alternatives considered.**
  - *Self-host always.* Rejected for the demo: no PHI, so the ops
    burden of Postgres + Clickhouse + Redis + MinIO + Langfuse web/worker
    buys nothing. Kept as a documented alternative for environments that
    cannot use Cloud.
  - *Cloud + content masking.* Rejected: probabilistic redaction of
    free-text clinical notes is a probability of breach, not a prevention
    of one. Whitelist-only attribute contract is the only correct approach.
- **Why this shape.** Match the posture to the data sensitivity, not
  blanket policy. Synthetic data → regular Cloud. Real PHI under BAA →
  Cloud HIPAA tier. Air-gapped → self-host. Same code, same trace
  contract, different `LANGFUSE_HOST`.
- **Risk we accepted.** Today's demo depends on a third-party SaaS
  (Langfuse Cloud) being reachable. Mitigation: the system degrades
  gracefully — if Cloud is unreachable, traces are dropped but the
  doctor-facing path continues; observability is not on the critical
  path.
- **Revisit trigger.** First covered-entity pilot → BAA + switch to
  HIPAA tier (env-var change). Or: a customer environment where Cloud
  isn't permitted → use self-host compose.

---

## 5. Direct Anthropic Messages API, no third-party LLM router

- **Decision.** Single HTTP client (`AnthropicClient`) calls the Anthropic
  Messages API directly. Default model `claude-sonnet-4-6`, configurable
  via `COPILOT_MODEL`. No third-party LLM router (e.g. OpenRouter) sits
  in the path. No automatic provider-level fallback chain — on 429 / 5xx
  the controller routes through `PostGenerationValidator`'s deterministic
  three-section fallback so the doctor still sees a valid panel shape.
- **Alternative.** Route through OpenRouter or a similar broker for
  multi-provider failover behind one key.
- **Why.** A single BAA-eligible provider in the path is the simplest
  legal posture. Cost is computed deterministically from token counts ×
  the published Anthropic pricing — no provider round-trip needed.
  Tool-forcing structured output is well-supported on Sonnet 4.6, so we
  don't need a router's translation layer.
- **Risk we accepted.** No automatic cross-provider fallback. If
  Anthropic is unavailable, the panel surfaces the deterministic
  fallback rather than a model-generated answer.
- **Revisit trigger.** Sustained Anthropic outage rate that the
  deterministic fallback cannot cover, **or** a second BAA-covered
  provider offers materially better latency / pricing on the same surface.

---

## 6. Bundle is patient-neutral

- **Decision.** The evidence bundle that leaves OpenEMR for the LLM
  contains no patient name, DOB, MRN, address, or phone. `pid` stays
  inside OpenEMR.
- **Alternative.** Send the full chart context including identifiers so
  the model can produce more personalized phrasing.
- **Why.** Identifiers are not needed for the phrasing task. Removing
  them eliminates a category of potential leak.
- **Risk we accepted.** Slightly less natural phrasing ("the patient"
  rather than "Mr. Persona"). Acceptable.
- **Revisit trigger.** A user-research finding that personalization
  materially affects clinician usefulness, **and** a HIPAA-compliant
  posture is in place to support it.

---

## 7. Read-only MVP — no write-back

- **Decision.** The Co-Pilot cannot write to the chart. No order entry,
  no prescription, no encounter-note insertion.
- **Alternative.** AI-assisted scribe that fills encounter forms.
- **Why.** Smaller blast radius. Everything we do today is recoverable
  by closing the panel. Write-back is a separate trust model that we
  will introduce in a separate flow when ready.
- **Risk we accepted.** Less perceived value to a clinician who wants
  the AI to "do work" rather than "give context".
- **Revisit trigger.** Voice-scribe Flow C (deferred) becomes a MVP
  goal; it has its own design (human-in-the-loop accept/edit/skip per
  field).

---

## 8. Browser-only voice input (Web Speech API)

- **Decision.** Speech-to-text happens in the browser; no audio leaves
  the client.
- **Alternative.** Server-side STT with Whisper or a hosted ASR.
- **Why.** Audio is PHI. Browser-side STT removes audio from the trust
  boundary entirely.
- **Risk we accepted.** Browser support is uneven (Chrome / Edge only).
  Voice is an enhancement, not a critical path.
- **Revisit trigger.** Voice-scribe Flow C requires server-side
  transcription accuracy that Web Speech cannot provide. At that point,
  local Whisper sidecar or a BAA-governed hosted STT.

---

## 9. Cache by evidence hash, not TTL

- **Decision.** `BriefingCache` keys are `SHA-256(evidence) +
  prompt_version`. TTL is a secondary safety net.
- **Alternative.** Time-based cache.
- **Why.** Chart-driven invalidation is the right semantics. If a nurse
  adds a note mid-visit, the hash changes and the cached briefing is
  not served.
- **Risk we accepted.** Cache hit rates depend on how often charts
  change between sessions. In observed clinics, cache hits land in
  60-80 % range.
- **Revisit trigger.** Cache hit rate drops below 30 % in production —
  reconsider hash keys or add per-section caching.

---

## 10. HMAC co-pilot token, not forwarded session cookie

- **Decision.** Browser receives a 5-minute HMAC token bound to
  `(user_id, pid)` from a server-side issuer endpoint; presents it on
  every request.
- **Alternative.** Forward the OpenEMR `PHPSESSID` cookie.
- **Why.** OpenEMR's clinical session cookie is intentionally
  JavaScript-readable. Forwarding it would re-create the credential at
  the AI backend layer and expand the trust boundary.
- **Risk we accepted.** A token expiry mid-session causes a brief
  "session expired" UX moment. Mitigated by automatic re-issue.
- **Revisit trigger.** OpenEMR adds a HttpOnly session model and a
  scoped session-introspection API.

---

## 11. LoggingSafetyGate boots the Co-Pilot only when logging is safe

- **Decision.** At controller construction, two OpenEMR globals
  (`audit_events_query`, `api_log_option`) are checked; if either
  would capture payloads, the Co-Pilot fails to boot.
- **Alternative.** Trust ops to configure these correctly; or strip
  payloads at logging time.
- **Why.** OpenEMR's defaults are unsafe. Boot-time enforcement
  catches misconfiguration before the first request.
- **Risk we accepted.** A hard failure mode for ops — admins must see
  the gate's error message and act on it. We mitigate with a clear
  admin-actionable error.
- **Revisit trigger.** OpenEMR's defaults change to safe values, or
  we add additional logging surfaces that need their own gates.

---

## 12. Patient context is pinned to one PID per session

- **Decision.** A co-pilot session is bound to one PID for its
  lifetime; switching charts invalidates the session.
- **Alternative.** Free-text patient selection inside a chat-style
  session.
- **Why.** Cross-patient answers are the canonical clinical AI
  failure mode. Pin-and-invalidate eliminates it structurally.
- **Risk we accepted.** Slightly more friction when a clinician
  legitimately wants to compare two charts. They re-enter Co-Pilot
  on the second chart.
- **Revisit trigger.** A user-research finding that cross-chart
  comparison is a high-value clinical task. Build it as a separate
  flow with its own design, not by relaxing this one.

---

## 13. Metadata-only traces — whitelist, not blacklist

- **Decision.** The trace contract enumerates allowed attributes;
  anything else is forbidden by policy.
- **Alternative.** Strip identifiers from traces (blacklist).
- **Why.** Blacklists silently fail when a new field is added. A
  whitelist forces every new attribute through review.
- **Risk we accepted.** Some operationally useful attributes ("the
  exact retry count and reason") get added more slowly because they
  go through review.
- **Revisit trigger.** A typed-attribute API ships in code so this
  becomes structural rather than convention.

---

## 14. Three personas as ground truth, not synthetic generation

- **Decision.** The eval set is three hand-curated demo patients with
  known data-quality characteristics (null medication dates, empty
  allergy reactions, single-encounter history).
- **Alternative.** LLM-generated synthetic patients.
- **Why.** The verifier is designed around specific data-quality
  failure modes that real OpenEMR data exhibits. Synthetic
  generation does not reliably produce those failure modes.
- **Risk we accepted.** Small eval set; coverage is narrow.
- **Revisit trigger.** First real-clinic dataset becomes available
  under a BAA — replace synthetic ground truth.

---

## 15. Defer schedule pre-fetch and Flow C voice-scribe

- **Decision.** Both deferred from MVP architecture.
- **Alternative.** Build them into MVP for a richer demo.
- **Why.** Each adds a new entry path with its own auth, context,
  and evaluation surface. Stabilizing one workflow first is the
  defensible path.
- **Risk we accepted.** Less impressive demo surface area.
- **Revisit trigger.** MVP flows stable in production for 30 days
  with no SEV-1/2 incidents and acceptable eval scores.
