<?php

/**
 * MultiComorbidGeriatricFixture — in-memory EvidenceBundle for budget allocator tests.
 *
 * Reproduces the 80th-percentile chart density of a 75-year-old female with
 * 12 active problems, 8 active medications (3 high-risk), 4 allergies (2
 * severe), 3 years of vitals, 2 years of labs (~12 abnormal). Backed by
 * `multi_comorbid_geriatric.profile.json` (source of truth).
 *
 * The fixture is deterministic: the same call always returns byte-identical
 * arrays. A fixed `assembledAt` is used so `evidenceHash()` is stable across
 * test runs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Fixtures\ClinicalCoPilot;

use DateTimeImmutable;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;

final class MultiComorbidGeriatricFixture
{
    public const PID = 9003;

    private const FIXED_ASSEMBLED_AT = '2026-05-01T12:00:00+00:00';

    public static function build(): EvidenceBundle
    {
        // Fixture rows are constructed by the typed factory helpers below;
        // PHPStan cannot connect those helpers' returns to the precise
        // array-shape constraints on EvidenceBundle's constructor.
        return new EvidenceBundle(
            pid: self::PID,
            medications: self::medications(), // @phpstan-ignore argument.type
            allergies: self::allergies(), // @phpstan-ignore argument.type
            encounters: self::encounters(), // @phpstan-ignore argument.type
            notes: self::notes(), // @phpstan-ignore argument.type
            problems: self::problems(), // @phpstan-ignore argument.type
            vitals: self::latestVitals(), // @phpstan-ignore argument.type
            reminders: self::reminders(), // @phpstan-ignore argument.type
            labs: self::labs(), // @phpstan-ignore argument.type
            assembledAt: new DateTimeImmutable(self::FIXED_ASSEMBLED_AT),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function problems(): array
    {
        return [
            self::problem(900301, 'Type 2 diabetes mellitus with diabetic neuropathy', 'ICD10:E11.40', '2008-04-12'),
            self::problem(900302, 'Essential hypertension',                            'ICD10:I10',    '2005-09-03'),
            self::problem(900303, 'Heart failure with preserved ejection fraction',    'ICD10:I50.32', '2018-11-20'),
            self::problem(900304, 'Atrial fibrillation, paroxysmal',                   'ICD10:I48.0',  '2019-02-14'),
            self::problem(900305, 'Chronic kidney disease, stage 3b',                  'ICD10:N18.32', '2020-08-05'),
            self::problem(900306, 'Hyperlipidemia',                                    'ICD10:E78.5',  '2010-03-22'),
            self::problem(900307, 'Bilateral knee osteoarthritis',                     'ICD10:M17.0',  '2015-06-09'),
            self::problem(900308, 'GERD',                                              'ICD10:K21.9',  '2012-01-30'),
            self::problem(900309, 'Hypothyroidism',                                    'ICD10:E03.9',  '2007-05-18'),
            self::problem(900310, 'Major depressive disorder, recurrent',              'ICD10:F33.1',  '2014-10-04'),
            self::problem(900311, 'Open-angle glaucoma, bilateral',                    'ICD10:H40.11', '2017-09-12'),
            self::problem(900312, 'Urge urinary incontinence',                         'ICD10:N39.41', '2021-04-19'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function medications(): array
    {
        return [
            self::med(900401, 'Warfarin sodium 5mg tablet',           '2019-02-20', null, 1),
            self::med(900402, 'Insulin glargine 100 units/mL',        '2010-06-12', null, 1),
            self::med(900403, 'Oxycodone 5mg PRN',                    '2018-08-14', null, 1),
            self::med(900404, 'Metformin 1000mg twice daily',         '2008-04-15', null, 1),
            self::med(900405, 'Lisinopril 20mg once daily',           '2005-09-10', null, 1),
            self::med(900406, 'Atorvastatin 40mg once daily',         '2010-04-01', null, 1),
            self::med(900407, 'Levothyroxine 75 mcg once daily',      '2007-06-05', null, 1),
            self::med(900408, 'Furosemide 40mg once daily',           '2018-12-01', null, 1),
            self::med(900409, 'Sertraline 50mg once daily',           '2014-10-10', '2017-08-22', 0),
            self::med(900410, 'Hydrochlorothiazide 25mg once daily',  '2005-09-03', '2018-11-15', 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function allergies(): array
    {
        return [
            self::allergy(900501, 'Penicillin',  'severe',   'Anaphylaxis',        '1995-04-12'),
            self::allergy(900502, 'Sulfa drugs', 'severe',   'Stevens-Johnson',    '1998-08-22'),
            self::allergy(900503, 'Codeine',     'moderate', 'Severe nausea',      '2010-03-15'),
            self::allergy(900504, 'Latex',       'mild',     'Contact dermatitis', '2015-06-02'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function encounters(): array
    {
        return [
            ['id' => 900601, 'date' => '2026-04-15 10:00:00', 'reason' => 'Routine follow-up: A1c, BP review', 'facility' => 'Test Clinic', 'provider_id' => 1],
            ['id' => 900602, 'date' => '2026-02-12 11:00:00', 'reason' => 'Anticoagulation review',            'facility' => 'Test Clinic', 'provider_id' => 1],
            ['id' => 900603, 'date' => '2025-12-10 09:30:00', 'reason' => 'Knee pain follow-up',               'facility' => 'Test Clinic', 'provider_id' => 1],
            ['id' => 900604, 'date' => '2025-11-05 15:00:00', 'reason' => 'CKD monitoring',                    'facility' => 'Test Clinic', 'provider_id' => 1],
            ['id' => 900605, 'date' => '2025-09-20 09:00:00', 'reason' => 'Annual wellness visit',             'facility' => 'Test Clinic', 'provider_id' => 1],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function notes(): array
    {
        return [
            ['id' => 900701, 'date' => '2026-04-15', 'encounter_id' => 900601, 'body' => 'Patient reports improved glucose control. A1c last drawn 1 month ago at 7.8. Continues warfarin with INRs in range. Plan: continue current regimen, recheck A1c in 3 months, BMP today.'],
            ['id' => 900702, 'date' => '2026-02-12', 'encounter_id' => 900602, 'body' => 'INR=2.6, in target. No bleeding events. Continue 5mg warfarin daily. Recheck in 4 weeks.'],
            ['id' => 900703, 'date' => '2025-12-10', 'encounter_id' => 900603, 'body' => 'Bilateral knee OA, refusing surgical referral. Acetaminophen ineffective; restarted oxycodone PRN at lowest dose.'],
            ['id' => 900704, 'date' => '2025-11-05', 'encounter_id' => 900604, 'body' => 'CKD-3b, GFR 38. Stable. Holding ACE-I dose; lisinopril 20 mg continues. Watch for hyperkalemia.'],
            ['id' => 900705, 'date' => '2025-09-20', 'encounter_id' => 900605, 'body' => 'Annual exam: depression PHQ-9=8 (mild), no SI. Pneumovax due. Discussed advance care planning.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function latestVitals(): array
    {
        return [
            'date'        => '2026-04-15',
            'bps'         => 142,
            'bpd'         => 88,
            'weight'      => 168.4,
            'BMI'         => 28.9,
            'pulse'       => 78,
            'temperature' => 98.4,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function reminders(): array
    {
        return [
            ['category' => 'Measurement', 'item' => 'Hemoglobin A1C', 'due_status' => 'due'],
            ['category' => 'Examination', 'item' => 'Opthalmic',      'due_status' => 'past_due'],
            ['category' => 'Examination', 'item' => 'Podiatric',      'due_status' => 'due'],
            ['category' => 'Reminder',    'item' => 'Pneumococcal Vaccine', 'due_status' => 'due'],
            ['category' => 'Measurement', 'item' => 'INR',            'due_status' => 'due_soon'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function labs(): array
    {
        // ~70 lab rows over 2 years. ~12 abnormal.
        $labs = [];
        // Quarterly A1c (8) — 5 abnormal.
        $a1cValues = [
            ['date' => '2026-04-10', 'value' => '7.8', 'abnormal' => 'H'],
            ['date' => '2026-01-12', 'value' => '8.2', 'abnormal' => 'H'],
            ['date' => '2025-10-08', 'value' => '8.5', 'abnormal' => 'H'],
            ['date' => '2025-07-15', 'value' => '7.9', 'abnormal' => 'H'],
            ['date' => '2025-04-20', 'value' => '8.1', 'abnormal' => 'H'],
            ['date' => '2025-01-18', 'value' => '6.7', 'abnormal' => ''],
            ['date' => '2024-10-15', 'value' => '6.5', 'abnormal' => ''],
            ['date' => '2024-07-10', 'value' => '6.3', 'abnormal' => ''],
        ];
        foreach ($a1cValues as $v) {
            $labs[] = ['name' => 'Hemoglobin A1c', 'value' => $v['value'], 'units' => '%', 'range' => '4.0-6.0', 'abnormal' => $v['abnormal'], 'date' => $v['date']];
        }
        // Monthly INR (24 rows) — abnormal at indices 0, 7, 18.
        $abnormalInr = [0 => true, 7 => true, 18 => true];
        foreach (range(0, 23) as $m) {
            $year = 2026 - intdiv($m, 12);
            $month = 12 - ($m % 12);
            $isAbnormal = isset($abnormalInr[$m]);
            $labs[] = [
                'name' => 'INR',
                'value' => $isAbnormal ? '3.4' : '2.4',
                'units' => '',
                'range' => '2.0-3.0',
                'abnormal' => $isAbnormal ? 'H' : '',
                'date' => sprintf('%04d-%02d-15', $year, $month),
            ];
        }
        // Monthly BMP (24 rows) — abnormal at indices 1, 9, 14, 21.
        $abnormalBmp = [1 => true, 9 => true, 14 => true, 21 => true];
        foreach (range(0, 23) as $m) {
            $year = 2026 - intdiv($m, 12);
            $month = 12 - ($m % 12);
            $isAbnormal = isset($abnormalBmp[$m]);
            $labs[] = [
                'name' => 'Basic Metabolic Panel',
                'value' => $isAbnormal ? '5.4' : '4.2',
                'units' => 'mmol/L',
                'range' => '3.5-5.0',
                'abnormal' => $isAbnormal ? 'H' : '',
                'date' => sprintf('%04d-%02d-15', $year, $month),
            ];
        }
        // Annual lipid panel (2 rows).
        $labs[] = ['name' => 'Lipid Panel', 'value' => '142', 'units' => 'mg/dL', 'range' => '<100', 'abnormal' => 'H', 'date' => '2025-10-08'];
        $labs[] = ['name' => 'Lipid Panel', 'value' => '108', 'units' => 'mg/dL', 'range' => '<100', 'abnormal' => 'H', 'date' => '2024-10-15'];
        // Annual TSH (2 rows).
        $labs[] = ['name' => 'TSH', 'value' => '2.4', 'units' => 'mIU/L', 'range' => '0.4-4.0', 'abnormal' => '', 'date' => '2025-09-20'];
        $labs[] = ['name' => 'TSH', 'value' => '2.1', 'units' => 'mIU/L', 'range' => '0.4-4.0', 'abnormal' => '', 'date' => '2024-09-22'];
        // Sort newest-first.
        usort($labs, static function (array $a, array $b): int {
            $da = $a['date'];
            $db = $b['date'];
            return strcmp($db, $da);
        });
        return $labs;
    }

    /**
     * @return array<string, mixed>
     */
    private static function problem(int $id, string $title, string $diagnosis, string $begdate): array
    {
        return [
            'id'        => $id,
            'title'     => $title,
            'begdate'   => $begdate,
            'enddate'   => null,
            'diagnosis' => $diagnosis,
            'activity'  => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function med(int $id, string $title, ?string $begdate, ?string $enddate, int $active): array
    {
        return [
            'id'       => $id,
            'title'    => $title,
            'begdate'  => $begdate,
            'enddate'  => $enddate,
            'dosage'   => null,
            'route'    => null,
            'size'     => null,
            'interval' => null,
            'drug_id'  => null,
            'active'   => $active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function allergy(int $id, string $title, string $severity, string $reaction, string $begdate): array
    {
        return [
            'id'                  => $id,
            'title'               => $title,
            'begdate'             => $begdate,
            'enddate'             => null,
            'reaction'            => $reaction,
            'reaction_title'      => $reaction,
            'severity'            => $severity,
            'verification_status' => 'confirmed',
        ];
    }
}
