# Co-Pilot FHIR Capability Matrix (v1)

**Status:** Spec / decision artifact for the FHIR hybrid plan.
**Owner:** Clinical Co-Pilot squad
**Last updated:** 2026-05-02
**Source of truth:** This document is the honest answer to "does the Co-Pilot work over FHIR?" It supersedes any verbal claim made in sales or planning conversations.

---

## Locked decisions referenced by this matrix

These are not relitigated here; they are the inputs the matrix is built on.

- **Single-tenant v1.** Multi-tenancy is v2.
- **SMART Health IT sandbox first** (`https://launch.smarthealthit.org`). Epic App Orchard runs as a parallel paper-track only — engineering does not block on it.
- **Roll-your-own FHIR client** (Guzzle + existing `OpenEMR\FHIR\R4` model classes).
- **R4 only.** No R5 future-proofing.
- **No bundle transactions.**
- **Writes stay 100% SQL for v1.** OpenEMR upstream's `FhirServiceBaseEmptyTrait` empty-stubs `insertOpenEMRRecord()` / `updateOpenEMRRecord()` (`src/Services/FHIR/Traits/FhirServiceBaseEmptyTrait.php` lines 42-50) for our 4 chart-write resources (Condition, AllergyIntolerance, MedicationRequest, Observation).
- **Sessions on `/tmp` for now.** Redis session store is a separate P1 task already in `TaskQueue.md`.

---

## Verified upstream FHIR R4 surface in OpenEMR

Confirmed by reading `apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php` (876 lines) and `src/Services/FHIR/Traits/FhirServiceBaseEmptyTrait.php`.

**FHIR R4 reads exposed (GET):** AllergyIntolerance, Appointment, Binary, CarePlan, CareTeam, Condition, Coverage, Device, DiagnosticReport, DocumentReference, Encounter, Goal, Group, Immunization, Location, Media, Medication, MedicationDispense, MedicationRequest, Observation, OperationDefinition, Organization, Patient, Person, Practitioner, PractitionerRole, Procedure, Provenance, Questionnaire, QuestionnaireResponse, RelatedPerson, ServiceRequest, Specimen, ValueSet.

**FHIR R4 writes exposed (POST/PUT) — ONLY 7 surfaces, 6 resources:** Patient (POST/PUT), Practitioner (POST/PUT), Organization (POST/PUT), DocumentReference (POST), MedicationDispense (via separate route), QuestionnaireResponseForm, Person. Our four chart-write resources (Condition, AllergyIntolerance, MedicationRequest, Observation) **have no upstream write endpoint and an empty `insertOpenEMRRecord()` stub**. Building those is substantial upstream contribution work and is explicitly out of v1.

OpenEMR is a SMART **Authorization Server**, not a SMART **client** (`src/RestControllers/SMART/SMARTAuthorizationController.php`). The client-side launch + token-acquisition code does not exist in the codebase and must be built from scratch for Track 3.

---

## Capability matrix

Columns:
- **Surface** — clinical data category Co-Pilot consumes or writes.
- **SQL today** — does the current `EvidenceAssembler` / `PostVisitChartWriter` use raw SQL for this surface?
- **FHIR R4 endpoint exists in OpenEMR** — is there an upstream R4 route for this surface (read and/or write)?
- **Co-Pilot uses it** — does the Co-Pilot read or write this surface today (regardless of transport)?
- **v1 deliverable** — what ships in the FHIR hybrid plan v1 for this surface.
- **v2 deferred** — what is explicitly pushed to v2.
- **Notes** — gotchas, lossy mappings, dependencies.

| Surface | SQL today | FHIR R4 endpoint exists in OpenEMR | Co-Pilot uses it | v1 deliverable | v2 deferred | Notes |
|---|---|---|---|---|---|---|
| **Patient demographics** (name, DOB, sex, MRN) | Yes — `EvidenceAssembler::assembleForPatient()` resolves PID context. | Read: yes (`GET /fhir/Patient`). Write: yes (`POST/PUT /fhir/Patient`). | Read only. | **FHIR read via SMART client when `COPILOT_EVIDENCE_SOURCE=fhir\|auto`.** SQL fallback when flag = `sql`. Parity tested. | Patient writes via FHIR (Co-Pilot does not write demographics — out of scope entirely). | Patient is the simplest USCDI resource; verified `Patient` US Core profile shape. Used as the parity smoke test against SMART Health IT sandbox. |
| **Conditions / Problems list** | Yes — `EvidenceAssembler::fetchProblems()` reads `lists` where `type='medical_problem'`. | Read: yes (`GET /fhir/Condition`). Write: **no upstream endpoint; empty stub** in `FhirServiceBaseEmptyTrait`. | Read (briefing evidence) and write (post-visit chart writer adds new diagnoses). | **FHIR read for evidence assembly under feature flag.** Writes stay 100% SQL — `PostVisitChartWriter` continues to write directly to `lists`. | FHIR write-back for new conditions (depends on upstream stub being filled, or on us contributing the implementation upstream). | Field-level parity required: `lists.begdate`, `lists.enddate` are the uncertainty drivers the verifier needs (per `ARCHITECTURE.md` line 70). FHIR `Condition.onsetDateTime` / `abatementDateTime` map but with timezone normalization risk. Add to `KNOWN_FHIR_LOSSY_FIELDS` if any field drift detected. |
| **Allergies / Intolerances** | Yes — `EvidenceAssembler::fetchAllergies()` reads `lists` where `type='allergy'`. | Read: yes (`GET /fhir/AllergyIntolerance`). Write: **no upstream endpoint; empty stub.** | Read (evidence) and write (chart writer adds new allergies). | **FHIR read under feature flag.** Writes stay SQL. | FHIR write-back. | **Known lossy mapping** — `FhirAllergyIntoleranceService.php:138-152` collapses 8 OpenEMR severity values (`mild`, `mild_to_moderate`, `moderate`, etc.) into 3 FHIR criticality values (`low`, `high`, `unable-to-assess`). Briefing-level recommendations could silently drift. **Must register in `KNOWN_FHIR_LOSSY_FIELDS`** with clinical-impact note. Reaction text (`lists.reaction`) is a free-text uncertainty field used by the verifier. |
| **Active medications** | Yes — `EvidenceAssembler::fetchMedications()` reads `lists` where `type='medication'`. | Read: yes (`GET /fhir/MedicationRequest`, `GET /fhir/Medication`). Write: **no upstream endpoint for MedicationRequest; empty stub.** (`MedicationDispense` write exists but is a different resource.) | Read (evidence) and write (chart writer adds new prescriptions). | **NOT in v1 FHIR read path.** Stays SQL on both read and write for v1. | Promote MedicationRequest read to FHIR in v2 alongside MedicationStatement support; FHIR write-back depends on upstream stub. | Defer rationale: MedicationRequest has more shape variability (dose, route, frequency, refills, `dispenseRequest`) than Patient/Condition/Allergy and US Core profile compliance requires more parity work than the v1 sandbox demo justifies. Sub-decision documented here. |
| **Lab Observations** (LOINC-coded result values) | Yes — `EvidenceAssembler::fetchRecentLabs()` reads `procedure_result` joined to `procedure_report` / `procedure_order`. | Read: yes (`GET /fhir/Observation` + `GET /fhir/DiagnosticReport`). Write: **no upstream endpoint; empty stub for Observation.** | Read only (verifier does not write lab results). | **FHIR read for Observation under feature flag** for category=`laboratory`. SQL fallback. | DiagnosticReport coverage; Observation writes (Co-Pilot does not write lab results, so this is structurally out of scope). | Mapping risk: lab units, reference-range strings, and `interpretation` codes vary across EHRs. Parity test must compare value + unit + interpretation triple, not just numeric value. SMART Health IT sandbox provides Observation fixtures. |
| **Vitals Observations** (BP, HR, weight, etc.) | Yes — `EvidenceAssembler::fetchRecentVitals()` reads `form_vitals` joined to `forms`. | Read: yes (`GET /fhir/Observation` with category=`vital-signs`). Write: **no upstream endpoint; empty stub.** | Read only. | **NOT in v1 FHIR read path.** Stays SQL. | Vitals via FHIR Observation. | Defer rationale: vitals fan into many LOINC codes (8480-6 systolic, 8462-4 diastolic, 8867-4 HR, 29463-7 weight, etc.) and the OpenEMR `form_vitals` table is wide-row, not one-LOINC-per-row. Adapter is non-trivial mapping work that can land in v2 without affecting the read-side promise. Sub-decision documented here. |
| **Encounters** | Yes — `EvidenceAssembler::fetchRecentEncounters()` reads `form_encounter`. | Read: yes (`GET /fhir/Encounter`). Write: **no upstream endpoint; empty stub.** | Read only (encounter context for briefing). | **NOT in v1 FHIR read path.** Stays SQL. | Encounter via FHIR. | Defer rationale: encounter resource shape (class, type, period, participants, locations) requires more profile compliance work than v1 sandbox demo justifies. Briefing already gets adequate encounter context from SQL. Sub-decision documented here. |
| **Encounter notes / SOAP** | Yes — `EvidenceAssembler::fetchRecentNotes()` reads `form_soap`. | No FHIR resource for SOAP per se; closest is `DocumentReference` with attachment. Read: yes for `DocumentReference`. | Read only (provides ground-truth narrative for synthesis). | **Stays SQL for v1.** | DocumentReference-based note retrieval. | Rationale: SOAP notes are the primary clinical "Ground Truth" for synthesis (per `ARCHITECTURE.md`). Migrating to `DocumentReference` is high-risk for output drift and is not a USCDI core priority. |
| **Immunizations** | Not currently read by Co-Pilot evidence assembler. | Read: yes (`GET /fhir/Immunization`). Write: **no upstream endpoint; empty stub.** | No (not in `EvidenceAssembler` today). | **Out of scope entirely for v1.** Token-budget guard (Track 7 #1) explicitly cites immunizations as a Phase 2 evidence type. | Phase 2 evidence type — adds via FHIR or SQL with deterministic compression (latest-of-each-CVX). | Phase 2 dependency on Track 7 #1 (token budget). |
| **Document references / clinical notes** | Not currently read by Co-Pilot. | Read: yes (`GET /fhir/DocumentReference`). Write: yes (`POST /fhir/DocumentReference`). | No. | **Out of scope for v1.** | Future evidence type if briefing needs richer note context. | DocumentReference write does exist upstream — it is one of only 6 write-supported resources. If we ever ship FHIR-based note writeback, this is the natural starting point. |
| **Clinical reminders / decision-support rules** | Yes — `EvidenceAssembler::fetchClinicalReminders()` runs SQL against `library/clinical_rules.php` outputs (~3500 lines). | **No FHIR mapping exists.** No CDS Hooks integration today. | Read only (drives "patient questions" in briefing). | **Stays SQL-only forever (v1 and v2).** Document the gap; do not pretend the FHIR path covers it. | CDS Hooks integration as a separate future track if external DSS is needed. | This is the single largest honesty gap in the FHIR hybrid plan. **A briefing generated from a FHIR-only data source will be missing the reminders block entirely** unless we maintain a separate `RemindersSourceInterface` that always pulls from local OpenEMR SQL even when `COPILOT_EVIDENCE_SOURCE=fhir`. Per `FHIR_TOMORROW_HANDOFF.md` line 40, this is verified — "Briefing quality on the FHIR path will degrade without a separate `RemindersSourceInterface`." Track 1 spec must require this hybrid carve-out. |
| **Family history** | Yes — read directly from OpenEMR family-history tables. | Read: yes (`GET /fhir/FamilyMemberHistory` not in our route map snapshot — confirm before promising). | Conditional (some flows). | **Stays SQL.** | FHIR adapter if Phase 2 evidence demands. | Token-budget guard treats family history as "structured columns only, never longtext" per `FHIR_TOMORROW_HANDOFF.md` line 138. |
| **Care plans / goals / care teams** | Not currently used. | Read: yes (`GET /fhir/CarePlan`, `GET /fhir/Goal`, `GET /fhir/CareTeam`). Write: no. | No. | **Out of scope.** | Possible future briefing inputs. | Phase 3+ if at all. |
| **Procedures** | Not currently used. | Read: yes (`GET /fhir/Procedure`). Write: no. | No. | **Out of scope.** | Possible future evidence type. | Not on roadmap. |

---

## What we promise (v1)

> **Co-Pilot reads can come from FHIR for 4 resources — Patient, Condition, AllergyIntolerance, and Observation (laboratory category) — against the SMART Health IT sandbox, behind a `COPILOT_EVIDENCE_SOURCE=sql|fhir|auto` feature flag with field-level parity tests against the SQL backend. Writes still go through SQL via `PostVisitChartWriter`. Clinical reminders continue to be sourced from OpenEMR's local rule engine (`library/clinical_rules.php`) regardless of the read flag, via a dedicated `RemindersSourceInterface` carve-out.**

That is the honest scope. Anything more is v2.

## What we don't promise

- **No FHIR writes in v1.** Condition, AllergyIntolerance, MedicationRequest, and Observation all have empty `insertOpenEMRRecord()` stubs in OpenEMR upstream. We do not contribute upstream implementations as part of v1.
- **No clinical reminders over FHIR — ever, in current plan.** OpenEMR's reminder rule engine has no FHIR equivalent. The reminders block of every briefing is sourced locally; a hypothetical "pure FHIR" external-EHR run would lose this block, which is why the read interface is hybrid (FHIR for the 4 resources, SQL for reminders) rather than fully FHIR.
- **No multi-tenancy in v1.** Single-tenant lock. A second customer instance is a separate deployment.
- **No real-EHR parity in v1.** The SMART Health IT sandbox is the engineering target. Epic App Orchard registration runs in parallel as a paperwork track and does not gate the engineering DoD. HAPI sandbox tests are smoke-only and **must not** be cited as cross-vendor parity evidence.
- **No bundle transactions, no R5, no MedicationRequest/Observation/Vitals/Encounter FHIR reads.** All deferred to v2 with explicit rationale recorded in this matrix.
- **No FHIR-based DocumentReference reads, no SOAP-as-DocumentReference migration.** Notes stay SQL.

---

## How this matrix is used

- Sales conversations: refer to "What we promise (v1)" verbatim.
- Track planning: any track that proposes to extend the FHIR surface beyond the four v1 resources must update this matrix in the same PR.
- Risk audits: cross-check against `COPILOT_FHIR_RISK_REGISTER.md` — every "v2 deferred" cell with a clinical-impact note should map to a numbered risk in the register.
