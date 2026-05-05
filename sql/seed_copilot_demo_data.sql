-- Clinical Co-Pilot W2 demo seed (V8a) — auto-generated
-- by scripts/generate_w2_fixtures.php. Idempotent: documents
-- rows use INSERT IGNORE (fixed primary keys 30001..30006);
-- copilot_extracted_facts uses INSERT ... ON DUPLICATE KEY UPDATE
-- on the (pdf_hash, prompt_version, doc_type) unique key.
-- Re-run safe — running twice does not duplicate or grow rows.

-- Synthetic data only. Three demo personas:
--   pid 30: Lekisha Bosco (F, 36)
--   pid 37: Cameron Bailey (M, 53)
--   pid 39: Orlando Bergstrom (M, 1)

-- p30-bosco-lipid-panel.pdf (pid=30, doc_type=lab_pdf, sha256=51198d99bc73...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30001, 'file_url', 31407, NOW(), 'file:///copilot-demo-fixtures/p30-bosco-lipid-panel.pdf', 'application/pdf', 1, 30,
    CURDATE(), '51198d99bc731e89b85c38005e25b1f203789c93c59dd858d0504d4f2299bb50', 0, 0, 1, 0,
    'p30-bosco-lipid-panel.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (2, 30001);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    '51198d99bc731e89b85c38005e25b1f203789c93c59dd858d0504d4f2299bb50', 'v1', 'lab_pdf', 30001, 30,
    '{"patient":{"full_name":"Lekisha Bosco","dob":"1990-03-23","sex":"F","mrn":"MRN-DEMO-30","phone":null,"address":null,"citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/patient","quote_or_value":"Lekisha Bosco"}},"panel":{"name":"Lipid Panel — Fasting","loinc_code":"57698-3","lab_name":"NorthStar Clinical Laboratories","accession_id":"NSCL-30-LIP-2026-04-30","report_status":"FINAL","citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/panel","quote_or_value":"Lipid Panel — Fasting"}},"specimen":{"type":"Serum, SST","fasting":true,"collected_date":"2026-04-30T08:30:00+00:00","received_date":null,"citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/specimen","quote_or_value":"2026-04-30"}},"tests":[{"test_name":"LDL Cholesterol","loinc_code":"13457-7","value":142,"unit":"mg/dL","reference_range":"Optimal <100","abnormal_flag":"H","method":"Friedewald","extraction_confidence":0.98,"citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/tests/0/value","quote_or_value":"142"}},{"test_name":"HDL Cholesterol","loinc_code":"2085-9","value":48,"unit":"mg/dL","reference_range":"Female ≥50","abnormal_flag":"L","method":"Direct","extraction_confidence":0.97,"citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/tests/1/value","quote_or_value":"48"}},{"test_name":"Triglycerides","loinc_code":"2571-8","value":165,"unit":"mg/dL","reference_range":"Desirable <150","abnormal_flag":"B","method":null,"extraction_confidence":0.95,"citation":{"source_type":"lab_pdf","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/tests/2/value","quote_or_value":"165"}}],"interpretive_comments":null,"extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"51198d99bc731e89b85c38005e25b1f203789c93c59dd858d0504d4f2299bb50","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 3, 0, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);

-- p30-bosco-intake.pdf (pid=30, doc_type=intake_form, sha256=7c82e6314f64...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30002, 'file_url', 31601, NOW(), 'file:///copilot-demo-fixtures/p30-bosco-intake.pdf', 'application/pdf', 1, 30,
    CURDATE(), '7c82e6314f64f95ff9385f0aad0d929fbe87655013043d04c44192e6691652c3', 0, 0, 1, 0,
    'p30-bosco-intake.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (4, 30002);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    '7c82e6314f64f95ff9385f0aad0d929fbe87655013043d04c44192e6691652c3', 'v1', 'intake_form', 30002, 30,
    '{"demographics":{"full_name":"Lekisha Bosco","dob":"1990-03-23","sex":"F","citation":{"source_type":"intake_form","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/demographics","quote_or_value":"Lekisha Bosco"}},"chief_concern":{"text":"Annual physical, follow-up on borderline cholesterol.","citation":{"source_type":"intake_form","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/chief_concern","quote_or_value":"Annual physical"}},"current_medications":[{"name":"Atorvastatin","dose":"20mg","route_frequency":"PO daily","rxnorm_code":"83367","citation":{"source_type":"intake_form","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/current_medications/0","quote_or_value":"Atorvastatin 20mg"}}],"allergies":[{"substance":"shellfish","reaction":"itchy?","severity":"Unknown","ambiguity_flag":true,"citation":{"source_type":"intake_form","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/allergies/0","quote_or_value":"shellfish?? maybe iodine — itchy?"}}],"family_history":[{"relation":"Mother","condition":"Type 2 Diabetes","status":"Yes (age 60, on metformin)","citation":{"source_type":"intake_form","source_id":"30","page_or_section":"p1","field_or_chunk_id":"/family_history/0","quote_or_value":"Mother — T2DM"}}],"extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"7c82e6314f64f95ff9385f0aad0d929fbe87655013043d04c44192e6691652c3","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 3, 1, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);

-- p37-bailey-cmp.pdf (pid=37, doc_type=lab_pdf, sha256=2ae288a6462c...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30003, 'file_url', 31433, NOW(), 'file:///copilot-demo-fixtures/p37-bailey-cmp.pdf', 'application/pdf', 1, 37,
    CURDATE(), '2ae288a6462c71c39c47232256d2136c883ad8e7592afb9f8545c3be1e2a2a21', 0, 0, 1, 0,
    'p37-bailey-cmp.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (2, 30003);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    '2ae288a6462c71c39c47232256d2136c883ad8e7592afb9f8545c3be1e2a2a21', 'v1', 'lab_pdf', 30003, 37,
    '{"patient":{"full_name":"Cameron Bailey","dob":"1973-06-25","sex":"M","mrn":"MRN-DEMO-37","phone":null,"address":null,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/patient","quote_or_value":"Cameron Bailey"}},"panel":{"name":"Comprehensive Metabolic Panel (CMP)","loinc_code":"24323-8","lab_name":"NorthStar Clinical Laboratories","accession_id":"NSCL-37-CMP-2026-05-02","report_status":"FINAL","citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/panel","quote_or_value":"Comprehensive Metabolic Panel"}},"specimen":{"type":"Serum, plasma","fasting":true,"collected_date":"2026-05-02T07:48:00+00:00","received_date":null,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/specimen","quote_or_value":"2026-05-02"}},"tests":[{"test_name":"Glucose, fasting","loinc_code":"2345-7","value":142,"unit":"mg/dL","reference_range":"70 - 99","abnormal_flag":"H","method":"Hexokinase","extraction_confidence":0.98,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/0/value","quote_or_value":"142"}},{"test_name":"Creatinine","loinc_code":"2160-0","value":1.4,"unit":"mg/dL","reference_range":"0.6 - 1.3","abnormal_flag":"H","method":null,"extraction_confidence":0.96,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/1/value","quote_or_value":"1.4"}},{"test_name":"eGFR","loinc_code":"33914-3","value":52,"unit":"mL/min/1.73m^2","reference_range":"> 60","abnormal_flag":"L","method":null,"extraction_confidence":0.94,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/2/value","quote_or_value":"52"}},{"test_name":"Sodium","loinc_code":"2951-2","value":139,"unit":"mmol/L","reference_range":"136 - 145","abnormal_flag":"N","method":null,"extraction_confidence":0.99,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/3/value","quote_or_value":"139"}},{"test_name":"Potassium","loinc_code":"2823-3","value":4.2,"unit":"mmol/L","reference_range":"3.5 - 5.1","abnormal_flag":"N","method":null,"extraction_confidence":0.99,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/4/value","quote_or_value":"4.2"}},{"test_name":"ALT","loinc_code":"1742-6","value":34,"unit":"U/L","reference_range":"7 - 56","abnormal_flag":"N","method":null,"extraction_confidence":0.97,"citation":{"source_type":"lab_pdf","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/tests/5/value","quote_or_value":"34"}}],"interpretive_comments":null,"extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"2ae288a6462c71c39c47232256d2136c883ad8e7592afb9f8545c3be1e2a2a21","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 6, 0, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);

-- p37-bailey-intake.pdf (pid=37, doc_type=intake_form, sha256=d6ce11f55d86...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30004, 'file_url', 31603, NOW(), 'file:///copilot-demo-fixtures/p37-bailey-intake.pdf', 'application/pdf', 1, 37,
    CURDATE(), 'd6ce11f55d86998108060c5c1401438190cc07a3afee78564977c182027dae95', 0, 0, 1, 0,
    'p37-bailey-intake.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (4, 30004);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    'd6ce11f55d86998108060c5c1401438190cc07a3afee78564977c182027dae95', 'v1', 'intake_form', 30004, 37,
    '{"demographics":{"full_name":"Cameron Bailey","dob":"1973-06-25","sex":"M","citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/demographics","quote_or_value":"Cameron Bailey"}},"chief_concern":{"text":"Annual checkup; pre-diabetes follow-up.","citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/chief_concern","quote_or_value":"Annual checkup"}},"current_medications":[{"name":"Lisinopril","dose":"20mg","route_frequency":"PO daily","rxnorm_code":"29046","citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/current_medications/0","quote_or_value":"Lisinopril 20mg"}},{"name":"Metformin","dose":"500mg","route_frequency":"PO twice daily","rxnorm_code":"6809","citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/current_medications/1","quote_or_value":"Metformin 500mg BID"}}],"allergies":[{"substance":"Penicillin","reaction":"Rash","severity":"Moderate","ambiguity_flag":false,"citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/allergies/0","quote_or_value":"Penicillin — rash"}}],"family_history":[{"relation":"Father","condition":"Coronary Artery Disease","status":"Deceased age 71 (MI)","citation":{"source_type":"intake_form","source_id":"37","page_or_section":"p1","field_or_chunk_id":"/family_history/0","quote_or_value":"Father — CAD"}}],"extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"d6ce11f55d86998108060c5c1401438190cc07a3afee78564977c182027dae95","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 4, 0, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);

-- p39-bergstrom-immunization.pdf (pid=39, doc_type=lab_pdf, sha256=5ad50021273a...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30005, 'file_url', 31522, NOW(), 'file:///copilot-demo-fixtures/p39-bergstrom-immunization.pdf', 'application/pdf', 1, 39,
    CURDATE(), '5ad50021273aedcb1d96884b88b6560f8c412edbe3611ebd243a1e64d25fcb5d', 0, 0, 1, 0,
    'p39-bergstrom-immunization.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (3, 30005);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    '5ad50021273aedcb1d96884b88b6560f8c412edbe3611ebd243a1e64d25fcb5d', 'v1', 'lab_pdf', 30005, 39,
    '{"patient":{"full_name":"Orlando Bergstrom","dob":"2024-04-05","sex":"M","mrn":"MRN-DEMO-39","phone":null,"address":null,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/patient","quote_or_value":"Orlando Bergstrom"}},"panel":{"name":"Pediatric Immunization Record (12-month visit)","loinc_code":null,"lab_name":"Bluebonnet Pediatrics","accession_id":"BBP-39-IMM-2025-04-15","report_status":"FINAL","citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/panel","quote_or_value":"Pediatric Immunization Record"}},"specimen":{"type":null,"fasting":null,"collected_date":"2025-04-15T10:00:00+00:00","received_date":null,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/specimen","quote_or_value":"2025-04-15"}},"tests":[{"test_name":"MMR (Measles, Mumps, Rubella)","loinc_code":null,"value":"1 of 2","unit":"dose","reference_range":"Per ACIP schedule (12-15 mo)","abnormal_flag":"N","method":null,"extraction_confidence":0.96,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/tests/0/value","quote_or_value":"MMR dose 1"}},{"test_name":"Varicella","loinc_code":null,"value":"1 of 2","unit":"dose","reference_range":"Per ACIP schedule (12-15 mo)","abnormal_flag":"N","method":null,"extraction_confidence":0.96,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/tests/1/value","quote_or_value":"Varicella dose 1"}},{"test_name":"Hib (Haemophilus influenzae type b)","loinc_code":null,"value":"4 of 4","unit":"dose","reference_range":"Per ACIP schedule (booster 12-15 mo)","abnormal_flag":"N","method":null,"extraction_confidence":0.95,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/tests/2/value","quote_or_value":"Hib dose 4"}},{"test_name":"Hepatitis A","loinc_code":null,"value":"1 of 2","unit":"dose","reference_range":"Per ACIP schedule (12-23 mo)","abnormal_flag":"N","method":null,"extraction_confidence":0.95,"citation":{"source_type":"lab_pdf","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/tests/3/value","quote_or_value":"HepA dose 1"}}],"interpretive_comments":"All vaccines administered are appropriate for the 12-month well-child visit per ACIP schedule.","extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"5ad50021273aedcb1d96884b88b6560f8c412edbe3611ebd243a1e64d25fcb5d","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 4, 0, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);

-- p39-bergstrom-wellbaby-intake.pdf (pid=39, doc_type=intake_form, sha256=79b5e5b9c840...)
INSERT IGNORE INTO documents (
    id, type, size, date, url, mimetype, owner, foreign_id,
    docdate, hash, list_id, storagemethod, path_depth, encrypted,
    name, deleted
) VALUES (
    30006, 'file_url', 31585, NOW(), 'file:///copilot-demo-fixtures/p39-bergstrom-wellbaby-intake.pdf', 'application/pdf', 1, 39,
    CURDATE(), '79b5e5b9c84010da94cf33d2ebe73a355febf62061706632279b575ae39ae2c0', 0, 0, 1, 0,
    'p39-bergstrom-wellbaby-intake.pdf', 0
);

INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (4, 30006);

INSERT INTO copilot_extracted_facts (
    pdf_hash, prompt_version, doc_type, document_id, pid,
    extracted_json, model_id, input_tokens, output_tokens,
    cost_usd, fact_count, has_ambiguity, extracted_at
) VALUES (
    '79b5e5b9c84010da94cf33d2ebe73a355febf62061706632279b575ae39ae2c0', 'v1', 'intake_form', 30006, 39,
    '{"demographics":{"full_name":"Orlando Bergstrom","dob":"2024-04-05","sex":"M","citation":{"source_type":"intake_form","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/demographics","quote_or_value":"Orlando Bergstrom"}},"chief_concern":{"text":"12-month well-baby check. Parent reports normal feeding and sleep; pulling-to-stand emerging.","citation":{"source_type":"intake_form","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/chief_concern","quote_or_value":"12-month well-baby check"}},"current_medications":[{"name":"Vitamin D3","dose":"400 IU","route_frequency":"PO daily","rxnorm_code":null,"citation":{"source_type":"intake_form","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/current_medications/0","quote_or_value":"Vitamin D3 400 IU"}}],"allergies":[{"substance":"NKDA","reaction":null,"severity":null,"ambiguity_flag":false,"snomed_code":"409137002","citation":{"source_type":"intake_form","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/allergies/0","quote_or_value":"No known drug allergies"}}],"family_history":[{"relation":"Mother","condition":"Asthma","status":"Yes (childhood-onset, controlled)","citation":{"source_type":"intake_form","source_id":"39","page_or_section":"p1","field_or_chunk_id":"/family_history/0","quote_or_value":"Mother — asthma"}}],"extraction_metadata":{"model":"seed-fixture-v1","prompt_version":"v1","extracted_at":"2026-05-04T20:00:00+00:00","source_doc_hash":"79b5e5b9c84010da94cf33d2ebe73a355febf62061706632279b575ae39ae2c0","ocr_crosscheck_status":null}}', 'seed-fixture-v1', 0, 0,
    0, 3, 0, UTC_TIMESTAMP()
) ON DUPLICATE KEY UPDATE
    document_id    = VALUES(document_id),
    pid            = VALUES(pid),
    extracted_json = VALUES(extracted_json),
    model_id       = VALUES(model_id),
    fact_count     = VALUES(fact_count),
    has_ambiguity  = VALUES(has_ambiguity),
    extracted_at   = VALUES(extracted_at);
