<?php

/**
 * EvidenceAssemblerPhase1Test — covers the four Phase 1 fetcher reshape paths.
 *
 * The fetchers themselves call QueryUtils, which requires a live DB and is
 * out of scope for isolated tests. The deterministic reshape logic
 * (dedupe-by-CVX, sparse family-history columns, social-history null
 * collapse, procedure-row mapping) is extracted as protected methods on the
 * assembler; this test exposes them via a Testable subclass and drives them
 * with synthetic input. The shape these helpers return IS the contract every
 * downstream surface (verifier, prompt, fallback) depends on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * Exposes the protected reshape helpers so tests can drive them without a
 * live DB. The concrete EvidenceAssembler stays narrow; this subclass is a
 * test-only seam.
 */
final class TestableEvidenceAssemblerPhase1 extends EvidenceAssembler
{
    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *     id: int,
     *     cvx: string|null,
     *     name: string,
     *     date: string|null,
     *     note: string|null
     * }>
     */
    public function publicDedupeImmunizationsByCvx(array $rows): array
    {
        return $this->dedupeImmunizationsByCvx($rows);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return list<array{
     *     relation: string,
     *     condition: string,
     *     age_of_onset: string|null,
     *     deceased_age: string|null
     * }>
     */
    public function publicReshapeFamilyHistoryRow(?array $row): array
    {
        return $this->reshapeFamilyHistoryRow($row);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{
     *     tobacco_status: string|null,
     *     alcohol_status: string|null,
     *     drugs_status: string|null,
     *     occupation: string|null,
     *     exercise: string|null,
     *     last_updated: string|null
     * }|null
     */
    public function publicReshapeSocialHistoryRow(?array $row): ?array
    {
        return $this->reshapeSocialHistoryRow($row);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *     procedure_name: string,
     *     ordered_date: string|null,
     *     result_status: string|null,
     *     report_date: string|null
     * }>
     */
    public function publicReshapeProcedureRows(array $rows): array
    {
        return $this->reshapeProcedureRows($rows);
    }

    public function publicIsPhase1Enabled(): bool
    {
        return $this->isPhase1Enabled();
    }
}

final class EvidenceAssemblerPhase1Test extends TestCase
{
    private TestableEvidenceAssemblerPhase1 $assembler;

    protected function setUp(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 00:00:00');
            }
        };

        $this->assembler = new TestableEvidenceAssemblerPhase1($clock, new NullLogger());
    }

    // ------------------------------------------------------------------
    // Immunizations: most-recent per CVX
    // ------------------------------------------------------------------

    public function testFetchImmunizationsReturnsLatestPerCvx(): void
    {
        // Input is in the same order the SQL ORDER BY produces:
        // administered_date DESC, id DESC.
        $rows = [
            ['id' => 5, 'cvx' => '141', 'administered_date' => '2024-10-01', 'note' => 'flu 2024'],
            ['id' => 4, 'cvx' => '141', 'administered_date' => '2023-10-04', 'note' => 'flu 2023'],
            ['id' => 3, 'cvx' => '141', 'administered_date' => '2022-09-30', 'note' => null],
            ['id' => 2, 'cvx' => '20',  'administered_date' => '2010-04-12', 'note' => 'Tdap'],
            ['id' => 1, 'cvx' => null,  'administered_date' => '2015-01-15', 'note' => 'unknown brand'],
        ];

        $result = $this->assembler->publicDedupeImmunizationsByCvx($rows);

        // 1 latest 141 + 1 latest 20 + 1 orphan-no-cvx = 3 rows.
        self::assertCount(3, $result);
        self::assertSame('141', $result[0]['cvx']);
        self::assertSame('2024-10-01', $result[0]['date']);
        self::assertSame('flu 2024', $result[0]['note']);
        self::assertSame('20', $result[1]['cvx']);
        self::assertNull($result[2]['cvx'], 'Orphan rows (no CVX) should be retained');
    }

    public function testFetchImmunizationsReturnsEmptyListWhenNoRows(): void
    {
        self::assertSame([], $this->assembler->publicDedupeImmunizationsByCvx([]));
    }

    // ------------------------------------------------------------------
    // Family history: structured columns only, skips empty fields
    // ------------------------------------------------------------------

    public function testFetchFamilyHistoryStructuredColumnsOnly(): void
    {
        $row = [
            'history_mother'    => 'Diabetes type 2; HTN',
            'history_father'    => 'CAD',
            'history_siblings'  => '',
            'history_offspring' => null,
            'history_spouse'    => '   ',
        ];

        $result = $this->assembler->publicReshapeFamilyHistoryRow($row);

        // Only mother + father remain (siblings empty, offspring null, spouse whitespace).
        self::assertCount(2, $result);
        self::assertSame('mother', $result[0]['relation']);
        self::assertSame('Diabetes type 2; HTN', $result[0]['condition']);
        self::assertNull($result[0]['age_of_onset']);
        self::assertNull($result[0]['deceased_age']);
        self::assertSame('father', $result[1]['relation']);
        self::assertSame('CAD', $result[1]['condition']);
    }

    public function testFetchFamilyHistoryReturnsEmptyListWhenNoRow(): void
    {
        self::assertSame([], $this->assembler->publicReshapeFamilyHistoryRow(null));
    }

    public function testFetchFamilyHistoryReturnsEmptyListWhenAllColumnsEmpty(): void
    {
        $row = [
            'history_mother'    => '',
            'history_father'    => '',
            'history_siblings'  => null,
            'history_offspring' => null,
            'history_spouse'    => '',
        ];

        self::assertSame([], $this->assembler->publicReshapeFamilyHistoryRow($row));
    }

    // ------------------------------------------------------------------
    // Social history: latest snapshot, null when every field empty
    // ------------------------------------------------------------------

    public function testFetchSocialHistoryReturnsLatestRow(): void
    {
        $row = [
            'tobacco'            => 'Former smoker, quit 2018',
            'alcohol'            => '2 drinks/week',
            'recreational_drugs' => 'Denies',
            'exercise_patterns'  => 'Walks 30 min daily',
            'occupation'         => 'Retired teacher',
            'last_updated'       => '2026-04-15',
        ];

        $result = $this->assembler->publicReshapeSocialHistoryRow($row);

        self::assertNotNull($result);
        self::assertSame('Former smoker, quit 2018', $result['tobacco_status']);
        self::assertSame('2 drinks/week', $result['alcohol_status']);
        self::assertSame('Denies', $result['drugs_status']);
        self::assertSame('Walks 30 min daily', $result['exercise']);
        self::assertSame('Retired teacher', $result['occupation']);
        self::assertSame('2026-04-15', $result['last_updated']);
    }

    public function testFetchSocialHistoryReturnsNullWhenNoRow(): void
    {
        self::assertNull($this->assembler->publicReshapeSocialHistoryRow(null));
    }

    public function testFetchSocialHistoryReturnsNullWhenAllFieldsEmpty(): void
    {
        $row = [
            'tobacco'            => '',
            'alcohol'            => null,
            'recreational_drugs' => '',
            'exercise_patterns'  => null,
            'occupation'         => '',
            'last_updated'       => null,
        ];

        self::assertNull(
            $this->assembler->publicReshapeSocialHistoryRow($row),
            'Empty row must collapse to null so renderers suppress the section',
        );
    }

    public function testFetchSocialHistoryPartialFieldsRetained(): void
    {
        // Only tobacco populated — last_updated absent. Section should still render.
        $row = [
            'tobacco'            => 'Never smoker',
            'alcohol'            => null,
            'recreational_drugs' => null,
            'exercise_patterns'  => null,
            'occupation'         => null,
            'last_updated'       => null,
        ];

        $result = $this->assembler->publicReshapeSocialHistoryRow($row);

        self::assertNotNull($result);
        self::assertSame('Never smoker', $result['tobacco_status']);
        self::assertNull($result['alcohol_status']);
        self::assertNull($result['last_updated']);
    }

    // ------------------------------------------------------------------
    // Procedures: structural reshape (limit/order is the SQL fetcher's job)
    // ------------------------------------------------------------------

    public function testFetchProceduresReshapeProducesStructuredRows(): void
    {
        // SQL already orders newest-first and limits to 10; this helper just maps shape.
        $rows = [
            ['procedure_name' => 'Lipid Panel',  'date_ordered' => '2026-04-15', 'report_status' => 'complete', 'date_report' => '2026-04-16'],
            ['procedure_name' => 'CBC',          'date_ordered' => '2026-03-10', 'report_status' => 'complete', 'date_report' => '2026-03-11'],
            ['procedure_name' => 'BMP',          'date_ordered' => '2026-02-20', 'report_status' => '',         'date_report' => null],
            ['procedure_name' => 'A1c',          'date_ordered' => null,         'report_status' => null,       'date_report' => null],
        ];

        $result = $this->assembler->publicReshapeProcedureRows($rows);

        self::assertCount(4, $result);
        self::assertSame('Lipid Panel', $result[0]['procedure_name']);
        self::assertSame('2026-04-15',  $result[0]['ordered_date']);
        self::assertSame('complete',    $result[0]['result_status']);
        self::assertSame('2026-04-16',  $result[0]['report_date']);

        // Pending order: empty result_status normalized to null so renderers can
        // detect "no report yet" without checking for empty string.
        self::assertNull($result[2]['result_status']);
        self::assertNull($result[2]['report_date']);

        // Order with no date_ordered (e.g. legacy import) survives with null.
        self::assertSame('A1c', $result[3]['procedure_name']);
        self::assertNull($result[3]['ordered_date']);
    }

    public function testFetchProceduresReshapeEmptyInput(): void
    {
        self::assertSame([], $this->assembler->publicReshapeProcedureRows([]));
    }

    // ------------------------------------------------------------------
    // Feature flag: COPILOT_PHASE1_EVIDENCE_ENABLED defaults to ON
    // ------------------------------------------------------------------

    public function testIsPhase1EnabledDefaultOn(): void
    {
        $original = getenv('COPILOT_PHASE1_EVIDENCE_ENABLED');
        putenv('COPILOT_PHASE1_EVIDENCE_ENABLED');
        try {
            self::assertTrue(
                $this->assembler->publicIsPhase1Enabled(),
                'Phase 1 fetchers must be enabled by default (no env var set)',
            );
        } finally {
            if ($original === false) {
                putenv('COPILOT_PHASE1_EVIDENCE_ENABLED');
            } else {
                putenv('COPILOT_PHASE1_EVIDENCE_ENABLED=' . $original);
            }
        }
    }

    public function testIsPhase1EnabledRespectsZero(): void
    {
        $original = getenv('COPILOT_PHASE1_EVIDENCE_ENABLED');
        putenv('COPILOT_PHASE1_EVIDENCE_ENABLED=0');
        try {
            self::assertFalse(
                $this->assembler->publicIsPhase1Enabled(),
                'Setting flag to 0 must disable Phase 1 fetchers',
            );
        } finally {
            if ($original === false) {
                putenv('COPILOT_PHASE1_EVIDENCE_ENABLED');
            } else {
                putenv('COPILOT_PHASE1_EVIDENCE_ENABLED=' . $original);
            }
        }
    }

    // ------------------------------------------------------------------
    // assembleForPatient: age + sex populated from fetchPatientAgeAndSex
    // ------------------------------------------------------------------

    public function testAssembleForPatientPopulatesPatientAgeAndSex(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 00:00:00');
            }
        };

        $assembler = new class ($clock, new NullLogger()) extends \OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler {
            protected function fetchPatientAgeAndSex(int $pid): array
            {
                return [19, 'Female'];
            }

            protected function fetchMedications(int $pid): array { return []; }

            protected function fetchAllergies(int $pid): array { return []; }

            protected function fetchRecentEncounters(int $pid): array { return []; }

            protected function fetchRecentNotes(int $pid): array { return []; }

            protected function fetchProblems(int $pid): array { return []; }

            protected function fetchRecentVitals(int $pid): ?array { return null; }

            protected function fetchClinicalReminders(int $pid): array { return []; }

            protected function fetchRecentLabs(int $pid): array { return []; }

            protected function fetchImmunizations(int $pid): array { return []; }

            protected function fetchFamilyHistory(int $pid): array { return []; }

            protected function fetchSocialHistory(int $pid): ?array { return null; }

            protected function fetchProcedures(int $pid): array { return []; }
        };

        $bundle = $assembler->assembleForPatient(3);

        self::assertSame(19, $bundle->patientAgeYears);
        self::assertSame('Female', $bundle->patientSex);
    }
}
