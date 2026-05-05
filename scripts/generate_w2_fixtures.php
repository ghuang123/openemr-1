<?php

/**
 * W2 demo fixture generator (V8a)
 *
 * Generates 6 synthetic demo PDFs for 3 demo patients (pid 30, 37, 39) AND
 * writes a paired idempotent seed-SQL file at `sql/seed_copilot_demo_data.sql`
 * that loads:
 *   - 6 rows into `documents` (one per PDF, foreign_id = patient pid)
 *   - 6 rows into `copilot_extracted_facts` keyed by SHA-256(pdf_bytes)
 *
 * The extracted-facts JSON payloads are lifted (and parameterized) from the
 * already schema-validated test payloads in
 * tests/Tests/Isolated/ClinicalCoPilot/W2/IntakeExtractorTest.php so they
 * round-trip against `schemas/lab_pdf.json` and `schemas/intake_form.json`
 * without any live LLM call. `model_id = 'seed-fixture-v1'` distinguishes
 * seeded rows from real extractions.
 *
 * SAFE: pure synthetic data — no real PHI. Patient names match three demo
 * personas already in the OpenEMR demo DB (Lekisha Bosco / Cameron Bailey /
 * Orlando Bergstrom).
 *
 * Usage (inside docker dev container):
 *   docker compose exec openemr \
 *     php /var/www/localhost/htdocs/openemr/scripts/generate_w2_fixtures.php
 *
 * Usage (host, with mPDF available via vendor/):
 *   php scripts/generate_w2_fixtures.php
 *
 * Output:
 *   tests/eval/fixtures/demo/p30-bosco-lipid-panel.pdf
 *   tests/eval/fixtures/demo/p30-bosco-intake.pdf
 *   tests/eval/fixtures/demo/p37-bailey-cmp.pdf
 *   tests/eval/fixtures/demo/p37-bailey-intake.pdf
 *   tests/eval/fixtures/demo/p39-bergstrom-immunization.pdf
 *   tests/eval/fixtures/demo/p39-bergstrom-wellbaby-intake.pdf
 *   sql/seed_copilot_demo_data.sql
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang (with Claude Code)
 * @copyright Copyright (c) 2026 Grace Huang
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GPL-3.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Mpdf\Mpdf;

const REPO_ROOT      = __DIR__ . '/..';
const DEMO_DIR       = REPO_ROOT . '/tests/eval/fixtures/demo';
const SEED_SQL_PATH  = REPO_ROOT . '/sql/seed_copilot_demo_data.sql';
const PROMPT_VERSION = 'v1';
const SEED_MODEL_ID  = 'seed-fixture-v1';
const EXTRACTED_AT   = '2026-05-04T20:00:00+00:00';

if (!is_dir(DEMO_DIR)) {
    mkdir(DEMO_DIR, 0755, true);
    echo 'Created ' . DEMO_DIR . "\n";
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function newPdf(string $title): Mpdf
{
    $pdf = new Mpdf([
        'mode'          => 'utf-8',
        'format'        => 'Letter',
        'margin_left'   => 15,
        'margin_right'  => 15,
        'margin_top'    => 15,
        'margin_bottom' => 15,
    ]);
    $pdf->SetTitle($title);
    $pdf->SetAuthor('Synthetic Data — W2 Demo Seed');
    return $pdf;
}

/**
 * @return array{
 *     source_type: string,
 *     source_id: string,
 *     page_or_section: string,
 *     field_or_chunk_id: string,
 *     quote_or_value: string,
 * }
 */
function cite(string $type, string $id, string $page, string $field, string $quote): array
{
    return [
        'source_type'       => $type,
        'source_id'         => $id,
        'page_or_section'   => $page,
        'field_or_chunk_id' => $field,
        'quote_or_value'    => $quote,
    ];
}

function sqlEscape(string $value): string
{
    // Single-quote escape for INSERT statements. UTF-8 safe; no other
    // metacharacters used in this seed.
    return str_replace(["\\", "'"], ["\\\\", "''"], $value);
}

// ---------------------------------------------------------------------------
// Demo patient registry
// ---------------------------------------------------------------------------

/**
 * @var list<array{
 *   pid: int,
 *   filename: string,
 *   doc_type: string,
 *   category_id: int,
 *   pdf_title: string,
 *   pdf_html_builder: callable(): string,
 *   payload_builder: callable(string): array<string, mixed>
 * }> $docs
 */
$docs = [];

// ---------------------------------------------------------------------------
// pid 30 — Lekisha Bosco (F, 36, DOB 1990-03-23) — lipid panel
// ---------------------------------------------------------------------------

$bosco = [
    'name'       => 'Lekisha Bosco',
    'dob'        => '1990-03-23',
    'sex'        => 'F',
    'mrn'        => 'MRN-DEMO-30',
    'phone'      => '(512) 555-0030',
];

$docs[] = [
    'pid'         => 30,
    'filename'    => 'p30-bosco-lipid-panel.pdf',
    'doc_type'    => 'lab_pdf',
    'category_id' => 2, // Lab Report
    'pdf_title'   => 'Lekisha Bosco — Lipid Panel — 2026-04-30',
    'pdf_html_builder' => function () use ($bosco): string {
        return labLipidPanelHtml($bosco);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bosco): array {
        return [
            'patient' => [
                'full_name' => $bosco['name'],
                'dob'       => $bosco['dob'],
                'sex'       => $bosco['sex'],
                'mrn'       => $bosco['mrn'],
                'phone'     => null,
                'address'   => null,
                'citation'  => cite('lab_pdf', '30', 'p1', '/patient', $bosco['name']),
            ],
            'panel' => [
                'name'          => 'Lipid Panel — Fasting',
                'loinc_code'    => '57698-3',
                'lab_name'      => 'NorthStar Clinical Laboratories',
                'accession_id'  => 'NSCL-30-LIP-2026-04-30',
                'report_status' => 'FINAL',
                'citation'      => cite('lab_pdf', '30', 'p1', '/panel', 'Lipid Panel — Fasting'),
            ],
            'specimen' => [
                'type'           => 'Serum, SST',
                'fasting'        => true,
                'collected_date' => '2026-04-30T08:30:00+00:00',
                'received_date'  => null,
                'citation'       => cite('lab_pdf', '30', 'p1', '/specimen', '2026-04-30'),
            ],
            'tests' => [
                [
                    'test_name'             => 'LDL Cholesterol',
                    'loinc_code'            => '13457-7',
                    'value'                 => 142,
                    'unit'                  => 'mg/dL',
                    'reference_range'       => 'Optimal <100',
                    'abnormal_flag'         => 'H',
                    'method'                => 'Friedewald',
                    'extraction_confidence' => 0.98,
                    'citation'              => cite('lab_pdf', '30', 'p1', '/tests/0/value', '142'),
                ],
                [
                    'test_name'             => 'HDL Cholesterol',
                    'loinc_code'            => '2085-9',
                    'value'                 => 48,
                    'unit'                  => 'mg/dL',
                    'reference_range'       => 'Female ≥50',
                    'abnormal_flag'         => 'L',
                    'method'                => 'Direct',
                    'extraction_confidence' => 0.97,
                    'citation'              => cite('lab_pdf', '30', 'p1', '/tests/1/value', '48'),
                ],
                [
                    'test_name'             => 'Triglycerides',
                    'loinc_code'            => '2571-8',
                    'value'                 => 165,
                    'unit'                  => 'mg/dL',
                    'reference_range'       => 'Desirable <150',
                    'abnormal_flag'         => 'B',
                    'method'                => null,
                    'extraction_confidence' => 0.95,
                    'citation'              => cite('lab_pdf', '30', 'p1', '/tests/2/value', '165'),
                ],
            ],
            'interpretive_comments' => null,
            'extraction_metadata'   => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

$docs[] = [
    'pid'         => 30,
    'filename'    => 'p30-bosco-intake.pdf',
    'doc_type'    => 'intake_form',
    'category_id' => 4, // Patient Information
    'pdf_title'   => 'Lekisha Bosco — Intake form — 2026-05-01',
    'pdf_html_builder' => function () use ($bosco): string {
        return intakeBoscoHtml($bosco);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bosco): array {
        // INCLUDES one ambiguous allergy entry to exercise that path.
        return [
            'demographics' => [
                'full_name' => $bosco['name'],
                'dob'       => $bosco['dob'],
                'sex'       => $bosco['sex'],
                'citation'  => cite('intake_form', '30', 'p1', '/demographics', $bosco['name']),
            ],
            'chief_concern' => [
                'text'     => 'Annual physical, follow-up on borderline cholesterol.',
                'citation' => cite('intake_form', '30', 'p1', '/chief_concern', 'Annual physical'),
            ],
            'current_medications' => [
                [
                    'name'            => 'Atorvastatin',
                    'dose'            => '20mg',
                    'route_frequency' => 'PO daily',
                    'rxnorm_code'     => '83367',
                    'citation'        => cite('intake_form', '30', 'p1', '/current_medications/0', 'Atorvastatin 20mg'),
                ],
            ],
            'allergies' => [
                [
                    'substance'      => 'shellfish',
                    'reaction'       => 'itchy?',
                    'severity'       => 'Unknown',
                    'ambiguity_flag' => true,
                    'citation'       => cite('intake_form', '30', 'p1', '/allergies/0', 'shellfish?? maybe iodine — itchy?'),
                ],
            ],
            'family_history' => [
                [
                    'relation'  => 'Mother',
                    'condition' => 'Type 2 Diabetes',
                    'status'    => 'Yes (age 60, on metformin)',
                    'citation'  => cite('intake_form', '30', 'p1', '/family_history/0', 'Mother — T2DM'),
                ],
            ],
            'extraction_metadata' => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

// ---------------------------------------------------------------------------
// pid 37 — Cameron Bailey (M, 53, DOB 1973-06-25) — CMP + intake
// ---------------------------------------------------------------------------

$bailey = [
    'name'  => 'Cameron Bailey',
    'dob'   => '1973-06-25',
    'sex'   => 'M',
    'mrn'   => 'MRN-DEMO-37',
    'phone' => '(512) 555-0037',
];

$docs[] = [
    'pid'         => 37,
    'filename'    => 'p37-bailey-cmp.pdf',
    'doc_type'    => 'lab_pdf',
    'category_id' => 2,
    'pdf_title'   => 'Cameron Bailey — CMP — 2026-05-02',
    'pdf_html_builder' => function () use ($bailey): string {
        return labCmpHtml($bailey);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bailey): array {
        return [
            'patient' => [
                'full_name' => $bailey['name'],
                'dob'       => $bailey['dob'],
                'sex'       => $bailey['sex'],
                'mrn'       => $bailey['mrn'],
                'phone'     => null,
                'address'   => null,
                'citation'  => cite('lab_pdf', '37', 'p1', '/patient', $bailey['name']),
            ],
            'panel' => [
                'name'          => 'Comprehensive Metabolic Panel (CMP)',
                'loinc_code'    => '24323-8',
                'lab_name'      => 'NorthStar Clinical Laboratories',
                'accession_id'  => 'NSCL-37-CMP-2026-05-02',
                'report_status' => 'FINAL',
                'citation'      => cite('lab_pdf', '37', 'p1', '/panel', 'Comprehensive Metabolic Panel'),
            ],
            'specimen' => [
                'type'           => 'Serum, plasma',
                'fasting'        => true,
                'collected_date' => '2026-05-02T07:48:00+00:00',
                'received_date'  => null,
                'citation'       => cite('lab_pdf', '37', 'p1', '/specimen', '2026-05-02'),
            ],
            'tests' => [
                [
                    'test_name'             => 'Glucose, fasting',
                    'loinc_code'            => '2345-7',
                    'value'                 => 142,
                    'unit'                  => 'mg/dL',
                    'reference_range'       => '70 - 99',
                    'abnormal_flag'         => 'H',
                    'method'                => 'Hexokinase',
                    'extraction_confidence' => 0.98,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/0/value', '142'),
                ],
                [
                    'test_name'             => 'Creatinine',
                    'loinc_code'            => '2160-0',
                    'value'                 => 1.4,
                    'unit'                  => 'mg/dL',
                    'reference_range'       => '0.6 - 1.3',
                    'abnormal_flag'         => 'H',
                    'method'                => null,
                    'extraction_confidence' => 0.96,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/1/value', '1.4'),
                ],
                [
                    'test_name'             => 'eGFR',
                    'loinc_code'            => '33914-3',
                    'value'                 => 52,
                    'unit'                  => 'mL/min/1.73m^2',
                    'reference_range'       => '> 60',
                    'abnormal_flag'         => 'L',
                    'method'                => null,
                    'extraction_confidence' => 0.94,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/2/value', '52'),
                ],
                [
                    'test_name'             => 'Sodium',
                    'loinc_code'            => '2951-2',
                    'value'                 => 139,
                    'unit'                  => 'mmol/L',
                    'reference_range'       => '136 - 145',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.99,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/3/value', '139'),
                ],
                [
                    'test_name'             => 'Potassium',
                    'loinc_code'            => '2823-3',
                    'value'                 => 4.2,
                    'unit'                  => 'mmol/L',
                    'reference_range'       => '3.5 - 5.1',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.99,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/4/value', '4.2'),
                ],
                [
                    'test_name'             => 'ALT',
                    'loinc_code'            => '1742-6',
                    'value'                 => 34,
                    'unit'                  => 'U/L',
                    'reference_range'       => '7 - 56',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.97,
                    'citation'              => cite('lab_pdf', '37', 'p1', '/tests/5/value', '34'),
                ],
            ],
            'interpretive_comments' => null,
            'extraction_metadata'   => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

$docs[] = [
    'pid'         => 37,
    'filename'    => 'p37-bailey-intake.pdf',
    'doc_type'    => 'intake_form',
    'category_id' => 4,
    'pdf_title'   => 'Cameron Bailey — Intake form — 2026-05-01',
    'pdf_html_builder' => function () use ($bailey): string {
        return intakeBaileyHtml($bailey);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bailey): array {
        return [
            'demographics' => [
                'full_name' => $bailey['name'],
                'dob'       => $bailey['dob'],
                'sex'       => $bailey['sex'],
                'citation'  => cite('intake_form', '37', 'p1', '/demographics', $bailey['name']),
            ],
            'chief_concern' => [
                'text'     => 'Annual checkup; pre-diabetes follow-up.',
                'citation' => cite('intake_form', '37', 'p1', '/chief_concern', 'Annual checkup'),
            ],
            'current_medications' => [
                [
                    'name'            => 'Lisinopril',
                    'dose'            => '20mg',
                    'route_frequency' => 'PO daily',
                    'rxnorm_code'     => '29046',
                    'citation'        => cite('intake_form', '37', 'p1', '/current_medications/0', 'Lisinopril 20mg'),
                ],
                [
                    'name'            => 'Metformin',
                    'dose'            => '500mg',
                    'route_frequency' => 'PO twice daily',
                    'rxnorm_code'     => '6809',
                    'citation'        => cite('intake_form', '37', 'p1', '/current_medications/1', 'Metformin 500mg BID'),
                ],
            ],
            'allergies' => [
                [
                    'substance'      => 'Penicillin',
                    'reaction'       => 'Rash',
                    'severity'       => 'Moderate',
                    'ambiguity_flag' => false,
                    'citation'       => cite('intake_form', '37', 'p1', '/allergies/0', 'Penicillin — rash'),
                ],
            ],
            'family_history' => [
                [
                    'relation'  => 'Father',
                    'condition' => 'Coronary Artery Disease',
                    'status'    => 'Deceased age 71 (MI)',
                    'citation'  => cite('intake_form', '37', 'p1', '/family_history/0', 'Father — CAD'),
                ],
            ],
            'extraction_metadata' => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

// ---------------------------------------------------------------------------
// pid 39 — Orlando Bergstrom (M, 1, DOB 2024-04-05) — pediatric
//   (immunization record + well-baby intake)
// ---------------------------------------------------------------------------

$bergstrom = [
    'name'  => 'Orlando Bergstrom',
    'dob'   => '2024-04-05',
    'sex'   => 'M',
    'mrn'   => 'MRN-DEMO-39',
    'phone' => null,
];

$docs[] = [
    'pid'         => 39,
    'filename'    => 'p39-bergstrom-immunization.pdf',
    'doc_type'    => 'lab_pdf', // schema-wise we model it as a lab_pdf-shape
    'category_id' => 3,         // Medical Record (immunization record fits here)
    'pdf_title'   => 'Orlando Bergstrom — Immunization Record — 2025-04-15',
    'pdf_html_builder' => function () use ($bergstrom): string {
        return immunizationHtml($bergstrom);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bergstrom): array {
        // Pediatric immunization mapped onto lab_pdf shape: each vaccine row
        // becomes a "test" with antigen as test_name, dose number as value,
        // "dose" as unit, and the schedule range as reference_range.
        return [
            'patient' => [
                'full_name' => $bergstrom['name'],
                'dob'       => $bergstrom['dob'],
                'sex'       => $bergstrom['sex'],
                'mrn'       => $bergstrom['mrn'],
                'phone'     => null,
                'address'   => null,
                'citation'  => cite('lab_pdf', '39', 'p1', '/patient', $bergstrom['name']),
            ],
            'panel' => [
                'name'          => 'Pediatric Immunization Record (12-month visit)',
                'loinc_code'    => null,
                'lab_name'      => 'Bluebonnet Pediatrics',
                'accession_id'  => 'BBP-39-IMM-2025-04-15',
                'report_status' => 'FINAL',
                'citation'      => cite('lab_pdf', '39', 'p1', '/panel', 'Pediatric Immunization Record'),
            ],
            'specimen' => [
                // Immunizations don't have a specimen; collected_date doubles
                // as the administration date. type=null is allowed.
                'type'           => null,
                'fasting'        => null,
                'collected_date' => '2025-04-15T10:00:00+00:00',
                'received_date'  => null,
                'citation'       => cite('lab_pdf', '39', 'p1', '/specimen', '2025-04-15'),
            ],
            'tests' => [
                [
                    'test_name'             => 'MMR (Measles, Mumps, Rubella)',
                    'loinc_code'            => null,
                    'value'                 => '1 of 2',
                    'unit'                  => 'dose',
                    'reference_range'       => 'Per ACIP schedule (12-15 mo)',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.96,
                    'citation'              => cite('lab_pdf', '39', 'p1', '/tests/0/value', 'MMR dose 1'),
                ],
                [
                    'test_name'             => 'Varicella',
                    'loinc_code'            => null,
                    'value'                 => '1 of 2',
                    'unit'                  => 'dose',
                    'reference_range'       => 'Per ACIP schedule (12-15 mo)',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.96,
                    'citation'              => cite('lab_pdf', '39', 'p1', '/tests/1/value', 'Varicella dose 1'),
                ],
                [
                    'test_name'             => 'Hib (Haemophilus influenzae type b)',
                    'loinc_code'            => null,
                    'value'                 => '4 of 4',
                    'unit'                  => 'dose',
                    'reference_range'       => 'Per ACIP schedule (booster 12-15 mo)',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.95,
                    'citation'              => cite('lab_pdf', '39', 'p1', '/tests/2/value', 'Hib dose 4'),
                ],
                [
                    'test_name'             => 'Hepatitis A',
                    'loinc_code'            => null,
                    'value'                 => '1 of 2',
                    'unit'                  => 'dose',
                    'reference_range'       => 'Per ACIP schedule (12-23 mo)',
                    'abnormal_flag'         => 'N',
                    'method'                => null,
                    'extraction_confidence' => 0.95,
                    'citation'              => cite('lab_pdf', '39', 'p1', '/tests/3/value', 'HepA dose 1'),
                ],
            ],
            'interpretive_comments' => 'All vaccines administered are appropriate for the 12-month well-child visit per ACIP schedule.',
            'extraction_metadata' => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

$docs[] = [
    'pid'         => 39,
    'filename'    => 'p39-bergstrom-wellbaby-intake.pdf',
    'doc_type'    => 'intake_form',
    'category_id' => 4,
    'pdf_title'   => 'Orlando Bergstrom — Well-baby intake — 2025-04-15',
    'pdf_html_builder' => function () use ($bergstrom): string {
        return intakeWellBabyHtml($bergstrom);
    },
    'payload_builder' => function (string $sourceDocHash) use ($bergstrom): array {
        return [
            'demographics' => [
                'full_name' => $bergstrom['name'],
                'dob'       => $bergstrom['dob'],
                'sex'       => $bergstrom['sex'],
                'citation'  => cite('intake_form', '39', 'p1', '/demographics', $bergstrom['name']),
            ],
            'chief_concern' => [
                'text'     => '12-month well-baby check. Parent reports normal feeding and sleep; pulling-to-stand emerging.',
                'citation' => cite('intake_form', '39', 'p1', '/chief_concern', '12-month well-baby check'),
            ],
            'current_medications' => [
                [
                    'name'            => 'Vitamin D3',
                    'dose'            => '400 IU',
                    'route_frequency' => 'PO daily',
                    'rxnorm_code'     => null,
                    'citation'        => cite('intake_form', '39', 'p1', '/current_medications/0', 'Vitamin D3 400 IU'),
                ],
            ],
            'allergies' => [
                // NKDA is the documented "no known allergies" pattern.
                [
                    'substance'      => 'NKDA',
                    'reaction'       => null,
                    'severity'       => null,
                    'ambiguity_flag' => false,
                    'snomed_code'    => '409137002',
                    'citation'       => cite('intake_form', '39', 'p1', '/allergies/0', 'No known drug allergies'),
                ],
            ],
            'family_history' => [
                [
                    'relation'  => 'Mother',
                    'condition' => 'Asthma',
                    'status'    => 'Yes (childhood-onset, controlled)',
                    'citation'  => cite('intake_form', '39', 'p1', '/family_history/0', 'Mother — asthma'),
                ],
            ],
            'extraction_metadata' => [
                'model'                 => SEED_MODEL_ID,
                'prompt_version'        => PROMPT_VERSION,
                'extracted_at'          => EXTRACTED_AT,
                'source_doc_hash'       => $sourceDocHash,
                'ocr_crosscheck_status' => null,
            ],
        ];
    },
];

// ---------------------------------------------------------------------------
// HTML builders (one per doc) — keep markup small so each PDF is single-page.
// ---------------------------------------------------------------------------

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function labLipidPanelHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    $mrn  = htmlspecialchars($p['mrn']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  .lab-header { background: #4a4a4a; color: white; padding: 8pt; margin-bottom: 14pt; }
  .lab-header h1 { color: white; margin: 0; font-size: 14pt; }
  .lab-header .addr { font-size: 8pt; color: #ccc; }
  .panel-box { border: 1px solid #999; padding: 8pt; margin-top: 14pt; }
  .panel-box h3 { background: #ddd; color: #333; padding: 4pt; margin: -8pt -8pt 8pt -8pt; font-size: 11pt; }
  .panel-row { padding: 4pt 0; border-bottom: 1px dashed #aaa; }
  .panel-row .label { display: inline-block; width: 240pt; }
  .panel-row .value { display: inline-block; width: 80pt; font-weight: bold; }
  .panel-row .units { color: #666; font-size: 9pt; }
  .panel-row .ref { color: #888; font-size: 8pt; margin-left: 12pt; }
  .high { color: #c00; font-weight: bold; }
  .low { color: #0066cc; font-weight: bold; }
  .borderline { color: #d97706; font-weight: bold; }
  .meta-block { font-size: 9pt; margin: 6pt 0; }
  .meta-block span { display: inline-block; padding-right: 16pt; }
  .footer { margin-top: 18pt; font-size: 8pt; color: #888; }
</style>
<div class="lab-header">
  <h1>NorthStar Clinical Laboratories</h1>
  <div class="addr">2400 Medical Plaza Drive, Austin, TX 78701 &nbsp;|&nbsp; CLIA: 12D9876543</div>
</div>
<div class="meta-block">
  <span><strong>Patient:</strong> {$name}</span>
  <span><strong>DOB:</strong> {$dob}</span>
  <span><strong>MRN:</strong> {$mrn}</span><br>
  <span><strong>Provider:</strong> Dr. M. Chen</span>
  <span><strong>Collected:</strong> 2026-04-30 08:30</span>
  <span><strong>Reported:</strong> 2026-05-01</span>
</div>
<div class="panel-box">
  <h3>Lipid Panel — Fasting</h3>
  <div class="panel-row">
    <span class="label">LDL Cholesterol (calculated)</span>
    <span class="value high">142</span>
    <span class="units">mg/dL</span>
    <span class="ref">Optimal &lt; 100</span>
  </div>
  <div class="panel-row">
    <span class="label">HDL Cholesterol</span>
    <span class="value low">48</span>
    <span class="units">mg/dL</span>
    <span class="ref">Female &ge; 50</span>
  </div>
  <div class="panel-row" style="border-bottom:none;">
    <span class="label">Triglycerides</span>
    <span class="value borderline">165</span>
    <span class="units">mg/dL</span>
    <span class="ref">Desirable &lt; 150</span>
  </div>
</div>
<div class="footer">
  Accession: NSCL-30-LIP-2026-04-30. LDL by Friedewald equation; patient fasting.
  Synthetic data — demo seed only.
</div>
HTML;
}

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function labCmpHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    $mrn  = htmlspecialchars($p['mrn']);
    $rows = [
        ['Glucose, fasting',   '142', 'mg/dL',          '70 - 99',     'HIGH', '2345-7'],
        ['Creatinine',         '1.4', 'mg/dL',          '0.6 - 1.3',   'HIGH', '2160-0'],
        ['eGFR',               '52',  'mL/min/1.73m²', '> 60',        'LOW',  '33914-3'],
        ['Sodium',             '139', 'mmol/L',         '136 - 145',   '',     '2951-2'],
        ['Potassium',          '4.2', 'mmol/L',         '3.5 - 5.1',   '',     '2823-3'],
        ['ALT',                '34',  'U/L',            '7 - 56',      '',     '1742-6'],
    ];
    $body = <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  .lab-header { border-bottom: 2px solid #006633; padding-bottom: 6pt; margin-bottom: 12pt; }
  .lab-header h1 { color: #006633; margin: 0; font-size: 16pt; }
  .lab-header .clia { font-size: 8pt; color: #666; }
  table { width: 100%; border-collapse: collapse; margin-top: 12pt; font-size: 9.5pt; }
  th { background: #006633; color: white; text-align: left; padding: 5pt; font-size: 9pt; }
  td { padding: 4pt 5pt; border-bottom: 1px solid #ddd; vertical-align: top; }
  .high { color: #c00; font-weight: bold; }
  .low { color: #0066cc; font-weight: bold; }
  .meta-block { margin: 8pt 0; font-size: 9.5pt; }
  .meta-block strong { display: inline-block; width: 100pt; }
  .footer { margin-top: 18pt; font-size: 8pt; color: #888; border-top: 1px solid #ccc; padding-top: 6pt; }
</style>
<div class="lab-header">
  <h1>NorthStar Clinical Laboratories</h1>
  <div class="clia">CLIA ID: 12D9876543 &nbsp;|&nbsp; 2400 Medical Plaza Drive, Austin, TX 78701</div>
</div>
<div class="meta-block">
  <strong>Patient Name:</strong> {$name}<br>
  <strong>DOB:</strong> {$dob}<br>
  <strong>Patient MRN:</strong> {$mrn}<br>
  <strong>Ordering Provider:</strong> Dr. S. Patel<br>
  <strong>Specimen Collected:</strong> 2026-05-02 07:48<br>
  <strong>Report Date:</strong> 2026-05-03 10:12<br>
  <strong>Specimen Type:</strong> Serum, plasma
</div>
<h3 style="color: #006633; margin-bottom: 4pt;">Comprehensive Metabolic Panel (CMP)</h3>
<table>
  <thead>
    <tr><th>Test (LOINC)</th><th>Result</th><th>Units</th><th>Reference Range</th><th>Flag</th></tr>
  </thead>
  <tbody>
HTML;

    foreach ($rows as [$rname, $value, $units, $range, $flag, $loinc]) {
        $flagClass = $flag === 'HIGH' ? 'high' : ($flag === 'LOW' ? 'low' : '');
        $bold      = $flag !== '' ? '<strong>' . htmlspecialchars($value) . '</strong>' : htmlspecialchars($value);
        $body     .= sprintf(
            '<tr><td>%s<br><span style="font-size:8pt;color:#666">LOINC: %s</span></td><td>%s</td><td>%s</td><td>%s</td><td class="%s">%s</td></tr>',
            htmlspecialchars($rname),
            htmlspecialchars($loinc),
            $bold,
            htmlspecialchars($units),
            htmlspecialchars($range),
            $flagClass,
            htmlspecialchars($flag)
        );
    }

    $body .= <<<'HTML'
  </tbody>
</table>
<div class="footer">
  Results released per laboratory protocol. Abnormal flags use population-level
  reference intervals. Synthetic data — demo seed only.
</div>
HTML;
    return $body;
}

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function intakeBoscoHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  h1 { color: #1a3a5c; font-size: 16pt; margin-bottom: 4pt; }
  h2 { color: #1a3a5c; font-size: 11pt; border-bottom: 1px solid #1a3a5c; padding-bottom: 2pt; margin-top: 14pt; margin-bottom: 6pt; }
  .row { margin: 4pt 0; }
  .row strong { display: inline-block; width: 130pt; }
  .free-text { background: #f6f6f0; padding: 6pt; min-height: 30pt; border: 1px solid #ddd; }
  ul { margin: 4pt 0 4pt 16pt; padding: 0; }
  ul li { margin: 2pt 0; }
  .footer { margin-top: 16pt; font-size: 8pt; color: #888; border-top: 1px solid #ccc; padding-top: 6pt; }
</style>
<h1>Patient Intake Form — Annual Visit</h1>
<div style="font-size: 9pt; color: #666; margin-bottom: 8pt;">Family Medicine Associates — Austin, TX &nbsp;|&nbsp; Form completed 2026-05-01</div>

<h2>Demographics</h2>
<div class="row"><strong>Full name:</strong> {$name}</div>
<div class="row"><strong>Date of birth:</strong> {$dob} (age 36)</div>
<div class="row"><strong>Sex assigned at birth:</strong> Female</div>

<h2>Chief Concern (in your own words)</h2>
<div class="free-text">"Annual physical, follow-up on borderline cholesterol."</div>

<h2>Current Medications</h2>
<ul>
  <li>Atorvastatin 20 mg, once daily — at bedtime</li>
</ul>

<h2>Drug Allergies</h2>
<ul>
  <li>shellfish?? — maybe iodine — itchy?</li>
</ul>

<h2>Family History</h2>
<ul>
  <li>Mother: Type 2 Diabetes — yes (age 60, on metformin)</li>
</ul>

<div class="footer">
  Patient signature: ___[L. Bosco]___ &nbsp; Date: 2026-05-01 &nbsp;
  Form ID: INTAKE-DEMO-30. Synthetic data — demo seed only.
</div>
HTML;
}

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function intakeBaileyHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  h1 { color: #1a3a5c; font-size: 16pt; margin-bottom: 4pt; }
  h2 { color: #1a3a5c; font-size: 11pt; border-bottom: 1px solid #1a3a5c; padding-bottom: 2pt; margin-top: 14pt; margin-bottom: 6pt; }
  .row { margin: 4pt 0; }
  .row strong { display: inline-block; width: 130pt; }
  .free-text { background: #f6f6f0; padding: 6pt; min-height: 30pt; border: 1px solid #ddd; }
  ul { margin: 4pt 0 4pt 16pt; padding: 0; }
  ul li { margin: 2pt 0; }
  .footer { margin-top: 16pt; font-size: 8pt; color: #888; border-top: 1px solid #ccc; padding-top: 6pt; }
</style>
<h1>Patient Intake Form — Establish Care</h1>
<div style="font-size: 9pt; color: #666; margin-bottom: 8pt;">Family Medicine Associates — Austin, TX &nbsp;|&nbsp; Form completed 2026-05-01</div>

<h2>Demographics</h2>
<div class="row"><strong>Full name:</strong> {$name}</div>
<div class="row"><strong>Date of birth:</strong> {$dob} (age 53)</div>
<div class="row"><strong>Sex assigned at birth:</strong> Male</div>

<h2>Chief Concern (in your own words)</h2>
<div class="free-text">"Annual checkup; pre-diabetes follow-up."</div>

<h2>Current Medications</h2>
<ul>
  <li>Lisinopril 20 mg, once daily — morning</li>
  <li>Metformin 500 mg, twice daily — with meals</li>
</ul>

<h2>Drug Allergies</h2>
<ul>
  <li>Penicillin — rash, moderate</li>
</ul>

<h2>Family History</h2>
<ul>
  <li>Father: Coronary Artery Disease — deceased age 71 (MI)</li>
</ul>

<div class="footer">
  Patient signature: ___[C. Bailey]___ &nbsp; Date: 2026-05-01 &nbsp;
  Form ID: INTAKE-DEMO-37. Synthetic data — demo seed only.
</div>
HTML;
}

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function immunizationHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    $mrn  = htmlspecialchars($p['mrn']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  .ped-header { background: #2b6a8a; color: white; padding: 8pt; margin-bottom: 14pt; }
  .ped-header h1 { color: white; margin: 0; font-size: 14pt; }
  .meta-block { font-size: 9pt; margin: 6pt 0; }
  .meta-block span { display: inline-block; padding-right: 16pt; }
  table { width: 100%; border-collapse: collapse; margin-top: 12pt; font-size: 9.5pt; }
  th { background: #2b6a8a; color: white; text-align: left; padding: 5pt; }
  td { padding: 5pt; border-bottom: 1px solid #ddd; }
  .footer { margin-top: 18pt; font-size: 8pt; color: #888; border-top: 1px solid #ccc; padding-top: 6pt; }
</style>
<div class="ped-header">
  <h1>Bluebonnet Pediatrics — Immunization Record</h1>
</div>
<div class="meta-block">
  <span><strong>Patient:</strong> {$name}</span>
  <span><strong>DOB:</strong> {$dob}</span>
  <span><strong>MRN:</strong> {$mrn}</span><br>
  <span><strong>Provider:</strong> Dr. R. Williams, MD</span>
  <span><strong>Visit Date:</strong> 2025-04-15 (12-month well-child)</span>
</div>
<h3>Vaccines administered today</h3>
<table>
  <thead>
    <tr><th>Vaccine (Antigen)</th><th>Dose</th><th>Schedule</th><th>Route / Site</th></tr>
  </thead>
  <tbody>
    <tr><td>MMR (Measles, Mumps, Rubella)</td><td>1 of 2</td><td>Per ACIP (12-15 mo)</td><td>SQ / Right thigh</td></tr>
    <tr><td>Varicella</td><td>1 of 2</td><td>Per ACIP (12-15 mo)</td><td>SQ / Left thigh</td></tr>
    <tr><td>Hib (Haemophilus influenzae b)</td><td>4 of 4</td><td>Booster (12-15 mo)</td><td>IM / Right thigh</td></tr>
    <tr><td>Hepatitis A</td><td>1 of 2</td><td>Per ACIP (12-23 mo)</td><td>IM / Left thigh</td></tr>
  </tbody>
</table>
<p style="margin-top: 12pt; font-size: 9pt;">
  Interpretation: All vaccines administered today are appropriate for the
  12-month well-child visit per the ACIP childhood schedule. Patient
  tolerated injections well; no immediate adverse reactions observed during
  15-minute monitoring period.
</p>
<div class="footer">
  Accession: BBP-39-IMM-2025-04-15. Synthetic data — demo seed only.
</div>
HTML;
}

/** @param array{name: string, dob: string, sex: string, mrn: string, phone: string|null} $p */
function intakeWellBabyHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  h1 { color: #2b6a8a; font-size: 16pt; margin-bottom: 4pt; }
  h2 { color: #2b6a8a; font-size: 11pt; border-bottom: 1px solid #2b6a8a; padding-bottom: 2pt; margin-top: 14pt; margin-bottom: 6pt; }
  .row { margin: 4pt 0; }
  .row strong { display: inline-block; width: 130pt; }
  .free-text { background: #f6f6f0; padding: 6pt; min-height: 30pt; border: 1px solid #ddd; }
  ul { margin: 4pt 0 4pt 16pt; padding: 0; }
  ul li { margin: 2pt 0; }
  .footer { margin-top: 16pt; font-size: 8pt; color: #888; border-top: 1px solid #ccc; padding-top: 6pt; }
</style>
<h1>Pediatric Well-Child Intake — 12 month visit</h1>
<div style="font-size: 9pt; color: #666; margin-bottom: 8pt;">Bluebonnet Pediatrics — Austin, TX &nbsp;|&nbsp; Form completed 2025-04-15</div>

<h2>Demographics</h2>
<div class="row"><strong>Full name:</strong> {$name}</div>
<div class="row"><strong>Date of birth:</strong> {$dob} (age 12 months)</div>
<div class="row"><strong>Sex assigned at birth:</strong> Male</div>

<h2>Caregiver Concerns / Reason for Visit</h2>
<div class="free-text">"12-month well-baby check. Feeding and sleep are normal; pulling-to-stand is emerging. No concerns."</div>

<h2>Current Medications / Supplements</h2>
<ul>
  <li>Vitamin D3 400 IU, once daily</li>
</ul>

<h2>Drug Allergies</h2>
<ul>
  <li>No known drug allergies (NKDA)</li>
</ul>

<h2>Family History</h2>
<ul>
  <li>Mother: Asthma — yes (childhood-onset, controlled)</li>
</ul>

<div class="footer">
  Caregiver signature: ___[Parent of O. Bergstrom]___ &nbsp; Date: 2025-04-15 &nbsp;
  Form ID: INTAKE-DEMO-39. Synthetic data — demo seed only.
</div>
HTML;
}

// ---------------------------------------------------------------------------
// Generate PDFs and collect metadata
// ---------------------------------------------------------------------------

$generated = [];

foreach ($docs as $doc) {
    $absPath = DEMO_DIR . '/' . $doc['filename'];
    /** @var callable(): string $htmlBuilder */
    $htmlBuilder = $doc['pdf_html_builder'];
    $pdf = newPdf($doc['pdf_title']);
    $pdf->WriteHTML($htmlBuilder());
    $pdf->Output($absPath, 'F');

    $bytes  = (string) file_get_contents($absPath);
    $sha256 = hash('sha256', $bytes);
    $size   = filesize($absPath);
    if ($size === false || $size < 1024) {
        throw new RuntimeException(sprintf(
            'PDF %s is suspiciously small (%s bytes); generation likely failed',
            $doc['filename'],
            (string) $size
        ));
    }

    /** @var callable(string): array<string, mixed> $payloadBuilder */
    $payloadBuilder = $doc['payload_builder'];
    $payload        = $payloadBuilder($sha256);
    $factCount      = countFacts($payload, $doc['doc_type']);
    $hasAmbiguity   = hasAmbiguity($payload, $doc['doc_type']);

    $generated[] = [
        'pid'           => $doc['pid'],
        'filename'      => $doc['filename'],
        'doc_type'      => $doc['doc_type'],
        'category_id'   => $doc['category_id'],
        'sha256'        => $sha256,
        'size'          => $size,
        'payload'       => $payload,
        'fact_count'    => $factCount,
        'has_ambiguity' => $hasAmbiguity,
    ];

    echo sprintf(
        "Wrote %s (%.1f KB, sha256=%s..., facts=%d, ambig=%s)\n",
        $doc['filename'],
        $size / 1024,
        substr($sha256, 0, 12),
        $factCount,
        $hasAmbiguity ? 'yes' : 'no'
    );
}

// ---------------------------------------------------------------------------
// Helpers used during seed building
// ---------------------------------------------------------------------------

/**
 * @param array<string, mixed> $payload
 */
function countFacts(array $payload, string $docType): int
{
    if ($docType === 'lab_pdf') {
        /** @var list<mixed> $tests */
        $tests = is_array($payload['tests'] ?? null) ? $payload['tests'] : [];
        return count($tests);
    }
    // intake_form: meds + allergies + family_history rows
    /** @var list<mixed> $meds */
    $meds = is_array($payload['current_medications'] ?? null) ? $payload['current_medications'] : [];
    /** @var list<mixed> $allergies */
    $allergies = is_array($payload['allergies'] ?? null) ? $payload['allergies'] : [];
    /** @var list<mixed> $famhx */
    $famhx = is_array($payload['family_history'] ?? null) ? $payload['family_history'] : [];
    return count($meds) + count($allergies) + count($famhx);
}

/**
 * @param array<string, mixed> $payload
 */
function hasAmbiguity(array $payload, string $docType): bool
{
    if ($docType !== 'intake_form') {
        return false;
    }
    /** @var list<mixed> $allergies */
    $allergies = is_array($payload['allergies'] ?? null) ? $payload['allergies'] : [];
    foreach ($allergies as $entry) {
        if (is_array($entry) && ($entry['ambiguity_flag'] ?? false) === true) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// Build seed SQL
// ---------------------------------------------------------------------------

$sqlLines   = [];
$sqlLines[] = '-- Clinical Co-Pilot W2 demo seed (V8a) — auto-generated';
$sqlLines[] = '-- by scripts/generate_w2_fixtures.php. Idempotent: documents';
$sqlLines[] = '-- rows use INSERT IGNORE (fixed primary keys 30001..30006);';
$sqlLines[] = '-- copilot_extracted_facts uses INSERT ... ON DUPLICATE KEY UPDATE';
$sqlLines[] = '-- on the (pdf_hash, prompt_version, doc_type) unique key.';
$sqlLines[] = '-- Re-run safe — running twice does not duplicate or grow rows.';
$sqlLines[] = '';
$sqlLines[] = '-- Synthetic data only. Three demo personas:';
$sqlLines[] = '--   pid 30: Lekisha Bosco (F, 36)';
$sqlLines[] = '--   pid 37: Cameron Bailey (M, 53)';
$sqlLines[] = '--   pid 39: Orlando Bergstrom (M, 1)';
$sqlLines[] = '';

$startId = 30001;
foreach ($generated as $i => $g) {
    $docId    = $startId + $i;
    $hash     = $g['sha256'];
    $size     = $g['size'];
    $name     = sqlEscape($g['filename']);
    $url      = sqlEscape('file:///copilot-demo-fixtures/' . $g['filename']);
    $mimetype = 'application/pdf';
    $payloadJson = json_encode($g['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payloadJson === false) {
        throw new RuntimeException('Failed to encode payload JSON for ' . $g['filename']);
    }
    $payloadJsonSql = sqlEscape($payloadJson);
    $factCount      = $g['fact_count'];
    $ambigBit       = $g['has_ambiguity'] ? 1 : 0;
    $catId          = $g['category_id'];
    $pid            = $g['pid'];
    $hashSql        = sqlEscape($hash);

    $sqlLines[] = "-- {$g['filename']} (pid={$pid}, doc_type={$g['doc_type']}, sha256=" . substr($hash, 0, 12) . '...)';
    $sqlLines[] = "INSERT IGNORE INTO documents (";
    $sqlLines[] = "    id, type, size, date, url, mimetype, owner, foreign_id,";
    $sqlLines[] = "    docdate, hash, list_id, storagemethod, path_depth, encrypted,";
    $sqlLines[] = "    name, deleted";
    $sqlLines[] = ") VALUES (";
    $sqlLines[] = "    {$docId}, 'file_url', {$size}, NOW(), '{$url}', '{$mimetype}', 1, {$pid},";
    $sqlLines[] = "    CURDATE(), '{$hashSql}', 0, 0, 1, 0,";
    $sqlLines[] = "    '{$name}', 0";
    $sqlLines[] = ");";
    $sqlLines[] = '';
    $sqlLines[] = "INSERT IGNORE INTO categories_to_documents (category_id, document_id) VALUES ({$catId}, {$docId});";
    $sqlLines[] = '';
    $sqlLines[] = "INSERT INTO copilot_extracted_facts (";
    $sqlLines[] = "    pdf_hash, prompt_version, doc_type, document_id, pid,";
    $sqlLines[] = "    extracted_json, model_id, input_tokens, output_tokens,";
    $sqlLines[] = "    cost_usd, fact_count, has_ambiguity, extracted_at";
    $sqlLines[] = ") VALUES (";
    $sqlLines[] = "    '{$hashSql}', '" . sqlEscape(PROMPT_VERSION) . "', '" . sqlEscape($g['doc_type']) . "', {$docId}, {$pid},";
    $sqlLines[] = "    '{$payloadJsonSql}', '" . sqlEscape(SEED_MODEL_ID) . "', 0, 0,";
    $sqlLines[] = "    0, {$factCount}, {$ambigBit}, UTC_TIMESTAMP()";
    $sqlLines[] = ") ON DUPLICATE KEY UPDATE";
    $sqlLines[] = "    document_id    = VALUES(document_id),";
    $sqlLines[] = "    pid            = VALUES(pid),";
    $sqlLines[] = "    extracted_json = VALUES(extracted_json),";
    $sqlLines[] = "    model_id       = VALUES(model_id),";
    $sqlLines[] = "    fact_count     = VALUES(fact_count),";
    $sqlLines[] = "    has_ambiguity  = VALUES(has_ambiguity),";
    $sqlLines[] = "    extracted_at   = VALUES(extracted_at);";
    $sqlLines[] = '';
}

file_put_contents(SEED_SQL_PATH, implode("\n", $sqlLines));
echo "\nWrote " . SEED_SQL_PATH . "\n";

echo "\n===\nDone.\nGenerated " . count($generated) . " PDFs and seed SQL.\n";
foreach (glob(DEMO_DIR . '/*.pdf') ?: [] as $f) {
    echo '  ' . basename($f) . ' (' . round((int) filesize($f) / 1024, 1) . " KB)\n";
}
