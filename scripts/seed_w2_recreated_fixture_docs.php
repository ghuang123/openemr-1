<?php

/**
 * Seeds the recreated Week 2 fixture PDFs into the local OpenEMR database.
 *
 * Synthetic test data only. This mirrors sql/seed_copilot_demo_data.sql:
 * patient rows, document rows, category links, and approved extracted facts.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$sourceDir = $root . '/output/pdf/w2-recreated-download-fixtures';
$targetDir = $root . '/sites/default/documents/w2-recreated-download-fixtures';

if (!is_dir($sourceDir)) {
    fwrite(STDERR, "Missing source PDF directory: {$sourceDir}\n");
    exit(1);
}
if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
    fwrite(STDERR, "Unable to create target directory: {$targetDir}\n");
    exit(1);
}

$pdo = new PDO(
    'mysql:host=mysql;dbname=openemr;charset=utf8mb4',
    'openemr',
    'openemr',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ],
);

function cite(string $docType, int $docId, string $field, string $quote, string $section = 'p1'): array
{
    return [
        'source_type' => $docType,
        'source_id' => (string) $docId,
        'page_or_section' => $section,
        'field_or_chunk_id' => $field,
        'quote_or_value' => $quote,
    ];
}

function metadata(string $hash): array
{
    return [
        'model' => 'seed-fixture-approved-v1',
        'prompt_version' => 'v1.1',
        'extracted_at' => gmdate('c'),
        'source_doc_hash' => $hash,
        'ocr_crosscheck_status' => 'skipped',
    ];
}

function patientPayload(array $patient, int $docId, string $docType): array
{
    return [
        'full_name' => $patient['full_name'],
        'dob' => $patient['dob'],
        'sex' => $patient['sex_code'],
        'mrn' => $patient['mrn'],
        'phone' => $patient['phone'],
        'address' => $patient['address'],
        'citation' => cite($docType, $docId, $docType === 'lab_pdf' ? '/patient' : '/demographics', $patient['full_name']),
    ];
}

function testRow(
    string $name,
    ?string $loinc,
    int|float|string $value,
    string $unit,
    string $reference,
    string $flag,
    int $index,
    int $docId,
    ?string $method = null,
): array {
    return [
        'test_name' => $name,
        'loinc_code' => $loinc,
        'value' => $value,
        'unit' => $unit,
        'reference_range' => $reference,
        'abnormal_flag' => $flag,
        'method' => $method,
        'extraction_confidence' => 0.99,
        'citation' => cite('lab_pdf', $docId, "/tests/{$index}/value", (string) $value, 'p1 Result Table'),
    ];
}

function med(string $name, ?string $dose, ?string $freq, ?string $rxnorm, int $index, int $docId, ?string $reason = null): array
{
    return [
        'name' => $name,
        'dose' => $dose,
        'route_frequency' => $freq,
        'started' => null,
        'rxnorm_code' => $rxnorm,
        'reason' => $reason,
        'citation' => cite('intake_form', $docId, "/current_medications/{$index}", $name, 'p1 Current Medications'),
    ];
}

function allergy(string $substance, ?string $reaction, ?string $severity, ?string $snomed, int $index, int $docId, bool $ambiguous = false): array
{
    return [
        'substance' => $substance,
        'reaction' => $reaction,
        'severity' => $severity,
        'snomed_code' => $snomed,
        'ambiguity_flag' => $ambiguous,
        'citation' => cite('intake_form', $docId, "/allergies/{$index}", $substance, 'p1 Allergies'),
    ];
}

function problem(string $condition, ?string $icd10, ?string $onset, int $index, int $docId): array
{
    return [
        'condition' => $condition,
        'icd10_code' => $icd10,
        'snomed_code' => null,
        'onset' => $onset,
        'status' => 'Active',
        'citation' => cite('intake_form', $docId, "/active_problems/{$index}", $condition, 'p1 Problem List'),
    ];
}

function family(string $relation, string $condition, ?int $onsetAge, int $index, int $docId, ?string $status = null): array
{
    return [
        'relation' => $relation,
        'condition' => $condition,
        'snomed_code' => null,
        'onset_age' => $onsetAge,
        'status' => $status,
        'citation' => cite('intake_form', $docId, "/family_history/{$index}", "{$relation} - {$condition}", 'p1 Family History'),
    ];
}

$patients = [
    'chen' => [
        'preferred_pid' => 41,
        'fname' => 'Margaret',
        'lname' => 'Chen',
        'full_name' => 'Margaret Chen',
        'dob' => '1967-08-14',
        'sex' => 'Female',
        'sex_code' => 'F',
        'pubpid' => 'SYN-W2-CHEN',
        'mrn' => 'MRN-2026-04481',
        'phone' => '(510) 555-0138',
        'address' => 'Berkeley, CA',
    ],
    'whitaker' => [
        'preferred_pid' => 42,
        'fname' => 'James',
        'lname' => 'Whitaker',
        'full_name' => 'James Whitaker',
        'dob' => '1958-11-03',
        'sex' => 'Male',
        'sex_code' => 'M',
        'pubpid' => 'SYN-W2-WHITAKER',
        'mrn' => 'MRN-2026-04482',
        'phone' => '(505) 555-0119',
        'address' => 'Albuquerque, NM',
    ],
    'reyes' => [
        'preferred_pid' => 43,
        'fname' => 'Sofia',
        'lname' => 'Reyes',
        'full_name' => 'Sofia Reyes',
        'dob' => '1983-12-19',
        'sex' => 'Female',
        'sex_code' => 'F',
        'pubpid' => 'SYN-W2-REYES',
        'mrn' => 'MRN-2026-04503',
        'phone' => '(512) 555-0177',
        'address' => 'Austin, TX',
    ],
    'kowalski' => [
        'preferred_pid' => 44,
        'fname' => 'Robert',
        'lname' => 'Kowalski',
        'full_name' => 'Robert Kowalski',
        'dob' => '1971-06-08',
        'sex' => 'Male',
        'sex_code' => 'M',
        'pubpid' => 'SYN-W2-KOWALSKI',
        'mrn' => 'MRN-2026-04518',
        'phone' => '(312) 555-0142',
        'address' => 'Chicago, IL',
    ],
];

$docs = [
    [
        'doc_id' => 31001,
        'patient' => 'chen',
        'filename' => 'p01-chen-lipid-panel.pdf',
        'doc_type' => 'lab_pdf',
        'category_id' => 2,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'patient' => patientPayload($p, $docId, 'lab_pdf'),
                'panel' => [
                    'name' => 'Lipid Panel with Direct LDL',
                    'loinc_code' => '57698-3',
                    'lab_name' => 'Pacific Diagnostics Lab',
                    'accession_id' => 'PDX-26041815',
                    'report_status' => 'FINAL',
                    'citation' => cite('lab_pdf', $docId, '/panel', 'Lipid Panel with Direct LDL'),
                ],
                'specimen' => [
                    'type' => 'Serum, SST',
                    'fasting' => true,
                    'collected_date' => '2026-04-18T08:15:00+00:00',
                    'received_date' => null,
                    'citation' => cite('lab_pdf', $docId, '/specimen', '2026-04-18'),
                ],
                'tests' => [
                    testRow('Cholesterol, Total', '2093-3', 232, 'mg/dL', 'Desirable <200', 'H', 0, $docId, 'Enzymatic colorimetric'),
                    testRow('HDL Cholesterol', '2085-9', 48, 'mg/dL', 'Female >=50', 'L', 1, $docId, 'Direct homogeneous'),
                    testRow('LDL Cholesterol, Calculated', '13457-7', 158, 'mg/dL', 'Optimal <100', 'H', 2, $docId, 'Friedewald'),
                    testRow('Triglycerides', '2571-8', 178, 'mg/dL', 'Normal <150', 'H', 3, $docId, 'Enzymatic GPO-PAP'),
                    testRow('Non-HDL Cholesterol', null, 184, 'mg/dL', 'Goal <130', 'H', 4, $docId, 'Calculated'),
                ],
                'interpretive_comments' => 'Multiple lipid abnormalities consistent with mixed dyslipidemia.',
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31002,
        'patient' => 'chen',
        'filename' => 'p01-chen-intake.pdf',
        'doc_type' => 'intake_form',
        'category_id' => 4,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'demographics' => patientPayload($p, $docId, 'intake_form'),
                'chief_concern' => [
                    'text' => 'Tired during the day, mild chest tightness when walking uphill the past 3 weeks.',
                    'citation' => cite('intake_form', $docId, '/chief_concern', 'Tired during the day'),
                ],
                'active_problems' => [
                    problem('Hypertension', 'I10', '2018', 0, $docId),
                    problem('Type 2 diabetes mellitus', 'E11.9', '2020', 1, $docId),
                    problem('Hyperlipidemia', 'E78.5', '2022', 2, $docId),
                ],
                'current_medications' => [
                    med('Lisinopril', '10 mg', 'PO daily', '314076', 0, $docId, 'High blood pressure'),
                    med('Metformin', '500 mg', 'PO twice daily', '860975', 1, $docId, 'Type 2 diabetes'),
                    med('Atorvastatin', '20 mg', 'PO at bedtime', '617310', 2, $docId, 'Hyperlipidemia'),
                    med('Aspirin', '81 mg', 'PO daily', '243670', 3, $docId, 'Cardio prevention'),
                ],
                'allergies' => [
                    allergy('Penicillin', 'Hives', 'Moderate', '91936005', 0, $docId),
                ],
                'family_history' => [
                    family('Father', 'Myocardial infarction', 61, 0, $docId, 'Deceased age 72'),
                    family('Mother', 'Type 2 diabetes mellitus', 55, 1, $docId, 'Living'),
                    family('Brother', 'Essential hypertension', 50, 2, $docId, 'Living'),
                ],
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31003,
        'patient' => 'whitaker',
        'filename' => 'p02-whitaker-cbc.pdf',
        'doc_type' => 'lab_pdf',
        'category_id' => 2,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'patient' => patientPayload($p, $docId, 'lab_pdf'),
                'panel' => [
                    'name' => 'CBC with Differential',
                    'loinc_code' => '58410-2',
                    'lab_name' => 'Desert Southwest Reference Lab',
                    'accession_id' => 'DSW-26042103',
                    'report_status' => 'FINAL',
                    'citation' => cite('lab_pdf', $docId, '/panel', 'CBC with Differential'),
                ],
                'specimen' => [
                    'type' => 'Whole blood, EDTA',
                    'fasting' => false,
                    'collected_date' => '2026-04-21T08:20:00+00:00',
                    'received_date' => null,
                    'citation' => cite('lab_pdf', $docId, '/specimen', '2026-04-21'),
                ],
                'tests' => [
                    testRow('WBC', '6690-2', 5.4, '10^3/uL', '3.4 - 9.6', 'N', 0, $docId, 'Automated'),
                    testRow('RBC', '789-8', 3.78, '10^6/uL', '4.35 - 5.65', 'L', 1, $docId, 'Automated'),
                    testRow('Hemoglobin', '718-7', 11.1, 'g/dL', '13.2 - 16.6', 'L', 2, $docId, 'Spectrophotometric'),
                    testRow('Hematocrit', '4544-3', 33.5, '%', '38.3 - 48.6', 'L', 3, $docId, 'Calculated'),
                    testRow('Platelets', '777-3', 248, '10^3/uL', '135 - 317', 'N', 4, $docId, 'Automated'),
                ],
                'interpretive_comments' => 'Mild normocytic anemia; WBC and platelets within range.',
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31004,
        'patient' => 'whitaker',
        'filename' => 'p02-whitaker-intake.pdf',
        'doc_type' => 'intake_form',
        'category_id' => 4,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'demographics' => patientPayload($p, $docId, 'intake_form'),
                'chief_concern' => [
                    'text' => 'Fatigue and one episode of dizziness while gardening last week.',
                    'citation' => cite('intake_form', $docId, '/chief_concern', 'Fatigue and one episode of dizziness'),
                ],
                'active_problems' => [
                    problem('Atrial fibrillation', 'I48.91', '2022', 0, $docId),
                    problem('Benign prostatic hyperplasia', 'N40.0', '2019', 1, $docId),
                    problem('Hyperlipidemia', 'E78.5', '2020', 2, $docId),
                ],
                'current_medications' => [
                    med('Apixaban', '5 mg', 'PO twice daily', '1364445', 0, $docId, 'Atrial fibrillation'),
                    med('Tamsulosin', '0.4 mg', 'PO daily', '863669', 1, $docId, 'BPH'),
                    med('Atorvastatin', '40 mg', 'PO at bedtime', '617311', 2, $docId, 'Cholesterol'),
                ],
                'allergies' => [
                    allergy('NKDA', 'No known drug allergies', null, '409137002', 0, $docId),
                ],
                'family_history' => [
                    family('Father', 'Stroke', 70, 0, $docId, 'Deceased age 78'),
                    family('Mother', 'None reported', null, 1, $docId, 'Deceased age 81'),
                ],
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31005,
        'patient' => 'reyes',
        'filename' => 'p03-reyes-hba1c.pdf',
        'doc_type' => 'lab_pdf',
        'category_id' => 2,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'patient' => patientPayload($p, $docId, 'lab_pdf'),
                'panel' => [
                    'name' => 'HbA1c and Diabetes Monitoring',
                    'loinc_code' => '4548-4',
                    'lab_name' => 'Lone Star Laboratories',
                    'accession_id' => 'LSL-26041807',
                    'report_status' => 'FINAL',
                    'citation' => cite('lab_pdf', $docId, '/panel', 'HbA1c and Diabetes Monitoring'),
                ],
                'specimen' => [
                    'type' => 'Whole blood and serum SST',
                    'fasting' => true,
                    'collected_date' => '2026-04-18T08:30:00+00:00',
                    'received_date' => null,
                    'citation' => cite('lab_pdf', $docId, '/specimen', '2026-04-18 08:30 CT'),
                ],
                'tests' => [
                    testRow('Hemoglobin A1c', '4548-4', 8.2, '%', '<5.7 normal; >=6.5 diabetes', 'H', 0, $docId, null),
                    testRow('Fasting Glucose', '1558-6', 152, 'mg/dL', '70 - 99 fasting', 'H', 1, $docId, null),
                    testRow('eGFR (MDRD)', '33914-3', 88, 'mL/min/1.73m2', '>=60', 'N', 2, $docId, null),
                ],
                'interpretive_comments' => 'HbA1c indicates uncontrolled type 2 diabetes; fasting glucose elevated.',
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31006,
        'patient' => 'reyes',
        'filename' => 'p03-reyes-intake.pdf',
        'doc_type' => 'intake_form',
        'category_id' => 4,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'demographics' => patientPayload($p, $docId, 'intake_form'),
                'chief_concern' => [
                    'text' => 'Blurry vision right eye and numbness in toes for about 3 weeks.',
                    'citation' => cite('intake_form', $docId, '/chief_concern', 'blurry vision R eye + numbness in toes'),
                ],
                'active_problems' => [
                    problem('Type 2 diabetes', 'E11.9', '2021', 0, $docId),
                    problem('Mild depression', 'F33.0', '2022', 1, $docId),
                ],
                'current_medications' => [
                    med('Metformin', '1000 mg', 'BID', null, 0, $docId, 'Diabetes'),
                    med('Ozempic', '1 mg', 'SQ weekly', null, 1, $docId, 'Diabetes'),
                    med('Sertraline', '50 mg', 'daily', null, 2, $docId, 'Mood'),
                ],
                'allergies' => [
                    allergy('Ibuprofen', 'GI bleed', 'Severe', '74474003', 0, $docId),
                ],
                'family_history' => [
                    family('Mother', 'Type 2 diabetes', 49, 0, $docId, 'Alive'),
                    family('Sister', 'Gestational diabetes', null, 1, $docId, 'Alive'),
                ],
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31007,
        'patient' => 'kowalski',
        'filename' => 'p04-kowalski-cmp.pdf',
        'doc_type' => 'lab_pdf',
        'category_id' => 2,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'patient' => patientPayload($p, $docId, 'lab_pdf'),
                'panel' => [
                    'name' => 'Comprehensive Metabolic Panel',
                    'loinc_code' => '24323-8',
                    'lab_name' => 'North Side Hospital Lab',
                    'accession_id' => 'NSL-26041521',
                    'report_status' => 'FINAL',
                    'citation' => cite('lab_pdf', $docId, '/panel', 'Comprehensive Metabolic Panel'),
                ],
                'specimen' => [
                    'type' => 'Serum',
                    'fasting' => false,
                    'collected_date' => '2026-04-15T22:14:00+00:00',
                    'received_date' => null,
                    'citation' => cite('lab_pdf', $docId, '/specimen', '2026-04-15'),
                ],
                'tests' => [
                    testRow('Glucose', '2345-7', 108, 'mg/dL', '70 - 99', 'H', 0, $docId, 'Hexokinase'),
                    testRow('BUN', '3094-0', 28, 'mg/dL', '8 - 24', 'H', 1, $docId, 'Urease'),
                    testRow('Creatinine', '2160-0', 1.4, 'mg/dL', '0.74 - 1.35', 'H', 2, $docId, 'Enzymatic'),
                    testRow('eGFR (MDRD)', '33914-3', 62, 'mL/min/1.73m2', '>=90 normal; 60-89 stage 2', 'L', 3, $docId, 'Calculated'),
                    testRow('Potassium', '2823-3', 3.3, 'mmol/L', '3.6 - 5.2', 'L', 4, $docId, 'ISE'),
                    testRow('ALT (SGPT)', '1742-6', 56, 'U/L', '7 - 45', 'H', 5, $docId, 'IFCC'),
                    testRow('AST (SGOT)', '1920-8', 48, 'U/L', '8 - 40', 'H', 6, $docId, 'IFCC'),
                ],
                'interpretive_comments' => 'Mild transaminitis, mild renal insufficiency, and mild hypokalemia.',
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
    [
        'doc_id' => 31008,
        'patient' => 'kowalski',
        'filename' => 'p04-kowalski-intake.pdf',
        'doc_type' => 'intake_form',
        'category_id' => 4,
        'payload' => function (array $p, int $docId, string $hash): array {
            return [
                'demographics' => patientPayload($p, $docId, 'intake_form'),
                'chief_concern' => [
                    'text' => 'RUQ pain x 2 days. Mild nausea. No vomiting. Worse after eating.',
                    'citation' => cite('intake_form', $docId, '/chief_concern', 'RUQ pain x 2 days'),
                ],
                'active_problems' => [
                    problem('Hypertension', 'I10', '2018', 0, $docId),
                    problem('Hyperlipidemia', 'E78.5', '2018', 1, $docId),
                    problem('Alcohol use disorder', 'F10.21', '2014', 2, $docId),
                ],
                'current_medications' => [
                    med('Lisinopril', '20 mg', 'PO daily', null, 0, $docId, 'HTN'),
                    med('Atorvastatin', '40 mg', 'QHS', null, 1, $docId, 'Cholesterol'),
                    med('Multivitamin', '1 tab', 'daily', null, 2, $docId, 'General health'),
                ],
                'allergies' => [
                    allergy('Codeine', 'Nausea', 'Mild', '422587007', 0, $docId),
                ],
                'family_history' => [
                    family('Father', 'HTN; MI', 65, 0, $docId, 'Alive'),
                    family('Brother', 'Type 2 diabetes', 50, 1, $docId, 'Alive'),
                ],
                'extraction_metadata' => metadata($hash),
            ];
        },
    ],
];

$selectPatient = $pdo->prepare(
    'SELECT pid FROM patient_data WHERE fname = ? AND lname = ? AND DOB = ? LIMIT 1',
);
$pidTaken = $pdo->prepare('SELECT 1 FROM patient_data WHERE pid = ? LIMIT 1');
$insertPatient = $pdo->prepare(
    'INSERT INTO patient_data (pid, fname, lname, DOB, sex, pubpid, date, regdate) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
);
$maxPid = static function () use ($pdo): int {
    return (int) $pdo->query('SELECT COALESCE(MAX(pid), 0) FROM patient_data')->fetchColumn();
};

foreach ($patients as $key => &$patient) {
    $selectPatient->execute([$patient['fname'], $patient['lname'], $patient['dob']]);
    $existingPid = $selectPatient->fetchColumn();
    if ($existingPid !== false) {
        $patient['pid'] = (int) $existingPid;
        continue;
    }

    $candidate = (int) $patient['preferred_pid'];
    $pidTaken->execute([$candidate]);
    if ($pidTaken->fetchColumn() !== false) {
        $candidate = $maxPid() + 1;
    }
    $insertPatient->execute([
        $candidate,
        $patient['fname'],
        $patient['lname'],
        $patient['dob'],
        $patient['sex'],
        $patient['pubpid'],
    ]);
    $patient['pid'] = $candidate;
}
unset($patient);

$insertDocument = $pdo->prepare(
    'INSERT INTO documents (id, type, size, date, url, mimetype, owner, revision, foreign_id, docdate, hash, list_id, storagemethod, path_depth, encrypted, name, deleted)'
    . ' VALUES (?, "file_url", ?, NOW(), ?, "application/pdf", 1, NOW(), ?, CURDATE(), ?, 0, 0, 1, 0, ?, 0)'
    . ' ON DUPLICATE KEY UPDATE size = VALUES(size), date = NOW(), url = VALUES(url), mimetype = VALUES(mimetype),'
    . ' owner = VALUES(owner), foreign_id = VALUES(foreign_id), hash = VALUES(hash), name = VALUES(name), deleted = 0',
);
$insertCategory = $pdo->prepare(
    'INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES (?, ?)',
);
$insertFacts = $pdo->prepare(
    'INSERT INTO copilot_extracted_facts (pdf_hash, prompt_version, doc_type, document_id, pid, extracted_json, model_id, input_tokens, output_tokens, cost_usd, fact_count, has_ambiguity, extracted_at)'
    . ' VALUES (?, "v1.1", ?, ?, ?, ?, "seed-fixture-approved-v1", 0, 0, 0, ?, ?, UTC_TIMESTAMP())'
    . ' ON DUPLICATE KEY UPDATE document_id = VALUES(document_id), pid = VALUES(pid), extracted_json = VALUES(extracted_json),'
    . ' model_id = VALUES(model_id), fact_count = VALUES(fact_count), has_ambiguity = VALUES(has_ambiguity), extracted_at = UTC_TIMESTAMP()',
);

$results = [];
foreach ($docs as $doc) {
    $src = $sourceDir . '/' . $doc['filename'];
    $dst = $targetDir . '/' . $doc['filename'];
    if (!is_file($src)) {
        throw new RuntimeException("Missing source file: {$src}");
    }
    if (!copy($src, $dst)) {
        throw new RuntimeException("Copy failed: {$src} -> {$dst}");
    }
    chmod($dst, 0664);

    $hash = hash_file('sha256', $dst);
    if (!is_string($hash)) {
        throw new RuntimeException("Unable to hash: {$dst}");
    }
    $patient = $patients[$doc['patient']];
    $payload = $doc['payload']($patient, (int) $doc['doc_id'], $hash);
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException("JSON encode failed for {$doc['filename']}");
    }
    $factCount = $doc['doc_type'] === 'lab_pdf'
        ? count($payload['tests'])
        : count($payload['current_medications']) + count($payload['allergies']) + count($payload['active_problems'] ?? []) + count($payload['family_history']);
    $hasAmbiguity = 0;
    foreach (($payload['allergies'] ?? []) as $row) {
        $hasAmbiguity = $hasAmbiguity || !empty($row['ambiguity_flag']);
    }

    $url = 'file:///w2-recreated-download-fixtures/' . $doc['filename'];
    $insertDocument->execute([(int) $doc['doc_id'], filesize($dst), $url, (int) $patient['pid'], $hash, $doc['filename']]);
    $insertCategory->execute([(int) $doc['category_id'], (int) $doc['doc_id']]);
    $insertFacts->execute([$hash, $doc['doc_type'], (int) $doc['doc_id'], (int) $patient['pid'], $json, $factCount, $hasAmbiguity ? 1 : 0]);

    $results[] = [
        'pid' => (int) $patient['pid'],
        'patient' => $patient['full_name'],
        'doc_id' => (int) $doc['doc_id'],
        'doc_type' => $doc['doc_type'],
        'filename' => $doc['filename'],
        'hash' => $hash,
        'fact_count' => $factCount,
    ];
}

echo json_encode([
    'ok' => true,
    'target_dir' => $targetDir,
    'patients' => array_map(
        static fn (array $p): array => ['pid' => $p['pid'], 'name' => $p['full_name'], 'dob' => $p['dob']],
        $patients,
    ),
    'documents' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
