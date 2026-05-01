# Tomorrow's Planning Input — 5 Research Reports

**Generated:** 2026-05-01 during the closed-loop build session.
**Purpose:** Captures the headline findings from 5 background research agents that ran while the build sessions were active. None of these are tonight's work; all are inputs for the next planning session.

---

## 1. LLM-as-Judge Eval Framework

**Headline:** Add a clinical-quality eval layer on top of the existing regression-gate evals. Estimated effort: ~3.5 hours.

**Recommended rubric (5 criteria, 1–5 each, sum / 25 = composite):**
- Specificity (chart-grounded vs generic)
- Actionability (concrete next steps for today's visit)
- Hallucination resistance (every claim traceable to chart context)
- Evidence grounding of uncertainty (gaps surfaced as questions)
- Prioritization (safety-critical first)

**Pass thresholds:** ≥0.72 PASS, 0.55–0.71 WARN, <0.55 FAIL (blocks deploy).

**Judge model:** `anthropic/claude-opus-4` via OpenRouter — must be one tier above the system under test (`gemini-2.0-flash:free`). Same-model judging produces self-favoring scores per HELM/Chatbot Arena research.

**Score family:** new `copilot_judge_*` names linked to the same trace IDs as runtime `copilot_*` scores.

**Cost:** ~$0.48 per 10-patient eval run. ~$14/month if run daily.

**Calibration risks:** verbosity bias, position bias, hallucination blindness. Mitigations: penalize length in the prompt, use few-shot calibration fixtures, always pass chart context as ground truth (judge cannot detect hallucinations without it).

**Implementation:** all in `scripts/doctor_value_eval.py`. No PHP changes.

---

## 2. Schema Drift Remediation (Docker DB at 5.0.0.5 vs code at 8.x)

**Headline:** Real fix is sequential upgrade scripts (Path B), preserves all data, ~2–3 hours. Hard reset (Path A) is faster but destroys 40 patients including the manually crafted Jane/John Doe + Synthea seed.

**Confirmed drift inventory:** ~50 columns missing across patient_data, procedure_order, form_observation, lists_medication, immunizations, users, prescriptions, and others. All added in upgrade scripts 7.0.3 → 7.0.4, 7.0.4 → 8.0.0, 8.0.0 → 8.1.0.

**CoPilot impact:** the drift does NOT block CoPilot today (the EvidenceAssembler queries pre-7.0.3 columns). The fix is a hygiene improvement to align dev DB with production schema expectations.

**Recommended path:** Path B with a standalone PHP runner that interprets `#IfMissingColumn`, `#IfNotTable`, etc. metadirectives. Run 12 upgrade scripts sequentially. The runner code is fully specified in the original research output.

**Highest-risk step:** `7_0_3-to-7_0_4_upgrade.sql` (2,555 lines). The `form_observation` table gains a new `id` column as PK — can fail if existing rows lack unique identifiers. Inspect before applying.

**Validation checks** (after migration):
- `version` table shows `v_database = 538`
- New columns like `patient_data.sex_identified`, `patient_data.pronoun` exist
- All 40 patients still present
- CoPilot PHPUnit tests pass

---

## 3. Latency Optimization Paths

**Headline:** ~93% of briefing latency is the LLM call itself. Optimization opportunities (ranked):

1. **Streaming LLM response to browser** (~2,000–4,500 ms perceived latency reduction) — replaces blocking jQuery `$.post()` with `fetch` ReadableStream + OpenRouter SSE. Requires decoupling post-generation validation from display (two-phase architecture). **Effort: 2–3 days.** Highest UX impact.

2. **Pre-warm briefing cache on nurse check-in** (eliminates first-open LLM latency entirely) — background job triggered when nurse finishes check-in note, calls `getBriefing()` server-side, populates cache. Doctor sees ~50–150 ms cache-hit response. **Effort: 1 day.** Cheapest way to eliminate first-open latency.

3. **Decouple clinical reminders from cache hash** — splits the cache key so reminder volatility doesn't invalidate hits when only reminder state changes. **Effort: 0.5 days.** Quick correctness improvement.

**Cache hit rate analysis:** today, ~10–20% on first daily open per patient (because nurse vitals updates invalidate the hash); ~95% on same-session re-opens. With pre-warming, first-open hit rate approaches 70–80%.

**Files:** `src/ClinicalCoPilot/Llm/OpenRouterClient.php`, `src/ClinicalCoPilot/Cache/BriefingCache.php`, `templates/patient/copilot/panel.html.twig`.

---

## 4. Production Audit-Log Compliance

**Headline:** OpenEMR's existing `EventAuditLogger` has two issues for AI-driven writes — it stores PHI in `log.comments` (base64 only, not encrypted) and captures bound SQL parameters. Tonight's mock-data demo is fine; production deployment requires a proper `ChartWriteAuditService`. Estimated effort: ~8.5 days.

**Recommended pattern:** a dedicated `copilot_chart_audit` table with:
- AES-256 encryption on before/after value fields
- Three audit event types: proposal (linked to Langfuse trace), approval (with reviewing physician), write (the actual chart change)
- Audit-first-then-write transaction ordering (audit failure rolls back chart write)
- Only changed fields stored, not whole rows
- AI-specific columns: agent_id, agent_version, prompt_version, trace_id, parent_event_id

**User attribution rule:** the physician's `user_id` must appear on the chart write record, not an AI service account. AI involvement is captured via the linked trace_id in Event A.

**`LoggingSafetyGate` extension:** add a check that refuses chart-write operations if `copilot_chart_audit` table doesn't exist.

**Files to create:** `src/ClinicalCoPilot/Audit/ChartWriteAuditService.php`, `ChartWriteAuditServiceInterface.php`, `NullChartWriteAuditService.php`, `ApprovedChartWrite.php`, `ChartWriteResult.php` + migration.

**Tonight's W3a uses simple `EventAuditLogger::newEvent()` — acceptable because Synthea data is not real PHI.** Tomorrow's hardening swaps the inside of `commitProposal()` to use the proper audit service without changing the external contract.

---

## 5. Production Alerting + Monitor Design

**Headline:** 5 critical alerts, 4 SLOs, 1 daily report. Total effort: ~20 hours (2.5 engineer-days).

**The 5 alerts:**

1. **Zero-observation traces** (child-span coverage <90% over 5 min) — PAGE — likely OTel BatchSpanProcessor backed up; check exporter health
2. **Fallback rate spike** (>30% over 15 min WARN, >50% PAGE) — investigate verification_status distribution; rollback if recent deploy
3. **PHI canary** (any forbidden attribute key detected) — PAGE SEV-1 — set `COPILOT_LANGFUSE_ENABLED=0` immediately, snapshot Langfuse forensically, full incident
4. **LLM p95 latency** (>8s WARN, >12s sustained or p99 >15s PAGE) — check OpenRouter status; consider cache pre-warming
5. **Doctor-facing error rate** (>5% over 10 min) — PAGE — check Railway logs for PHP fatals or session/CSRF cascades

**SLOs (28-day rolling):**
- Observation coverage ≥95%
- Fallback rate ≤12%
- LLM p95 latency ≤6s in 95% of 1-min windows
- Doctor-facing error rate ≤1%

**Burn-rate alerts:** fast-burn (5-min window, 14× multiplier) PAGE; slow-burn (1-hour window, 6× multiplier) WARN→PAGE if unacked 30 min.

**Daily health report:** automated Slack post at 08:00 with volume, reliability, quality, performance, top issues, auto-generated action items.

**Architecture:** Langfuse webhooks fire on raw events only (not aggregates). Build a relay service (PHP or Python) on Railway that polls Langfuse API every 5 min, computes thresholds, posts to Slack/PagerDuty. Polling is simpler than webhooks for v1; switch to webhook-driven only for the PHI canary alert which needs near-real-time detection.

**Prerequisites:** score idempotency keys (W1 Task B — done) and `langfuse.session.id` wiring (deferred from tonight) before alerts can produce reliable aggregates.

---

## How to use this document

Tomorrow's planning session should:

1. Read this file first.
2. Pick which research outputs to convert into specs/plans.
3. Decide priority order (likely: schema drift fix → audit hardening → alerting → LLM-judge eval → latency).
4. The full research output for each item is preserved in this conversation's transcript; if the summary above is insufficient, re-run the research agent with a targeted follow-up.
