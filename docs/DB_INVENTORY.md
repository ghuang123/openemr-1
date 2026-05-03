# OpenEMR Database Inventory

Read-only inventory of the dev OpenEMR MariaDB database (schema `openemr`) as of
2026-05-01. Source: `information_schema.tables` + targeted column counts.

## 1. Top-line stats

| Metric | Count |
|---|---|
| Total tables in `openemr` | **292** |
| Populated (≥1 row) | **101** |
| Empty (0 rows) | **191** |
| Patient demographic rows (`patient_data`) | 40 (pid 1-3 = legacy demo; pid 4-10 = golden manually-curated; pid 11-40 = Synthea-seeded) |
| Encounters (`form_encounter`) | 365 (272 with NULL pid — orphaned) |
| Lists rows (medication / allergy / problem) | 1,201 (855 with NULL or 0 pid) |
| Vitals (`form_vitals`) | 55 (only ~16 of 40 patients have any vitals) |
| Co-Pilot briefings cached | 11 |

Notable shape surprises:

- **Heavy NULL-pid pollution.** 272/365 encounters and 855/1201 lists rows have
  `pid IS NULL` (or `pid = 0`). These are pre-existing seed/test rows — they
  inflate row counts but contribute nothing to per-patient evidence assembly.
- **Two populated patient cohorts.** pids 1-3 are the legacy OpenEMR demo
  patients (Phil Belford, Susan Underwood, Wanda Moore — already in upstream).
  pids 4-10 are seven hand-curated "golden" demo patients (pubpid 1000-1006)
  with rich problem/med/allergy lists but **no encounters and no vitals**.
  pids 11-40 are the Synthea-seeded thirty (`SYN-XXXXXXXX` pubpid) — most have
  3 encounters each, only ~13 have a vitals snapshot, and **none have
  immunizations, history_data, or procedure_result rows**.
- **`patient_data` columns are sparsely populated.** Of 40 rows, only 2 have
  occupation, 2 have phone_home, 2 have email, 9 have race set, 2 have
  language. The seed scripts populate `pid/pubpid/fname/lname/DOB/sex/street`
  and not much else.
- **Synthea natural NULLs preserved on purpose.** medication enddate and
  allergy reaction are intentionally left blank for many rows to exercise the
  Co-Pilot's verifier (per `docker/build_synthea_seed.py` docstring). Don't
  "fix" these — they're test data.
- **Phase-1 evidence sources are entirely empty.** `EvidenceAssembler::assemble`
  fetches `immunizations`, `history_data`, `procedure_result` /
  `procedure_order` when the `phase1` flag is on — every one of those tables
  has 0 rows, so phase-1 briefings currently degrade to phase-0 silently.

## 2. Populated tables (alphabetical)

Tables with ≥1 row, role / role-category in parens. Reference data (ICD/SNOMED
catalogs, language packs, registry) is grouped at the end.

| Table | Rows | Role |
|---|---:|---|
| addresses | 1 | Patient mailing address (linked to legacy demo only) |
| amc_misc_data — see empty | 0 | (skipped — empty) |
| api_refresh_token | 100 | OAuth refresh tokens |
| api_token | 100 | OAuth access tokens |
| ar_activity | 2 | Accounts-receivable activity (legacy demo) |
| ar_session | 2 | A/R session (legacy demo) |
| audit_details | 70 | Per-field audit log |
| audit_master | 70 | Audit log master records |
| automatic_notification | 2 | Notification scheduler config |
| background_services | 6 | Cron-style background job registry |
| billing | 6 | Billing line items (legacy demo) |
| categories | 34 | Document categories tree |
| categories_seq | 2 | Sequence for category IDs |
| ccda_components | 22 | CCDA template component registry |
| ccda_sections | 42 | CCDA template section registry |
| clinical_plans | 9 | Clinical decision-support plans |
| clinical_plans_rules | 23 | Mapping plans→rules |
| clinical_rules | 80 | CDS rule definitions |
| clinical_rules_log | 25 | CDS rule run log |
| code_types | 16 | Code system registry (ICD9/10, SNOMED, RXNORM, etc.) |
| codes | 246 | Internal code catalog |
| contact | 6 | Generic contact records (used by `contact_address` etc., currently empty) |
| **copilot_briefing_cache** | **11** | **Cached LLM briefing responses (Co-Pilot)** |
| customlists | 4 | Custom list definitions |
| document_templates | 10 | Document template library |
| documents_legal_categories | 4 | Document legal-category enum |
| employer_data | 3 | Employer info per patient (only legacy demo) |
| enc_category_map | 37 | Encounter category mapping |
| facility | 1 | Clinic / facility table — `Great Clinic` only |
| fee_sheet_options | 10 | Fee-sheet option list |
| form_encounter | 365 | Encounter master (272 NULL pid; ~93 valid) |
| form_eye_mag_prefs | 37 | Eye-form preferences |
| form_soap | 3 | SOAP-note forms (legacy demo) |
| form_vitals | 55 | Vitals snapshots (≤1 per patient on average) |
| forms | 422 | Generic form registry (310 NULL pid) |
| gacl_aco | 42 | Access-control objects (RBAC) |
| gacl_aco_map | 126 | ACO mapping |
| gacl_aco_sections | 11 | ACO sections |
| gacl_acl | 19 | Access-control lists |
| gacl_acl_sections | 2 | ACL sections |
| gacl_aro | 8 | Access-request objects (users/roles) |
| gacl_aro_groups | 7 | Role groups |
| gacl_aro_groups_map | 18 | User→group mapping |
| gacl_groups_aro_map | 8 | Group→ARO mapping |
| gacl_phpgacl | 2 | phpGACL config |
| globals | 324 | OpenEMR runtime config (`OEGlobalsBag` source) |
| groups | 14 | User-group registry |
| **history_data** | **3** | **Social/family/surgical history per patient (only pid 1-3, all longtext columns NULL)** |
| insurance_data | 9 | Patient insurance plans (legacy demo only) |
| insurance_companies | 1 | Insurance carrier table |
| insurance_type_codes | 26 | Insurance type code list |
| ip_tracking | 8 | Failed-login IP tracker |
| issue_types | 15 | Problem-list issue type registry |
| keys | 4 | Crypto / signing keys |
| layout_group_properties | 27 | LBF layout config |
| layout_options | 162 | LBF layout fields |
| lists | 1,201 | Problem/medication/allergy lists (855 NULL/0 pid) |
| lists_touch | 5 | Per-pid list-version timestamps |
| log | 8,914 | Application audit/event log |
| log_comment_encrypt | 6,965 | Encrypted log comments |
| medex_icons | 37 | MedEx icon registry |
| modules | 17 | Module registry |
| module_acl_sections | 17 | Module ACL sections |
| oauth_clients | 111 | OAuth client registry |
| oauth_trusted_user | 100 | Trusted-user OAuth records |
| openemr_module_vars | 19 | Module variables |
| openemr_postcalendar_categories | 15 | Calendar event types |
| openemr_postcalendar_events | 11 | Calendar events |
| patient_access_onsite | 2 | On-site portal access codes |
| patient_data | 40 | Patient demographics |
| patient_portal_menu | 13 | Portal menu items |
| phone_numbers | 1 | Generic phone-number table (legacy demo) |
| prescriptions | 1 | Prescription records (legacy demo) |
| preference_value_sets | 83 | Patient preference value sets |
| registry | 16 | Form registry (built-in form types) |
| rule_action | 24 | CDS rule actions |
| rule_action_item | 21 | CDS rule action items |
| rule_filter | 288 | CDS rule filters |
| rule_reminder | 80 | CDS rule reminders |
| rule_target | 56 | CDS rule targets |
| session_tracker | 1,611 | PHP session tracking |
| standardized_tables_track | 2 | Tracks standardized data updates |
| supported_external_dataloads | 60 | External-dataload module registry |
| track_events | 96 | UI event tracker (kiosk mode) |
| user_settings | 68 | Per-user preferences |
| users | 9 | User accounts |
| users_secure | 7 | User credentials (hashed) |
| uuid_registry | 132 | Internal UUID registry |
| **Reference data (large, read-only catalogs)** | | |
| icd10_dx_order_code | 89,071 | ICD-10 diagnosis codes |
| icd10_gem_dx_10_9 | 81,075 | ICD-10→9 mapping |
| icd10_gem_dx_9_10 | 24,825 | ICD-9→10 mapping |
| icd10_gem_pcs_10_9 | 97,479 | ICD-10 PCS→9 mapping |
| icd10_gem_pcs_9_10 | 70,680 | ICD-9→10 PCS mapping |
| icd10_pcs_order_code | 73,695 | ICD-10 procedure codes |
| icd9_dx_code | 14,964 | ICD-9 diagnosis codes |
| icd9_dx_long_code | 14,641 | ICD-9 long descriptions |
| icd9_sg_code | 3,941 | ICD-9 surgery codes |
| icd9_sg_long_code | 3,991 | ICD-9 surgery long descriptions |
| lang_constants | 8,796 | Translation key registry |
| lang_definitions | 199,880 | Translated string definitions |
| lang_languages | 52 | Supported languages |
| list_options | 4,699 | List dropdown options (race, ethnicity, severity, etc.) |
| uuid_registry | 132 | UUID-to-resource mapping |

## 3. Empty by design (acknowledged, no action)

These tables fill at runtime and being empty is correct on a fresh dev box.

| Table | Reason empty |
|---|---|
| api_log | Fills on every API call — empty because no inbound API traffic since wipe |
| audit_master / audit_details | (Actually populated — listed earlier) |
| chart_tracker | Fills when staff check out a paper chart |
| copilot_chart_audit | Fills when Co-Pilot post-visit writeback is invoked (currently disabled in MVP) |
| copilot_proposal_review | Same as above |
| copilot_session | Fills when a new Co-Pilot session is opened — current build uses a stateless flow, no session rows yet |
| copilot_transcript_event | Fills only with voice-to-text (deferred Flow C) |
| dated_reminders, dated_reminders_link | Internal staff reminders — no clinical demo value |
| direct_message_log | Direct (HISP) messaging log — no DIRECT setup in dev |
| edi_sequences, x12_partners, x12_remote_tracker | EDI / X12 billing — not used in demo |
| email_queue, notification_log, notification_settings | Outbound email queue (Mailpit not wired to OpenEMR mail jobs) |
| esign_signatures, onsite_signatures | E-sign — not used |
| extended_log | Extended audit — only fires when configured |
| jwt_grant_history | OAuth JWT grant ledger — empty until external apps grant |
| login_mfa_registrations | MFA — admin login uses password only |
| medex_outgoing, medex_prefs, medex_recalls | MedEx automated outreach — not configured |
| onetime_auth | One-time auth tokens — fills on demand |
| patient_tracker, patient_tracker_element | Front-desk tracking board — not used |
| payment_gateway_details, payment_processing_audit, payments | Payment processor — not configured |
| recent_patients | Per-user recent-patient cache — empty until users browse charts |
| report_itemized, report_results | Report-cache tables — empty until reports run |
| sequences, gacl_*_seq | Sequence-counter tables — auto-increment uses InnoDB instead |
| verify_email | Email-verification tokens |
| voids | Voided-billing records |
| migrations | Doctrine migration log — empty because copilot tables were created via raw SQL |
| modules_hooks_settings, modules_settings, module_configuration, module_acl_*_settings | Module config — only fills when third-party modules registered |

## 4. Empty because OpenEMR feature unused (flag for v2)

These belong to OpenEMR features not exercised by the Clinical Co-Pilot demo.
Filling them would require turning on the feature, not just inserting rows.

| Table | Feature | Why skipped |
|---|---|---|
| amendments, amendments_history | Patient-record amendments | No amendment workflow in demo |
| benefit_eligibility, eligibility_verification | Insurance eligibility checks | No clearinghouse integration |
| calendar_external | External calendar sync | Not configured |
| ccda, ccda_field_mapping, ccda_table_mapping | C-CDA import/export | Deferred (mentioned in COPILOT_FHIR_RISK_REGISTER) |
| claims | Insurance claims | No billing workflow |
| clinical_notes_documents, clinical_notes_procedure_results | Clinical notes attachments | Notes module not used |
| codes_history | Code-set version history | Internal |
| documents, documents_legal_*, document_template_profiles, categories_to_documents | Document upload/storage | Not used in MVP |
| drugs, drug_inventory, drug_sales, drug_templates | In-house pharmacy / dispensing | Co-Pilot reads `lists.medication` not `drugs` |
| dsi_source_attributes | Decision-support information sources (USCDIv4) | Phase-2 feature |
| erx_narcotics, erx_rx_log, erx_ttl_touch, erx_weno_drugs | eRx (Weno integration) | Not configured |
| export_job | Bulk-data $export jobs | FHIR bulk export not in MVP |
| external_encounters, external_procedures | Imported records from other providers | Not used |
| facility_user_ids | Multi-facility user mapping | Single-facility dev box |
| fee_schedule, prices | Fee schedules | No billing |
| form_care_plan, form_clinical_instructions, form_dictation, form_eye_*, form_groups_encounter, form_group_attendance, form_misc_billing_options, form_observation, form_questionnaire_assessments, form_reviewofs, form_ros, form_taskman, form_vital_details, form_vitals_calculation, form_vitals_calculation_components, form_vitals_calculation_form_vitals | Specialized form types | Co-Pilot reads `form_vitals` and `form_soap` only |
| form_history_sdoh, form_history_sdoh_health_concerns | SDOH forms (Phase-2 USCDIv4) | Captures social determinants — could enrich briefings but separate workflow from `history_data` |
| gacl_axo*, gacl_groups_axo_map, gacl_aro_sections* | Phase-2 RBAC (axo = access expression objects) | Not used in legacy GACL setup |
| gprelations | Patient-relation graph | Not populated |
| icd10_reimbr_dx_9_10, icd10_reimbr_pcs_9_10 | ICD reimbursement rules | Optional reference dataset |
| immunization_observation | VFC observation log | Pairs with `immunizations` (also empty) |
| insurance_numbers | Insurance ID legacy table | Replaced by insurance_data |
| integration_mapping | External-system mapping | Not configured |
| issue_encounter | Problem-encounter mapping | Auto-built when SOAP notes link to lists |
| lang_custom | Custom translations | Default translations only |
| lbf_data, lbt_data | Layout-Based Forms (custom forms) | No custom forms defined |
| lists_medication | Detailed medication-list extension | Co-Pilot reads `lists` not `lists_medication` |
| misc_address_book | Misc address book | No referral providers entered |
| multiple_db | Multi-tenant DB pointer | Single-tenant dev |
| onsite_documents, onsite_mail, onsite_messages, onsite_online, onsite_portal_activity | Patient portal | Portal not exercised |
| openemr_modules | Newer module registry (vs `modules`) | Same as modules_*, not used |
| patient_birthday_alert, patient_care_experience_preferences, patient_history, patient_settings, patient_treatment_intervention_preferences | Phase-2 patient preferences/history | Out of scope for MVP briefing |
| pharmacies | Pharmacy directory | No pharmacy lookups |
| pnotes, onotes, notes | Patient/internal notes | Co-Pilot uses SOAP, not these |
| pro_assessments, questionnaire_repository, questionnaire_response | PROMIS / questionnaires | FHIR Questionnaire support deferred |
| product_registration, product_warehouse | Product inventory | Not used |
| shared_attributes | Cross-resource attributes | Phase-2 |
| syndromic_surveillance | Public-health reporting | Not configured |
| template_users | Per-user template assignments | Not configured |
| therapy_groups, therapy_groups_counselors, therapy_groups_participants, therapy_groups_participant_attendance | Group therapy | Not used |
| transactions | Generic patient transactions | Not used |
| users_facility | User-facility mapping | Single facility |
| uuid_mapping | UUID legacy mapping | Not used |
| valueset, valueset_oid | FHIR ValueSet cache | Not populated |
| version | Schema-version metadata | Not populated (migration tracking handled elsewhere) |

## 5. Empty but COULD fill — Synthea has data, schema is straightforward

These are the high-value targets. Synthea CSVs in `/tmp/synthea/` already
contain matching data; only the seed builder needs extension.

| Table | What it stores | Synthea source | Effort | Demo value |
|---|---|---|---|---|
| **immunizations** | Vaccinations w/ CVX code, manufacturer, lot, date | `immunizations.csv` (CODE=CVX, DESCRIPTION, DATE) | **Small** | **High** — `EvidenceAssembler::fetchImmunizations` is wired into phase-1 briefings; currently silently empty |
| **history_data** | Social hx (tobacco, alcohol, exercise) + family hx (mother/father/siblings, relatives_diabetes/cancer/HTN) | Inferable from `conditions.csv` (e.g. F17.* = tobacco) + `observations.csv` (smoking-status survey CODE=72166-2) | **Medium** — needs a mapper from SNOMED conditions to history_data columns | **High** — phase-1 fetches family + social history; doctors expect "Mother had diabetes" in briefings |
| **procedure_order + procedure_report + procedure_result** | Lab orders & results (with reference range + abnormal flag) | `observations.csv` rows where CATEGORY=laboratory (e.g. HbA1c 4548-4, glucose 2339-0, lipid panel) | **Medium-Large** — three tables to populate, plus join to encounters | **High** — `EvidenceAssembler::fetchProcedures` is wired into phase-1; "patient's last A1c was 8.2%" is exactly what the doctor needs |
| **patient_data.occupation** | Free-text occupation | Not in Synthea — would need static enum (e.g. "Teacher", "Retired") | **Small** | **Medium** — humanizes the briefing header ("60yo retired teacher with…") |
| **patient_data.phone_home, email, race, ethnicity, language** | Demographics rounding | `patients.csv` has RACE, ETHNICITY (FIRST/LAST already used) | **Small** | **Low-Medium** — briefing already uses fname/lname/DOB/sex; phone/email rarely surface in clinical briefings |
| addresses (foreign_id linking) | Patient mailing addresses (separate from `patient_data.street`) | `patients.csv` has ADDRESS, CITY, STATE, ZIP | Small | **Low** — `EvidenceAssembler` reads `patient_data.street` directly, not the `addresses` table |
| insurance_data | Patient insurance plans | `payers.csv` + `payer_transitions.csv` | Medium | **Low** — Co-Pilot is intentionally not a billing tool; insurance has no role in clinical briefing |
| pharmacies + patient_data.pharmacy_id | Preferred pharmacy | Not in Synthea | Small | **Low** — eRx not in MVP |
| care_teams + care_team_member | PCP / specialist roster | `providers.csv` + `organizations.csv` | Medium | **Medium** — could surface "Dr. Lee (PCP), Dr. Patel (Cardiology)" in briefing header, but needs UI work too |
| documents | Imaging reports, scanned records | `imaging_studies.csv` (count, modality) | Large (file storage backend) | **Low** — out of scope; Co-Pilot doesn't read `documents` |
| drug_inventory, drug_sales | In-house dispensing | Not in Synthea | Large | **Zero** — Co-Pilot reads `lists.medication`, not `drugs` |
| prescriptions | Active Rx (separate from problem-list med) | Could derive from `medications.csv` | Medium | **Low** — `lists.type='medication'` already covers the briefing need |

## 6. TOP 5 hackathon-impact recommendations

Ranked by doctor-visible briefing improvement per hour of effort. All five
target the **phase-1 enrichment** the EvidenceAssembler already supports but
which currently degrades silently because the source tables are empty.

### #1 — Seed `immunizations` from Synthea (Small effort, High impact)

`EvidenceAssembler::fetchImmunizations()` (line 837) already reads from this
table and feeds the result into the briefing prompt. Synthea
`immunizations.csv` has CVX-coded vaccinations per patient and is currently
unused.

**Action:** extend `docker/build_synthea_seed.py` to read
`/tmp/synthea/immunizations.csv` and emit:

```sql
INSERT INTO immunizations
  (patient_id, administered_date, cvx_code, note, create_date)
VALUES
  (@pid, '2023-09-12', '140', 'Influenza, seasonal, injectable', NOW());
```

Map columns: PATIENT→patient_id (via @pid), DATE→administered_date,
CODE→cvx_code, DESCRIPTION→note. ~20 lines of Python.

### #2 — Populate `history_data` social-hx fields (Small-Medium, High)

`EvidenceAssembler::fetchSocialHistory()` (line 991) and `fetchFamilyHistory()`
(line 925) read `history_data.tobacco / alcohol / exercise_patterns /
history_mother / relatives_diabetes`, etc. Currently 3 rows exist (pid 1-3),
all with NULL longtext columns.

**Action:** for each Synthea pid, scan `conditions.csv` for SNOMED codes
indicating smoking status and family-hx, plus `observations.csv` LOINC
72166-2 (smoking status survey). Insert one row per patient:

```sql
INSERT INTO history_data
  (pid, date, tobacco, alcohol, exercise_patterns,
   relatives_diabetes, relatives_high_blood_pressure, history_mother)
VALUES
  (@pid, NOW(),
   'Current every day smoker (since 2003)',
   'Social — 2 drinks/week',
   'Sedentary',
   '1',  -- truthy flag for relatives_diabetes
   '1',
   'Type 2 Diabetes, HTN');
```

Effort: ~50 lines mapping SNOMED → field. The format strings should mirror
what OpenEMR's UI writes (these are longtext fields, not enums).

### #3 — Seed lab results into `procedure_order` / `procedure_report` / `procedure_result` (Medium-Large, High)

`EvidenceAssembler::fetchProcedures()` and lab-result fetcher (line 787) join
all three tables. A doctor briefing **cannot** include "HbA1c trend" or "last
LDL" without these.

**Action:** for each Synthea pid, take the last 5 lab-category observations
(Synthea `observations.csv` has CATEGORY column — laboratory rows include
CODE=4548-4 HbA1c, 2339-0 glucose, 2089-1 LDL):

```sql
-- Per lab observation:
INSERT INTO procedure_order
  (provider_id, patient_id, encounter_id, date_ordered,
   order_status, control_id, lab_id)
VALUES (1, @pid, @enc, '2024-08-15', 'complete', 'SYN-LAB-001', 0);
SET @po := LAST_INSERT_ID();

INSERT INTO procedure_report
  (procedure_order_id, date_collected, date_report, report_status)
VALUES (@po, '2024-08-15', '2024-08-15', 'final');
SET @pr := LAST_INSERT_ID();

INSERT INTO procedure_result
  (procedure_report_id, result_data_type, result_code, result_text,
   date, units, result, range, abnormal, result_status)
VALUES (@pr, 'N', '4548-4', 'Hemoglobin A1c',
        '2024-08-15', '%', '8.2', '4.0-5.6', 'high', 'final');
```

Effort: ~80 lines of Python. The win: every diabetic Synthea patient gets a
real A1c trajectory in the briefing — exactly the kind of detail that
demonstrates "the LLM saw real data, not summaries."

### #4 — Backfill `patient_data.race / ethnicity / language` from Synthea (Small, Medium)

`patients.csv` has RACE and ETHNICITY columns; `build_synthea_seed.py`
ignores them. Only 9/40 patients have race set today, 0 have language.

**Action:** add to the existing `INSERT INTO patient_data`:

```sql
UPDATE patient_data
SET race = 'white', ethnicity = 'not_hisp_or_latin', language = 'English'
WHERE pid = @pid;
```

Map Synthea race values (`white`, `black`, `asian`, `native`, `other`) onto
OpenEMR `list_options` for the `race` list (already populated in
`list_options`). Effort: ~10 lines, but care needed to match exact `option_id`
values OpenEMR expects.

### #5 — Set `patient_data.occupation` for Synthea cohort (Small, Medium)

Briefing humanization ("a 67yo retired schoolteacher with…") depends on the
`occupation` field, which is currently 2/40 populated. Synthea doesn't ship
occupations, so generate them deterministically.

**Action:** in `build_synthea_seed.py`, add a per-pid occupation pick from a
small enum (Teacher, Retired, Engineer, Nurse, Construction Worker, Driver,
Accountant, Sales, Homemaker, Student) seeded by hash of patient ID:

```sql
UPDATE patient_data SET occupation = 'Retired teacher' WHERE pid = @pid;
```

Or insert via the existing patient_data INSERT (preferred — no extra
statement). Effort: 15 minutes.

---

### Combined impact estimate

If all 5 are done, every Synthea patient (~30 of 40) will have:
- 3-5 immunizations
- A populated social/family history row
- 3-5 lab results spanning 1-2 years (HbA1c, lipids, glucose)
- Race / ethnicity / language
- Occupation

Result: phase-1 briefings will go from ~5 sections (problems, meds, allergies,
recent vitals, recent SOAP) to ~9 sections (+ immunizations, family history,
social history, lab trends) — exactly what the
`COPILOT_DOCTOR_HELPFULNESS_TODO.md` document calls "the briefing the doctor
actually wants."

### Surprises worth flagging to the team

1. **`copilot_session`, `copilot_chart_audit`, `copilot_proposal_review`,
   `copilot_transcript_event` are all empty.** The Co-Pilot ships with these
   tables but the current MVP flow never writes to them. Either remove the
   migrations or wire up the post-visit chart-writer (currently disabled per
   `PostVisitChartWriter.php` being unused at runtime).

2. **272 of 365 `form_encounter` rows have NULL pid.** These are seed leftover
   from upstream OpenEMR demos and never get cleaned up. Doesn't affect
   briefings (Co-Pilot filters by pid) but does inflate any "encounter count"
   metrics or analytics dashboards.

3. **`history_data` already has 3 rows but every longtext column is NULL.**
   Looks like the schema-migration step inserted shell rows for pid 1-3
   without populating them. Recommendation #2 should `INSERT … ON DUPLICATE
   KEY UPDATE` rather than `INSERT IGNORE`, since the empty rows are
   already there and will block fresh inserts.

4. **The Synthea seed builder treats `medications.STOP` and `allergies.REACTION`
   as "preserve NULL on purpose" to exercise the verifier.** If you fill those
   in, you'll mask MissingTemporalData / MissingReactionDetail rule firings.
   Don't "fix" those NULLs — they're a deliberate test fixture (per the
   docstring in `docker/build_synthea_seed.py`).

5. **No `documents`, no `pnotes`, no `onotes`.** If a future Co-Pilot feature
   wants to ingest scanned records or staff messages, the entire document
   pipeline (file storage backend, document categorization) is bare. Out of
   scope for this hackathon but a v2 blocker.
