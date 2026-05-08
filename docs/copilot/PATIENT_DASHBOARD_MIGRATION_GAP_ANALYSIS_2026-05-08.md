# Patient Dashboard + Co-Pilot Migration Gap Analysis

Date: 2026-05-08

## Context

This is the follow-on workstream after the cohesive Co-Pilot proof/writeback UI pass.
The current Co-Pilot drawer changes keep the existing OpenEMR/Twig surface and make
the agent feel more unified across pre-visit briefing, live Q&A, PDF evidence,
transcript evidence, and chart writeback. This document tracks the next larger
question: how to merge that Co-Pilot into the separate modern patient dashboard
required by the AgentForge dashboard-port challenge.

## Challenge Requirements From PDF

The PDF asks for a reimplementation, not a redesign:

- Authentication: login via OAuth2/OpenID Connect.
- Patient header: persistent identity bar with name, DOB, sex, MRN, and active status.
- Clinical cards: Allergies, Problem List, Medications, Prescriptions, and Care Team.
- Data layer: cards pull live data from OpenEMR's existing REST/FHIR API.
- One additional section: encounter history, labs, vitals, immunizations, appointments,
  or patient notes, also backed by the existing API.
- Deliverable: a working modern-framework patient dashboard with feature parity.
- Documentation: add `PATIENT_DASHBOARD_MIGRATION.md` explaining framework choice,
  gains from moving away from PHP, and tradeoffs.

## Current State

- The OpenEMR PHP patient dashboard still exists and is the served chart surface.
- The Co-Pilot drawer is implemented in `templates/patient/copilot/panel.html.twig`
  plus Co-Pilot CSS/JS and AJAX endpoints.
- The separate dashboard URL is live at
  `https://openemr-dashboard-production-7b71.up.railway.app/login`; its public login
  page says OAuth2/OpenID Connect and build `a4f29e1`.
- I do not see that separate dashboard source in this repo. `rg` only found docs,
  scripts, and extracted temp files, not a modern dashboard app directory.
- OpenEMR's FHIR route map exposes read endpoints for the required resources:
  `Patient`, `AllergyIntolerance`, `Condition`, `MedicationRequest`,
  `MedicationDispense`, `CareTeam`, plus likely additional-section candidates such
  as `Encounter`, `Observation`, `Immunization`, and `Appointment`.
- The current local database is too small for a top-ten cohort: it has 3 patients,
  8 documents, and no rows in `lists`, `prescriptions`, `pnotes`, `form_vitals`, or
  `form_encounter`.

## Recommendation

Use the existing modern dashboard as the patient-dashboard shell if we can get its
source. Do not rebuild the dashboard inside this OpenEMR repo unless that source is
lost. The Co-Pilot should be integrated as a reusable, evidence-aware assistant
surface mounted inside the modern dashboard, backed by OpenEMR session/OAuth/FHIR
and the existing Co-Pilot AJAX/service layer.

Framework recommendation: keep or standardize on Next.js App Router if that is what
the dashboard URL already uses. It fits the challenge defense well: server-side
token handling, route handlers as a backend-for-frontend, streaming/loading states,
and good component/test tooling. If the existing app is not Next.js, preserve its
framework unless it blocks OAuth token isolation or FHIR data fetching.

## Gap Analysis

| Area | Current | Needed | Gap |
|---|---|---|---|
| Source ownership | Separate Railway dashboard exists, source not found here | Locate dashboard repo/source, branch, deploy pipeline | Blocked until source is identified |
| Auth | OpenEMR supports OAuth/OIDC; dashboard login advertises it | Confirm authorization-code + PKCE or confidential server-side flow | Need token lifecycle audit |
| Token safety | Co-Pilot currently runs inside OpenEMR trust boundary | Modern dashboard must keep access/refresh tokens server-side | Need BFF/session design |
| Patient header | PHP dashboard has patient context | Modern header must read live FHIR `Patient` | Need mapping and empty-state handling |
| Allergies | FHIR read endpoint exists | Card reads `AllergyIntolerance` | Need UI mapper and error state |
| Problems | FHIR `Condition` read exists | Card reads active conditions/problem list | Need filtering rules |
| Medications | FHIR `MedicationRequest`/`MedicationDispense` reads exist | Card reconciles current meds/prescriptions | Need careful resource split |
| Prescriptions | PHP/OpenEMR prescriptions exist | Modern card via FHIR or REST equivalent | Need exact endpoint validation |
| Care Team | FHIR `CareTeam` read exists | Card with participants/roles | Need mapper and no-care-team empty state |
| Additional section | Multiple FHIR options exist | Pick labs first (`Observation`) because Co-Pilot already cares about labs | Need lab trend card |
| Co-Pilot integration | Drawer works in PHP/Twig | Mount as modern component without losing features | Need API adapter and state contract |
| PDF evidence | Existing source panel/citation modal works in OpenEMR | Same proof model in modern dashboard | Need source/citation API surface |
| Chart writeback | Existing AJAX writes via SQL and returns section anchors | Modern dashboard should show "Written to X" and link to card/row | Need row ids or stable FHIR/OpenEMR ids |
| Caching/cost | Existing briefing cache and extracted-facts cache exist | Unified evidence cache reused by briefing, Q&A, PDF, scribe | Need cache-key contract |
| Docs | Many Co-Pilot docs exist | Required `PATIENT_DASHBOARD_MIGRATION.md` missing in repo | Must add |

## Functionality To Preserve

This should be a cohesive UI change, not a feature cut:

- Pre-visit briefing with trust rail, source pills, verifier/validator fallbacks.
- Live chart Q&A when typed or detected from visit transcript.
- Ambient scribe start/stop, transcript generation after stop, and transcript drawer.
- Post-stop insights with transcript proof.
- PDF sources, extracted facts, and citation modal.
- Chart writeback proposals/review, including destination-specific status.
- Cache behavior for briefing and extracted facts.
- Co-Pilot service health/error states.

The only removed controls should remain the intentionally retired answer-level
feedback controls (`Helpful`, `Needs work`, `Regenerate`, answer-copy) unless Grace
decides to turn feedback collection back on with a clearer training-data path.

## Top-Patient Test Cohort

Current local dev cannot produce a top-ten data cohort. Before running the requested
top-ten pass, load richer seed data or run this query against the target Railway
database:

```sql
SELECT
  p.pid,
  p.fname,
  p.lname,
  p.pubpid,
  (SELECT COUNT(*) FROM lists l WHERE l.pid = p.pid AND l.activity = 1) AS list_items,
  (SELECT COUNT(*) FROM prescriptions rx WHERE rx.patient_id = p.pid AND rx.active = 1) AS prescriptions,
  (SELECT COUNT(*) FROM pnotes pn WHERE pn.pid = p.pid) AS notes,
  (SELECT COUNT(*) FROM form_vitals fv WHERE fv.pid = p.pid) AS vitals,
  (SELECT COUNT(*) FROM documents d WHERE d.foreign_id = p.pid AND d.deleted = 0) AS documents,
  (SELECT COUNT(*) FROM form_encounter fe WHERE fe.pid = p.pid) AS encounters,
  (
    (SELECT COUNT(*) FROM lists l WHERE l.pid = p.pid AND l.activity = 1) +
    (SELECT COUNT(*) FROM prescriptions rx WHERE rx.patient_id = p.pid AND rx.active = 1) +
    (SELECT COUNT(*) FROM pnotes pn WHERE pn.pid = p.pid) +
    (SELECT COUNT(*) FROM form_vitals fv WHERE fv.pid = p.pid) +
    (SELECT COUNT(*) FROM documents d WHERE d.foreign_id = p.pid AND d.deleted = 0) +
    (SELECT COUNT(*) FROM form_encounter fe WHERE fe.pid = p.pid)
  ) AS total_data_points
FROM patient_data p
ORDER BY total_data_points DESC
LIMIT 10;
```

## Happy Paths For Each Top Patient

For each of the top ten patients:

- Login through OAuth/OIDC and land on the dashboard without exposing tokens to the
  browser.
- Patient header renders name, DOB, sex, MRN/pubpid, and active status.
- Required cards render live FHIR data: Allergies, Problems, Medications,
  Prescriptions, Care Team.
- Lab trend card renders as the chosen additional section.
- Co-Pilot opens as one cohesive proof surface, not separate briefing/Q&A/PDF/scribe
  islands.
- Briefing returns with source chips and no hallucinated chart facts.
- Live Q&A answer cites checked chart domains and falls back safely when evidence is
  insufficient.
- Uploaded/retrieved PDF evidence appears in the same proof model as chart evidence.
- Scribe stop produces transcript, then insights.
- Accepting a chart update shows exactly where it was written and links to the
  destination card/row.

## Sad Paths

Run these at least once across the cohort, and repeat resource-specific failures
where the patient data shape makes sense:

- OAuth token expired or invalid: redirect/re-auth without losing local UI state.
- FHIR 401/403/404/500 for one card: card-level error, rest of dashboard remains usable.
- Empty patient: header renders, cards show empty states, Co-Pilot says no chart data.
- Missing Care Team or prescriptions: no blank card body or broken layout.
- PDF exists in OpenEMR but extracted facts cache misses: show source as new and offer
  extraction without breaking briefing.
- PDF extraction fails: surfaced retry state, no fake facts.
- Co-Pilot service unavailable: Q&A card shows recoverable error and does not spin forever.
- LLM/rate-limit error: deterministic fallback, trace records failure.
- No-audio scribe stop: transcript area reports no usable transcript, no fake insight.
- Chart write duplicate: visible "Already in X" state, not an error.
- Chart write failure: visible failed writeback state; original insight remains editable.

## Success Criteria

- Top-ten patient pass has zero blocking UI defects and no incoherent overlap at desktop
  and mobile widths.
- Every required dashboard card is backed by live API/FHIR data, not fixtures.
- Co-Pilot UI is cohesive: each insight has a claim, proof chips, proof body, and
  optional writeback state.
- No external font or analytics requests from patient/Co-Pilot surfaces unless covered
  by the compliance posture.
- All card and Co-Pilot failures are local to that card/row; the dashboard never goes
  fully blank because one endpoint failed.
- Automated tests include unit mappers, API contract tests, E2E happy paths, E2E sad
  paths, and screenshot/a11y checks.
- `PATIENT_DASHBOARD_MIGRATION.md` exists and honestly defends framework, tradeoffs,
  deployment, and FHIR/API scope.

## Deployment Options

Short term: keep Railway for the demo if the current dashboard URL remains stable.
It is already live and the fastest path is to fix drift, document env vars, and run
post-deploy smoke tests.

Production/PHI posture:

- Railway Enterprise: lowest migration friction for the current demo and Docker-based
  app. Requires Enterprise/BAA add-on with committed-spend threshold.
- Render: good middle path for Docker web services, private services, managed
  datastores, and HIPAA-enabled workspaces. Requires Scale or Enterprise; HIPAA
  enablement has usage constraints and logging restrictions.
- Vercel: strong if the modern dashboard is Next.js and mostly frontend/BFF. Not a
  natural home for the full OpenEMR PHP/MySQL monolith. Best paired with a compliant
  backend host.
- Google Cloud: best long-term production path for Cloud Run, Cloud SQL, Secret
  Manager, Artifact Registry, Cloud Armor, audit logging, and buyer-friendly BAA
  posture. More setup/ops than Railway or Render.

Recommendation: demo on Railway, production plan on either Render HIPAA workspace
or GCP Cloud Run depending on how much operational maturity we want to assume.
If this is acquisition-facing, GCP is the most defensible long-term story; if this is
hackathon/demo-facing, Railway or Render is more practical.

## Documentation To Update

- Add required root-level `PATIENT_DASHBOARD_MIGRATION.md`.
- Update `docs/copilot/PRD-2026-05-07.md` to reflect the unified proof/writeback UI
  and the fact that feedback buttons were retired.
- Add a deployment runbook for `openemr-dashboard-production-7b71.up.railway.app`.
- Update `docs/RAILWAY_DEPLOY_CHECKLIST.md` with dashboard-specific smoke tests.
- Add a FHIR card contract matrix for the dashboard, separate from the Co-Pilot FHIR
  capability matrix.
- Add a top-ten-patient E2E checklist and screenshot-output convention.
