# Clinical Co-Pilot — Incident Response Policy

**Version:** 0.1 (draft)
**Date:** 2026-04-30
**Status:** Research-only build; written to be acquisition-ready

---

## 1. Scope

This policy governs how the Clinical Co-Pilot team detects, contains, and
responds to security and compliance incidents during the research-only
phase, and what we commit to having operational by the time a covered
entity becomes a customer.

It pairs with `COMPLIANCE.md`. Where they conflict, `COMPLIANCE.md` wins.

---

## 2. What Counts As An Incident

Any **one** of the following is an incident:

| Trigger | Why it matters |
|---|---|
| Suspected PHI in a Langfuse trace, log file, or backup | Direct trace-contract breach |
| Free-text from a clinical note appearing in a trace attribute or payload | Whitelist failure |
| LLM output containing identifiers that should not have left OpenEMR | Bundle leak |
| Unauthorized access to OpenEMR or Langfuse infrastructure | Direct security breach |
| Loss or theft of a device with deployment credentials | Credential exposure |
| Third-party (Railway, OpenRouter, Langfuse, model provider) breach disclosure | Supply-chain breach |
| Verifier or post-validator regression allowing unsafe output to ship | Safety regression |
| `LoggingSafetyGate` regression that allows the Co-Pilot to boot in unsafe posture | Safety regression |
| Synthetic-data exfiltration via misconfigured network | Pre-pilot rehearsal |

Things that are **not** incidents (but should be tracked separately):

- Bug reports without security/compliance impact
- Failed deploys without data exposure
- Routine credential rotation

---

## 3. Severity Classification

| Severity | Definition | Examples |
|---|---|---|
| **SEV-1** | Confirmed PHI exposure to an external surface, OR confirmed unauthorized external access | Trace with note text, prod creds in public repo |
| **SEV-2** | Suspected exposure pending investigation, OR demo-time defect with PHI risk if not contained | Possible PHI in logs, validator regression caught in CI |
| **SEV-3** | Internal-only defect; no external exposure | Trace-contract violation caught before deploy |
| **SEV-4** | Operational issue; no compliance impact | CI flake, latency spike |

Default to higher severity when uncertain. Downgrades require Compliance
Lead sign-off.

---

## 4. Response Timeline

| Time | Action | Owner |
|---|---|---|
| T+0 | Detect (alert or human report); open incident channel | First responder |
| T+15m | Page on-call; declare severity; freeze writes if SEV-1/2 | Incident Commander |
| T+1h | Containment: revoke credentials, isolate affected env, snapshot state | Security Lead + Eng Lead |
| T+4h | Initial triage memo: what happened, scope, blast radius, unknowns | Incident Commander |
| T+24h | Internal post-mortem draft + remediation plan | Incident Commander |
| T+72h | External notification if covered-entity customer affected | Compliance Lead |
| T+7d | Post-mortem published to `INCIDENTS.md`; remediation tracked | Incident Commander |
| T+30d | Remediation closed or formally extended with new ETA | Eng Lead |

---

## 5. Roles

Assign by name in the on-call rotation, not just by title.

- **Incident Commander** — owns the response; only one at a time.
- **Security Lead** — forensics, credential rotation, access review.
- **Compliance Lead** — owns the notification decision; signs severity
  downgrades.
- **Communications Lead** — only person who speaks externally during a
  SEV-1/2.
- **Engineering Lead** — owns containment and remediation work.

Today, with a small team, several roles will be held by the same person.
That is acceptable for SEV-3/4 but is a known gap for SEV-1/2 — fix before
first paying customer.

---

## 6. Detection Mechanisms

| Mechanism | Status | Coverage |
|---|---|---|
| `LoggingSafetyGate` boot check | Built | Blocks unsafe-logging boot |
| Post-validator violation logger | Built | Logs each violation kind w/ pid |
| OTel exporter failure logging | Built | Logs Langfuse export failures |
| CI patch-coverage gate | Partial | Add today |
| Live-eval daily run | Partial | Add today |
| Langfuse-side anomaly alerting | Not built | Roadmap |
| External pen test | Not run | Pre-customer milestone |
| Bug bounty | Not run | Post-customer milestone |
| Backup restore drill | Not run | Pre-customer milestone |

---

## 7. Containment Playbook

### PHI in a trace
1. Disable Langfuse exporter (`COPILOT_LANGFUSE_ENABLED=0`); redeploy.
2. Snapshot Langfuse Postgres + Clickhouse volumes; mark as evidence; do
   not delete.
3. Identify the offending span path; identify the responsible code path.
4. If the trace was sent to Langfuse Cloud (post-BAA future), notify
   Langfuse per BAA terms.
5. Patch the code path; add a regression test.
6. Wipe the affected trace data after evidence preservation.

### Unauthorized external access
1. Revoke all credentials for the affected environment immediately.
2. Snapshot infra state (deployment hashes, env-var versions) as evidence.
3. Force-reissue all keys: OpenRouter, Langfuse, Railway, OpenEMR admin.
4. Identify access vector; patch.
5. Forensic review of audit logs for lateral movement.

### Validator or verifier regression
1. Disable the Co-Pilot via feature flag if the regression is in
   production.
2. Identify the regression commit (`git bisect`).
3. Revert; redeploy; verify with eval suite.
4. Add a fixture that catches the specific regression.

### Third-party breach disclosure
1. Identify what data we send to that party (per `COMPLIANCE.md` §3).
2. Determine whether any of our environments are affected.
3. If real PHI was in scope (post-customer): execute external
   notification per BAA terms.
4. Rotate credentials with that provider.

---

## 8. Forensics Evidence Preservation

For every SEV-1/2 incident, preserve:

- Langfuse Postgres + Clickhouse snapshots
- OpenEMR audit log + Apache logs
- Railway deployment hashes + env-var versions at time of incident
- Browser-side error reports if user-facing
- Slack/email thread of incident channel
- All credentials rotated with timestamps

Retention: **7 years** for SEV-1/2 (HIPAA standard). 1 year for SEV-3/4.

---

## 9. External Notification

This applies once a covered-entity customer exists. Until then, we have
**no obligation** to notify regulators, but we still document everything
internally as if we did.

Triggers for external notification (post-customer):

- Confirmed PHI exposure of any quantity (HIPAA breach notification rule)
- Confirmed unauthorized external access to PHI
- Loss of unencrypted device with PHI

The Compliance Lead is the **only** authorized signer of an external
notification. The Communications Lead is the only person who speaks to
customers, regulators, or press during the incident.

---

## 10. Acquisition-Readiness Extras

These are not strict HIPAA requirements but are diligence-essential:

- Every incident creates an entry in `INCIDENTS.md` (redacted as needed).
- Quarterly incident review documented in a memo.
- Post-mortems retained 7 years.
- Annual tabletop exercise simulating a SEV-1.
- Independent security review before any covered-entity pilot.

---

## 11. Revisit Triggers

This policy must be revisited when:

- First covered-entity customer signs
- First real BAA executed with any vendor
- Team grows past 3 engineers (need named on-call rotation)
- First SEV-1 or SEV-2 incident occurs
- Any change to the trust boundary diagram in `COMPLIANCE.md`
- Any new third-party data path introduced

---

## 12. Open Questions

1. Who is the named Incident Commander on the current team?
2. Do we have a 24/7 on-call expectation, or is best-effort acceptable
   during research-only phase?
3. What tabletop frequency is right for a 1–3 person team?
4. Do we want an external retainer for incident response (e.g., a forensic
   firm) before first customer?
