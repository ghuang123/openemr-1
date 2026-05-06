<?php

/**
 * HybridEvidenceSourceTest — locks the Track 5 hybrid orchestrator behavior:
 *   - SQL slices win for non-FHIR-owned resources.
 *   - FHIR slices win for the 4 USCDI core resources.
 *   - Reminders ALWAYS come from SQL (locked carve-out, runtime-asserted).
 *   - Empty FHIR bundle → SQL slices stand alone, FHIR-owned slices empty.
 *   - FHIR adapter throw propagates (verifier handles via CannotAnswer).
 *   - Span attributes record fhir/sql/merged slice presence + reminders_source=sql.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Evidence\HybridEvidenceSource;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stand-in evidence source returning a caller-supplied bundle. Used to
 * compose deterministic SQL/FHIR delegates without a database or HTTP.
 */
final class StaticEvidenceSource implements EvidenceSourceInterface
{
    public function __construct(private readonly EvidenceBundle $bundle) {}

    /**
     * @return array{
     *     pid: int,
     *     medications: list<array<string, mixed>>,
     *     allergies: list<array<string, mixed>>,
     *     encounters: list<array<string, mixed>>,
     *     notes: list<array<string, mixed>>,
     *     problems: list<array<string, mixed>>,
     *     vitals: array<string, mixed>|null,
     *     reminders: list<array<string, mixed>>,
     *     labs: list<array<string, mixed>>,
     *     assembled_at: \DateTimeImmutable
     * }
     */
    public function assemble(int $pid): array
    {
        return [
            'pid'          => $this->bundle->pid,
            'medications'  => $this->bundle->medications,
            'allergies'    => $this->bundle->allergies,
            'encounters'   => $this->bundle->encounters,
            'notes'        => $this->bundle->notes,
            'problems'     => $this->bundle->problems,
            'vitals'       => $this->bundle->vitals,
            'reminders'    => $this->bundle->reminders,
            'labs'         => $this->bundle->labs,
            'assembled_at' => $this->bundle->assembledAt,
        ];
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        return $this->bundle;
    }
}

/**
 * Evidence source that throws on every call. Used to assert exception
 * propagation paths without an HTTP mock.
 */
final class ThrowingEvidenceSource implements EvidenceSourceInterface
{
    public function __construct(private readonly \Throwable $throwable) {}

    public function assemble(int $pid): array
    {
        throw $this->throwable;
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        throw $this->throwable;
    }
}

/**
 * Evidence source that fails the test if any reminders accessor is hit.
 * Used to lock the carve-out: reminders MUST come from the SQL delegate.
 */
final class RemindersForbiddenEvidenceSource implements EvidenceSourceInterface
{
    public function __construct(private readonly EvidenceBundle $bundle) {}

    public function assemble(int $pid): array
    {
        // Reminders is part of the assemble() shape, but the hybrid never
        // pulls reminders from this delegate's bundle — it pulls them from
        // the SQL delegate. So returning a sentinel here is safe; if the
        // hybrid ever uses it for reminders, the assertion in the test
        // body catches the leak.
        return [
            'pid'          => $this->bundle->pid,
            'medications'  => $this->bundle->medications,
            'allergies'    => $this->bundle->allergies,
            'encounters'   => $this->bundle->encounters,
            'notes'        => $this->bundle->notes,
            'problems'     => $this->bundle->problems,
            'vitals'       => $this->bundle->vitals,
            'reminders'    => [['__poison__' => 'fhir-reminders-leak']],
            'labs'         => $this->bundle->labs,
            'assembled_at' => $this->bundle->assembledAt,
        ];
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        // Returns a poison reminders array. If the hybrid ever sources
        // reminders from this delegate the merged bundle will contain
        // the poison row, which the test asserts is absent.
        return new EvidenceBundle(
            pid:          $this->bundle->pid,
            medications:  $this->bundle->medications,
            allergies:    $this->bundle->allergies,
            encounters:   $this->bundle->encounters,
            notes:        $this->bundle->notes,
            problems:     $this->bundle->problems,
            vitals:       $this->bundle->vitals,
            reminders:    [
                [
                    'category'   => 'POISON',
                    'item'       => 'fhir-reminders-leak',
                    'due_status' => 'should-not-appear',
                ],
            ],
            labs:         $this->bundle->labs,
            assembledAt:  $this->bundle->assembledAt,
        );
    }
}

/**
 * Recording observability stub for span-attribute assertions.
 */
final class HybridRecordingObservability implements ObservabilityServiceInterface
{
    public bool $enabled = true;
    /** @var array<string, mixed> */
    public array $attributes = [];

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed {
        $this->attributes = array_merge($this->attributes, $attributes);
        return $callback();
    }

    public function addEvent(string $eventName, array $attributes = []): void
    {
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function setCurrentSpanAttributes(array $attributes): void
    {
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function currentTraceId(): ?string
    {
        return null;
    }

    public function emitTraceScore(
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $traceId = null,
        ?string $discriminator = null,
    ): void {
    }

    public function emitGeneration(
        string $name,
        string $model,
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        float $costUsd,
    ): void {
    }
}

final class HybridEvidenceSourceTest extends TestCase
{
    private function fixedTimestamp(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * @param  list<array<string, mixed>> $allergies
     * @param  list<array<string, mixed>> $problems
     * @param  list<array<string, mixed>> $labs
     */
    private function fhirBundle(
        int $pid,
        array $allergies = [],
        array $problems = [],
        array $labs = [],
    ): EvidenceBundle {
        return new EvidenceBundle(
            pid:          $pid,
            medications:  [],
            allergies:    $allergies,
            encounters:   [],
            notes:        [],
            problems:     $problems,
            vitals:       null,
            reminders:    [],
            labs:         $labs,
            assembledAt:  $this->fixedTimestamp(),
        );
    }

    private function sqlBundle(int $pid): EvidenceBundle
    {
        return new EvidenceBundle(
            pid:          $pid,
            medications:  [
                ['id' => 1, 'title' => 'Lisinopril 10mg', 'begdate' => '2025-01-01',
                 'enddate' => null, 'dosage' => '10mg', 'route' => 'PO',
                 'size' => null, 'interval' => 'daily', 'drug_id' => null, 'active' => 1],
            ],
            // SQL allergies are present but the hybrid MUST swap to FHIR's slice.
            allergies:    [
                ['id' => 99, 'title' => 'SQL-allergy-should-be-overridden', 'begdate' => null,
                 'enddate' => null, 'reaction' => null, 'reaction_title' => null,
                 'severity' => null, 'verification_status' => null],
            ],
            encounters:   [
                ['id' => 7, 'date' => '2025-12-01', 'reason' => 'Annual',
                 'facility' => 'Main Clinic', 'provider_id' => 3],
            ],
            notes:        [
                ['id' => 17, 'date' => '2025-12-01', 'body' => 'BP 142/88', 'encounter_id' => 7],
            ],
            // SQL problems are present but the hybrid MUST swap to FHIR's slice.
            problems:     [
                ['id' => 88, 'title' => 'SQL-problem-should-be-overridden', 'begdate' => null,
                 'enddate' => null, 'diagnosis' => null, 'activity' => null],
            ],
            vitals:       [
                'date' => '2025-12-01', 'bps' => 142, 'bpd' => 88, 'weight' => 175.0,
                'BMI' => 27.0, 'pulse' => 72, 'temperature' => 98.6,
            ],
            reminders:    [
                ['category' => 'Disease Management', 'item' => 'HbA1c overdue',
                 'due_status' => 'past_due'],
            ],
            // SQL labs are present but the hybrid MUST swap to FHIR's slice.
            labs:         [
                ['name' => 'SQL-lab-should-be-overridden', 'value' => '0',
                 'units' => '', 'range' => null, 'abnormal' => null, 'date' => null],
            ],
            assembledAt:  $this->fixedTimestamp(),
        );
    }

    private function buildHybrid(
        EvidenceSourceInterface $sql,
        EvidenceSourceInterface $fhir,
        ?HybridRecordingObservability $observability = null,
    ): HybridEvidenceSource {
        return new HybridEvidenceSource(
            sqlAdapter:    $sql,
            fhirAdapter:   $fhir,
            logger:        new NullLogger(),
            observability: $observability ?? new HybridRecordingObservability(),
        );
    }

    public function testFhirSlicesWinForFhirOwnedResources(): void
    {
        $fhirAllergies = [
            ['id' => 50, 'title' => 'Penicillin', 'begdate' => null, 'enddate' => null,
             'reaction' => 'rash', 'reaction_title' => 'Rash',
             'severity' => 'moderate', 'verification_status' => 'confirmed'],
        ];
        $fhirProblems = [
            ['id' => 1, 'title' => 'Hypertension', 'begdate' => '2024-01-01',
             'enddate' => null, 'diagnosis' => 'I10', 'activity' => 1],
        ];
        $fhirLabs = [
            ['name' => 'HbA1c', 'value' => '7.2', 'units' => '%',
             'range' => '4.0-5.6', 'abnormal' => 'H', 'date' => '2025-11-15'],
        ];

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new StaticEvidenceSource(
                $this->fhirBundle(9001, $fhirAllergies, $fhirProblems, $fhirLabs)
            ),
        );

        $bundle = $hybrid->assembleForPatient(9001);

        self::assertSame($fhirAllergies, $bundle->allergies, 'FHIR allergies must override SQL allergies.');
        self::assertSame($fhirProblems, $bundle->problems, 'FHIR problems must override SQL problems.');
        self::assertSame($fhirLabs, $bundle->labs, 'FHIR labs must override SQL labs.');
    }

    public function testSqlSlicesWinForNonFhirOwnedResources(): void
    {
        $sqlBundle = $this->sqlBundle(9001);
        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($sqlBundle),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001)),
        );

        $bundle = $hybrid->assembleForPatient(9001);

        self::assertSame($sqlBundle->medications, $bundle->medications);
        self::assertSame($sqlBundle->encounters, $bundle->encounters);
        self::assertSame($sqlBundle->notes, $bundle->notes);
        self::assertSame($sqlBundle->vitals, $bundle->vitals);
    }

    public function testRemindersAlwaysComeFromSqlEvenWhenFhirAdapterReturnsValue(): void
    {
        // The poison FHIR adapter returns a sentinel reminder row. If the
        // hybrid ever takes reminders from the FHIR delegate, the merged
        // bundle will contain the poison row, which this test rejects.
        $sqlBundle = $this->sqlBundle(9001);
        $poisonFhir = new EvidenceBundle(
            pid:          9001,
            medications:  [],
            allergies:    [],
            encounters:   [],
            notes:        [],
            problems:     [],
            vitals:       null,
            reminders:    [
                ['category' => 'POISON', 'item' => 'fhir-reminders-leak',
                 'due_status' => 'should-not-appear'],
            ],
            labs:         [],
            assembledAt:  $this->fixedTimestamp(),
        );

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($sqlBundle),
            fhir: new RemindersForbiddenEvidenceSource($poisonFhir),
        );

        $bundle = $hybrid->assembleForPatient(9001);

        self::assertSame(
            $sqlBundle->reminders,
            $bundle->reminders,
            'Reminders must come from SQL adapter exclusively (locked carve-out).',
        );
        foreach ($bundle->reminders as $reminder) {
            self::assertNotSame(
                'POISON',
                $reminder['category'] ?? null,
                'FHIR-sourced reminder leaked into merged bundle — locked invariant violated.',
            );
        }
    }

    public function testEmptyFhirBundleLeavesSqlSlicesIntactAndFhirSlicesEmpty(): void
    {
        // E.g. new patient with no SMART launch on file: FHIR returns an
        // empty bundle. Hybrid output should still have all SQL slices.
        $sqlBundle = $this->sqlBundle(9001);
        $emptyFhir = $this->fhirBundle(9001);

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($sqlBundle),
            fhir: new StaticEvidenceSource($emptyFhir),
        );

        $bundle = $hybrid->assembleForPatient(9001);

        // SQL-owned slices preserved.
        self::assertSame($sqlBundle->medications, $bundle->medications);
        self::assertSame($sqlBundle->encounters, $bundle->encounters);
        self::assertSame($sqlBundle->notes, $bundle->notes);
        self::assertSame($sqlBundle->vitals, $bundle->vitals);
        self::assertSame($sqlBundle->reminders, $bundle->reminders);

        // FHIR-owned slices empty (FHIR returned nothing — no SQL fallback).
        self::assertSame([], $bundle->allergies);
        self::assertSame([], $bundle->problems);
        self::assertSame([], $bundle->labs);
    }

    public function testFhirAdapterThrowPropagates(): void
    {
        // Verifier downstream converts to VerificationStatus::CannotAnswer.
        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new ThrowingEvidenceSource(new \RuntimeException('FHIR upstream timeout')),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('FHIR upstream timeout');
        $hybrid->assembleForPatient(9001);
    }

    public function testSqlAdapterThrowPropagates(): void
    {
        // SQL failure makes the briefing impossible — reminders alone
        // are clinically load-bearing. Let it propagate.
        $hybrid = $this->buildHybrid(
            sql:  new ThrowingEvidenceSource(new \RuntimeException('DB connection lost')),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001)),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DB connection lost');
        $hybrid->assembleForPatient(9001);
    }

    public function testAssembleReturnsLockedShape(): void
    {
        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001)),
        );

        $result = $hybrid->assemble(9001);

        self::assertEqualsCanonicalizing(
            ['pid', 'medications', 'allergies', 'encounters', 'notes',
             'problems', 'vitals', 'reminders', 'labs', 'assembled_at'],
            array_keys($result),
            'HybridEvidenceSource::assemble() shape must match EvidenceSourceInterface contract.',
        );
        self::assertSame(9001, $result['pid']);
    }

    public function testTelemetryRecordsRemindersSourceSql(): void
    {
        $observability = new HybridRecordingObservability();
        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001)),
            observability: $observability,
        );

        $hybrid->assembleForPatient(9001);

        // The runtime assertion: reminders_source attribute MUST be 'sql'.
        self::assertSame(
            'sql',
            $observability->attributes['openemr.copilot.evidence_source.hybrid.reminders_source'] ?? null,
            'reminders_source span attribute must equal "sql" — locked invariant.',
        );
    }

    public function testTelemetryRecordsSlicePresenceWithoutPhi(): void
    {
        $fhirAllergies = [
            ['id' => 50, 'title' => 'Penicillin', 'begdate' => null, 'enddate' => null,
             'reaction' => null, 'reaction_title' => null,
             'severity' => null, 'verification_status' => null],
        ];
        $observability = new HybridRecordingObservability();

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001, $fhirAllergies)),
            observability: $observability,
        );

        $hybrid->assembleForPatient(9001);

        $merged = $observability->attributes['openemr.copilot.evidence_source.hybrid.merged_slices']
            ?? null;
        self::assertIsString($merged);
        // Non-empty slices in the merged bundle: medications (sql),
        // allergies (fhir), encounters (sql), notes (sql), vitals (sql),
        // reminders (sql). Problems + labs empty in this scenario.
        self::assertStringContainsString('medications', $merged);
        self::assertStringContainsString('allergies', $merged);
        self::assertStringContainsString('encounters', $merged);
        self::assertStringContainsString('notes', $merged);
        self::assertStringContainsString('vitals', $merged);
        self::assertStringContainsString('reminders', $merged);
        // PHI-clean: only slice names appear. No row contents.
        self::assertStringNotContainsString('Penicillin', $merged);
        self::assertStringNotContainsString('Lisinopril', $merged);

        $fhirAttr = $observability->attributes['openemr.copilot.evidence_source.hybrid.fhir_slices_present']
            ?? null;
        self::assertSame('allergies', $fhirAttr);

        $sqlAttr = $observability->attributes['openemr.copilot.evidence_source.hybrid.sql_slices_present']
            ?? null;
        self::assertIsString($sqlAttr);
        self::assertStringContainsString('reminders', $sqlAttr);
    }

    public function testTelemetrySkippedWhenObservabilityDisabled(): void
    {
        $observability = new HybridRecordingObservability();
        $observability->enabled = false;

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(9001)),
            fhir: new StaticEvidenceSource($this->fhirBundle(9001)),
            observability: $observability,
        );

        $bundle = $hybrid->assembleForPatient(9001);

        // Bundle still assembled, just no telemetry recorded.
        self::assertSame(9001, $bundle->pid);
        self::assertSame([], $observability->attributes);
    }

    public function testAssembledAtTimestampComesFromSqlDelegate(): void
    {
        // The SQL fetch is the cache-invalidation anchor — its assembledAt
        // is what the merged bundle inherits. Mid-visit nurse note edits
        // change the SQL bundle hash; the FHIR fetch is independent of that.
        $sqlTime = new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
        $fhirTime = new \DateTimeImmutable('1999-01-01 00:00:00', new \DateTimeZone('UTC'));

        $sqlBundle = new EvidenceBundle(
            pid: 9001, medications: [], allergies: [], encounters: [],
            notes: [], problems: [], vitals: null, reminders: [], labs: [],
            assembledAt: $sqlTime,
        );
        $fhirBundle = new EvidenceBundle(
            pid: 9001, medications: [], allergies: [], encounters: [],
            notes: [], problems: [], vitals: null, reminders: [], labs: [],
            assembledAt: $fhirTime,
        );

        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($sqlBundle),
            fhir: new StaticEvidenceSource($fhirBundle),
        );

        $merged = $hybrid->assembleForPatient(9001);

        self::assertEquals($sqlTime, $merged->assembledAt, 'Merged assembledAt must be SQL adapter\'s.');
    }

    public function testPidIsPreserved(): void
    {
        $hybrid = $this->buildHybrid(
            sql:  new StaticEvidenceSource($this->sqlBundle(424242)),
            fhir: new StaticEvidenceSource($this->fhirBundle(424242)),
        );

        $bundle = $hybrid->assembleForPatient(424242);

        self::assertSame(424242, $bundle->pid);
    }
}
