<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\PostVisit;

use OpenEMR\ClinicalCoPilot\PostVisit\PostVisitChartWriter;
use PHPUnit\Framework\TestCase;

final class PostVisitChartWriterTest extends TestCase
{
    public function testValidMedicationAddCommitsViaListInsert(): void
    {
        $writer = new FakePostVisitChartWriter();

        $result = $writer->commitProposal($this->medicationAddProposal(), 123);

        $this->assertSame('committed', $result['status']);
        $this->assertCount(1, $writer->listInserts);
        $this->assertSame('medication', $writer->listInserts[0]['type']);
        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $result['proposal_id']);
    }

    public function testDuplicateProposalIdReturnsDuplicate(): void
    {
        $writer = new FakePostVisitChartWriter();
        $writer->duplicateListExternalIds[] = substr('550e8400-e29b-41d4-a716-446655440000', 0, 20);

        $result = $writer->commitProposal($this->medicationAddProposal(), 123);

        $this->assertSame('duplicate', $result['status']);
        $this->assertCount(0, $writer->listInserts);
    }

    public function testVitalWithoutEncounterFailsWithNoEncounter(): void
    {
        $writer = new FakePostVisitChartWriter();
        $writer->latestEncounterId = null;

        $result = $writer->commitProposal($this->vitalAddProposal(), 123);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('no_encounter', $result['error_code']);
        $this->assertCount(0, $writer->vitalInserts);
    }

    public function testMalformedProposalFailsValidation(): void
    {
        $writer = new FakePostVisitChartWriter();
        $proposal = $this->medicationAddProposal();
        $proposal['proposal_id'] = 'not-a-uuid';

        $result = $writer->commitProposal($proposal, 123);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('validation_error', $result['error_code']);
    }

    public function testExceptionDuringListInsertFailsAndAuditsFailure(): void
    {
        $writer = new FakePostVisitChartWriter();
        $writer->throwOnListInsert = true;

        $result = $writer->commitProposal($this->medicationAddProposal(), 123);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('write_error', $result['error_code']);
        $this->assertNotEmpty($writer->auditEvents);
        $this->assertSame(0, $writer->auditEvents[array_key_last($writer->auditEvents)]['success']);
    }

    public function testListInsertColumnsUseEmptyStringsForUnusedOptionalFields(): void
    {
        $writer = new FakePostVisitChartWriter();

        $columns = $writer->listColumnsForTest(
            7,
            'medical_problem',
            ['title' => 'Chest pain', 'begdate' => '2026-05-07'],
            'external-123',
            123
        );

        $this->assertSame('', $columns['diagnosis']);
        $this->assertSame('', $columns['reaction']);
        $this->assertSame('', $columns['severity_al']);
        $this->assertSame('', $columns['comments']);
    }

    public function testCommitProposalSetReturnsResultsForAllProposals(): void
    {
        $writer = new FakePostVisitChartWriter();
        $writer->latestEncounterId = 77;

        $proposalSet = [
            'patient_pid' => 7,
            'proposals' => [
                $this->medicationAddProposal(),
                $this->vitalAddProposal(),
                [
                    'proposal_id' => 'invalid',
                    'category' => 'problem',
                    'operation' => 'add',
                    'fields' => ['title' => 'HTN', 'begdate' => '2026-05-01'],
                ],
            ],
        ];

        $result = $writer->commitProposalSet($proposalSet, 123);

        $this->assertCount(3, $result['results']);
        $this->assertSame(2, $result['committed']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $writer->beginCount);
        $this->assertSame(1, $writer->commitCount);
    }

    /**
     * @return array<string, mixed>
     */
    private function medicationAddProposal(): array
    {
        return [
            'proposal_id' => '550e8400-e29b-41d4-a716-446655440000',
            'patient_pid' => 7,
            'category' => 'medication',
            'operation' => 'add',
            'fields' => [
                'title' => 'Lisinopril',
                'begdate' => '2026-05-01',
                'dosage' => '10mg',
                'frequency' => 'once daily',
                'route' => 'oral',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vitalAddProposal(): array
    {
        return [
            'proposal_id' => '550e8400-e29b-41d4-a716-446655440001',
            'patient_pid' => 7,
            'category' => 'vital',
            'operation' => 'add',
            'fields' => [
                'bps' => 152,
                'bpd' => 96,
                'weight' => null,
                'temperature' => null,
                'pulse' => 74,
                'measurement_at_utc' => '2026-05-01T18:00:00Z',
            ],
        ];
    }
}

final class FakePostVisitChartWriter extends PostVisitChartWriter
{
    /** @var list<array<string, mixed>> */
    public array $listInserts = [];
    /** @var list<array<string, mixed>> */
    public array $vitalInserts = [];
    /** @var list<string> */
    public array $duplicateListExternalIds = [];
    /** @var list<string> */
    public array $duplicateVitalExternalIds = [];
    /** @var list<array<string, mixed>> */
    public array $auditEvents = [];

    public bool $throwOnListInsert = false;
    public ?int $latestEncounterId = 99;
    public int $beginCount = 0;
    public int $commitCount = 0;

    protected function isDuplicateListExternalId(int $pid, string $type, string $externalId): bool
    {
        return in_array($externalId, $this->duplicateListExternalIds, true);
    }

    protected function isDuplicateVitalExternalId(int $pid, string $externalId): bool
    {
        return in_array($externalId, $this->duplicateVitalExternalIds, true);
    }

    protected function insertListRecord(int $pid, string $type, array $fields, string $externalId, int $userId): int
    {
        if ($this->throwOnListInsert) {
            throw new \RuntimeException('simulated insert failure');
        }
        $this->listInserts[] = compact('pid', 'type', 'fields', 'externalId', 'userId');
        return count($this->listInserts);
    }

    protected function updateListRecord(int $pid, int $existingId, string $type, array $fields, int $userId): int
    {
        return 1;
    }

    protected function discontinueListRecord(int $existingId, string $type, string $endDate): int
    {
        return 1;
    }

    protected function findLatestEncounterId(int $pid): ?int
    {
        return $this->latestEncounterId;
    }

    protected function insertVitalForEncounter(int $pid, int $encounterId, array $vitalFields, string $externalId, int $userId): int
    {
        $this->vitalInserts[] = compact('pid', 'encounterId', 'vitalFields', 'externalId', 'userId');
        return count($this->vitalInserts);
    }

    protected function beginTransaction(): void
    {
        $this->beginCount++;
    }

    protected function commitTransaction(): void
    {
        $this->commitCount++;
    }

    protected function emitAuditLog(array $payload): void
    {
        $this->auditEvents[] = $payload;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function listColumnsForTest(int $pid, string $type, array $fields, string $externalId, int $userId): array
    {
        return $this->buildListColumns($pid, $type, $fields, $externalId, $userId);
    }
}
