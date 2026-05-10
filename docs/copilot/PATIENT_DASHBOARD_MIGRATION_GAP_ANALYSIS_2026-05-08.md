# Patient Dashboard Migration Gap Analysis Plan

Date: 2026-05-08

## Goals and Success Criteria

Plan and execute a gap analysis for migrating the OpenEMR Patient Dashboard presentation layer to a modern framework while preserving feature parity, live REST/FHIR data access, and privacy controls.

- Required dashboard areas are mapped to live API/FHIR sources: patient header, allergies, problem list, medications, prescriptions, care team, and one additional section.
- Data integrity gaps are documented with owner, severity, evidence, and remediation sequence.
- Authentication, token handling, logging, hosting, and PHI risks are assessed before migration.
- `PATIENT_DASHBOARD_MIGRATION.md` is produced with framework rationale, gains, tradeoffs, and deployment posture.
- A go/no-go recommendation covers demo and production hosting.

## Scope

Inclusions:

- Current dashboard behavior inventory from the existing OpenEMR app and the existing modern dashboard.
- Data mapping from UI fields to REST/FHIR resources and identifiers.
- Schema alignment, nullable fields, code systems, status filters, and empty-state rules.
- UI/UX parity review for required dashboard cards and patient identity bar.
- OAuth2/OpenID Connect session and token lifecycle review.
- Privacy, compliance, observability, deployment, and rollback readiness.

Exclusions:

- Backend rewrite or replacement.
- Redesign beyond parity and consistency fixes.
- Production data migration before source systems, schemas, and PHI controls are approved.

## Deliverables

- Gap analysis matrix with impact, severity, owner, remediation, and validation evidence.
- Data dictionary and source-to-target mapping.
- API/FHIR contract checklist for each card.
- UI/UX parity checklist with desktop and mobile screenshots.
- Privacy and compliance checklist.
- Migration sequencing plan and cutover runbook.
- Full-sweep patient dashboard test plan.
- Platform decision note: Railway, Vercel, or Google Cloud.
- Required `PATIENT_DASHBOARD_MIGRATION.md`.

## Execution Phases and To-Do List

Environment being edited: local repository at `/Users/gracehuang/Dev/Gauntlet/openemr`. This is the safest place to plan and document the migration because it does not change the live Railway dashboard or the existing OpenEMR app at `https://openemr-app-production.up.railway.app/interface/login/login.php?site=default`. Live environments are used only for read-only validation until a deployment plan is approved.

Phase 1: Access and baseline

- Confirm the source repository for the existing modern dashboard that will be extended.
- Confirm which branch deploys to `openemr-dashboard-production-7b71.up.railway.app`.
- Confirm OpenEMR API/FHIR base URL, OAuth/OIDC settings, and test credentials.
- Record whether demo data contains PHI or synthetic data only.
- Capture baseline screenshots of the current PHP dashboard and modern login/dashboard.

Phase 2: Data and schema mapping

- Map patient header fields to API/FHIR source fields.
- Map Allergies, Problem List, Medications, Prescriptions, and Care Team.
- Choose and map one additional section.
- Document required fields, optional fields, identifiers, status filters, and empty states.
- Create the first version of the data dictionary and API/FHIR contract checklist.

Phase 3: Auth, privacy, and hosting review

- Verify OAuth/OIDC flow and token lifecycle.
- Confirm tokens remain server-side.
- Review logs, traces, analytics, cache behavior, screenshots, and build artifacts for PHI risk.
- Compare Railway, Vercel, and Google Cloud against demo and production needs.
- Produce a platform recommendation with BAA and operational tradeoffs.

Phase 4: UI/UX parity review

- Compare dashboard sections card by card against the current OpenEMR dashboard.
- Check desktop, tablet, and mobile layouts.
- Verify loading, empty, partial failure, and permission-denied states.
- Record gaps with severity, owner, and validation method.
- Identify any parity issues that block demo acceptance.

Phase 5: Migration sequencing and runbook

- Sequence read-only dashboard migration before any write path.
- Define smoke tests, rollback steps, and post-deploy verification.
- Create the migration runbook and go/no-go checklist.
- Produce `PATIENT_DASHBOARD_MIGRATION.md`.
- Hold final review and decide whether to stay on Railway for demo and move toward Google Cloud for production.

## Milestones and Timeline

- Day 1: Confirm objectives, stakeholders, source repositories, environments, credentials, and PHI boundaries.
- Day 2: Inventory current dashboard behavior, required cards, API/FHIR endpoints, auth flow, and deployment pipeline.
- Day 3: Complete data mapping, schema alignment, error/empty-state rules, and UI parity checks.
- Day 4: Assess compliance, logging, secrets, hosting options, risks, and migration sequencing.
- Day 5: Finalize gap matrix, runbook, platform recommendation, and migration defense document.

## Dependencies and Blockers

- Modern dashboard source, deployment config, OpenEMR environment, and API/FHIR credentials.
- Confirmation of whether any PHI is present in demo or production environments.
- BAA path for any platform handling PHI.
- Test patients with representative allergies, problems, medications, prescriptions, care team, and selected additional-section data.

## Risks and Mitigations

- Incomplete source access: identify repository owner and freeze scope.
- Data mismatch between REST/FHIR and UI expectations: build field-level mapping and contract tests.
- Token leakage to browser or logs: require server-side token storage and log redaction.
- Broken parity: use card-by-card acceptance checks against the current dashboard.
- PHI exposure through hosting, cache, analytics, traces, or screenshots: require data classification and approved services only.
- Cutover regression: use staged rollout, smoke tests, rollback, and read-only verification.

## Resource Estimates

- Project planner/data migration analyst: 16-24 hours.
- OpenEMR/API engineer: 20-32 hours.
- Frontend engineer: 20-32 hours.
- Security/compliance reviewer: 8-16 hours.
- QA/E2E tester: 12-20 hours.

Estimated total: 76-124 hours, excluding implementation.

## Assumptions

- The migration target is the patient dashboard presentation layer only.
- The existing OpenEMR backend, REST API, and FHIR API remain the system of record.
- The dashboard login page's OAuth2/OpenID Connect and server-side token statement is a requirement to preserve.
- `https://openemr-app-production.up.railway.app/interface/login/login.php?site=default` is the existing OpenEMR app and current PHP dashboard reference surface.
- Platform choice must support PHI controls if used beyond a non-PHI demo.

## Constraints and Compliance Considerations

- Do not store PHI in source control, build artifacts, CDN caches, analytics, or unapproved logs.
- OAuth/OIDC tokens, refresh tokens, and API credentials must remain server-side.
- Hosting must support encryption, access control, auditability, secrets, incident response, backup/restore, and BAA coverage where PHI is processed.
- Railway currently hosts the supplied demo URLs; Railway documents HIPAA BAA availability as an add-on with a paid spend threshold.
- Vercel documents HIPAA BAA support, but it is best suited to a modern frontend/BFF workload, not the full OpenEMR PHP/MySQL application.
- Google Cloud documents broad HIPAA BAA coverage and is stronger for PHI workloads needing Cloud Run, Cloud SQL, Secret Manager, audit logging, and controlled networking.

Recommendation: keep Railway for the current demo if stable. Prefer Google Cloud for production PHI. Use Vercel only if the dashboard is a standalone modern frontend/BFF and the OpenEMR backend remains on a compliant backend platform.

## Stakeholders and Communication Plan

- Product owner: confirms scope, parity, and demo priorities.
- Clinical/operations reviewer: validates patient-facing and clinician-facing data expectations.
- Engineering lead: owns source access, sequencing, and technical decisions.
- Security/compliance reviewer: approves PHI handling, hosting, logging, and BAA posture.
- QA lead: owns acceptance evidence and regression coverage.

Cadence: daily standup; Day 3 milestone review; Day 5 go/no-go review; decision log for risks and conflicts.

## Proposed Methodologies and Approach

- Gap analysis: compare current dashboard, target dashboard, and available APIs.
- Data mapping: field-level source-to-target matrix with identifiers, formats, nullability, and status semantics.
- Schema alignment: verify resource names, joins, code systems, dates, and status rules.
- Risk assessment: score impact, likelihood, detectability, and mitigation owner.
- UI/UX parity testing: screenshots, responsive checks, accessibility checks, and empty/error states.
- Migration sequencing: read-only data first, auth hardening second, card parity third, additional section fourth, deployment/cutover last.

## Reference Artifacts and Templates to Produce

- Gap analysis matrix.
- Data dictionary.
- FHIR/API contract checklist.
- UI parity checklist.
- `docs/copilot/PATIENT_DASHBOARD_FULL_SWEEP_TEST_PLAN_2026-05-08.md`.
- Privacy and compliance checklist.
- Risk register.
- Migration runbook.
- Rollback plan.
- Stakeholder decision log.
- `PATIENT_DASHBOARD_MIGRATION.md` framework and platform defense.

## Conflict Resolution

Prioritize patient safety, PHI protection, and data integrity over schedule or visual polish. If platform, framework, or scope decisions conflict, document options, owner, risk, and decision date; escalate unresolved PHI, BAA, auth, or data-integrity conflicts before implementation continues.

## Sources Reviewed

- https://openemr-dashboard-production-7b71.up.railway.app/login
- https://openemr-app-production.up.railway.app/
- `/Users/gracehuang/Downloads/AgentForge - Clinical Co-Pilot W2 - Surprise Challenge_ Modernize the Patient Dashboard.pdf`
- https://vercel.com/kb/guide/is-vercel-hipaa-compliant
- https://cloud.google.com/security/compliance/hipaa-compliance
- https://docs.railway.com/enterprise/compliance
