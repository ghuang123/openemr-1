-- simple_acute.sql — Phase 1 parity-rig fixture
--
-- Patient pid=9002. One encounter, one acute problem (URI, ICD-10 J06.9),
-- one active medication (amoxicillin), no labs, no allergies, no vitals.
-- Tests the narrow normal path: a freshly-presenting acute case with the
-- minimum non-empty chart slices a briefing would care about.
--
-- Expected per-slice counts when assembled by EvidenceAssembler:
--   medications: 1   (amoxicillin)
--   allergies:   0
--   encounters:  1   (today)
--   notes:       0
--   problems:    1   (acute URI)
--   vitals:      null
--   reminders:   0   (no chronic-care rules fire on a same-day acute visit)
--   labs:        0

INSERT INTO patient_data (
    pid,
    fname,
    lname,
    DOB,
    sex,
    pubpid,
    uuid
) VALUES (
    9002,
    'Simple',
    'Acute',
    '1985-06-15',
    'Male',
    'COPILOT-FIXTURE-9002',
    UNHEX(REPLACE('00000000-0000-4000-8000-000000009002', '-', ''))
);

INSERT INTO form_encounter (
    pid,
    encounter,
    date,
    reason,
    facility,
    provider_id
) VALUES (
    9002,
    90020001,
    CURDATE(),
    'Sore throat, fever for 2 days',
    'Test Facility',
    1
);

INSERT INTO lists (
    pid,
    type,
    title,
    diagnosis,
    begdate,
    activity
) VALUES (
    9002,
    'medical_problem',
    'Acute upper respiratory infection',
    'ICD10:J06.9',
    CURDATE(),
    1
);

INSERT INTO lists (
    pid,
    type,
    title,
    begdate,
    activity
) VALUES (
    9002,
    'medication',
    'Amoxicillin 500mg',
    CURDATE(),
    1
);
