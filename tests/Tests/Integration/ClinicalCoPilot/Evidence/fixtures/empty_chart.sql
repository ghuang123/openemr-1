-- empty_chart.sql — Phase 1 parity-rig fixture
--
-- Patient pid=9001. New patient, no encounters, no problems, no labs, no
-- medications, no allergies, no notes, no reminders. Tests the
-- "minimal bundle" path: every list slice is empty, vitals is null,
-- assembled_at is set.
--
-- Expected per-slice counts when assembled by EvidenceAssembler:
--   medications: 0
--   allergies:   0
--   encounters:  0
--   notes:       0
--   problems:    0
--   vitals:      null
--   reminders:   0  (no rules will fire on an empty chart)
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
    9001,
    'Empty',
    'Chart',
    '1990-01-01',
    'Female',
    'COPILOT-FIXTURE-9001',
    UNHEX(REPLACE('00000000-0000-4000-8000-000000009001', '-', ''))
);
