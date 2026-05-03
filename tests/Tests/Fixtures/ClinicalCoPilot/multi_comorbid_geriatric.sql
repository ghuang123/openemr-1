-- multi_comorbid_geriatric.sql — Track 7 #1 token-budget allocator fixture.
--
-- Patient pid=9003. 75-year-old female with the 80th-percentile chart
-- density of geriatric primary care: 12 active problems, 8 active meds (3
-- high-risk), 4 allergies (2 severe), 3 years of vitals, 2 years of labs.
-- See `multi_comorbid_geriatric.profile.json` for the source-of-truth profile
-- and `MultiComorbidGeriatricFixture.php` for the in-memory PHP factory.
--
-- This seed is reserved for the future FHIR-adapter parity test (Track 2);
-- the Track 7 #1 isolated allocator tests use the PHP factory directly.
-- Regenerate via `php tests/Tools/GenerateMultiComorbidFixture.php` if the
-- profile changes.

INSERT INTO patient_data (
    pid, fname, lname, DOB, sex, pubpid, uuid
) VALUES (
    9003, 'Multi', 'Comorbid', '1951-03-15', 'Female', 'COPILOT-FIXTURE-9003',
    UNHEX(REPLACE('00000000-0000-4000-8000-000000009003', '-', ''))
);

-- Encounters (5 most recent).
INSERT INTO form_encounter (pid, encounter, date, reason, facility, provider_id) VALUES
    (9003, 90030001, '2026-04-15 10:00:00', 'Routine follow-up: A1c, BP review', 'Test Facility', 1),
    (9003, 90030002, '2026-02-12 11:00:00', 'Anticoagulation review',            'Test Facility', 1),
    (9003, 90030003, '2025-12-10 09:30:00', 'Knee pain follow-up',               'Test Facility', 1),
    (9003, 90030004, '2025-11-05 15:00:00', 'CKD monitoring',                    'Test Facility', 1),
    (9003, 90030005, '2025-09-20 09:00:00', 'Annual wellness visit',             'Test Facility', 1);

-- Active problems (12).
INSERT INTO lists (pid, type, title, diagnosis, begdate, activity) VALUES
    (9003, 'medical_problem', 'Type 2 diabetes mellitus with diabetic neuropathy', 'ICD10:E11.40', '2008-04-12', 1),
    (9003, 'medical_problem', 'Essential hypertension',                            'ICD10:I10',    '2005-09-03', 1),
    (9003, 'medical_problem', 'Heart failure with preserved ejection fraction',    'ICD10:I50.32', '2018-11-20', 1),
    (9003, 'medical_problem', 'Atrial fibrillation, paroxysmal',                   'ICD10:I48.0',  '2019-02-14', 1),
    (9003, 'medical_problem', 'Chronic kidney disease, stage 3b',                  'ICD10:N18.32', '2020-08-05', 1),
    (9003, 'medical_problem', 'Hyperlipidemia',                                    'ICD10:E78.5',  '2010-03-22', 1),
    (9003, 'medical_problem', 'Bilateral knee osteoarthritis',                     'ICD10:M17.0',  '2015-06-09', 1),
    (9003, 'medical_problem', 'GERD',                                              'ICD10:K21.9',  '2012-01-30', 1),
    (9003, 'medical_problem', 'Hypothyroidism',                                    'ICD10:E03.9',  '2007-05-18', 1),
    (9003, 'medical_problem', 'Major depressive disorder, recurrent',              'ICD10:F33.1',  '2014-10-04', 1),
    (9003, 'medical_problem', 'Open-angle glaucoma, bilateral',                    'ICD10:H40.11', '2017-09-12', 1),
    (9003, 'medical_problem', 'Urge urinary incontinence',                         'ICD10:N39.41', '2021-04-19', 1);

-- Medications (8 active + 2 inactive).
INSERT INTO lists (pid, type, title, begdate, enddate, activity) VALUES
    (9003, 'medication', 'Warfarin sodium 5mg tablet',          '2019-02-20', NULL,         1),
    (9003, 'medication', 'Insulin glargine 100 units/mL',       '2010-06-12', NULL,         1),
    (9003, 'medication', 'Oxycodone 5mg PRN',                   '2018-08-14', NULL,         1),
    (9003, 'medication', 'Metformin 1000mg twice daily',        '2008-04-15', NULL,         1),
    (9003, 'medication', 'Lisinopril 20mg once daily',          '2005-09-10', NULL,         1),
    (9003, 'medication', 'Atorvastatin 40mg once daily',        '2010-04-01', NULL,         1),
    (9003, 'medication', 'Levothyroxine 75 mcg once daily',     '2007-06-05', NULL,         1),
    (9003, 'medication', 'Furosemide 40mg once daily',          '2018-12-01', NULL,         1),
    (9003, 'medication', 'Sertraline 50mg once daily',          '2014-10-10', '2017-08-22', 0),
    (9003, 'medication', 'Hydrochlorothiazide 25mg once daily', '2005-09-03', '2018-11-15', 0);

-- Allergies (2 severe + 1 moderate + 1 mild).
INSERT INTO lists (pid, type, title, begdate, severity_al, reaction) VALUES
    (9003, 'allergy', 'Penicillin',  '1995-04-12', 'severe',   'Anaphylaxis'),
    (9003, 'allergy', 'Sulfa drugs', '1998-08-22', 'severe',   'Stevens-Johnson'),
    (9003, 'allergy', 'Codeine',     '2010-03-15', 'moderate', 'Severe nausea'),
    (9003, 'allergy', 'Latex',       '2015-06-02', 'mild',     'Contact dermatitis');
