<?php

/**
 * EvidenceSourceInterfaceContractTest — locks the EvidenceSourceInterface return shape.
 *
 * Every EvidenceSourceInterface implementation (registered via the factory) must
 * return the same `assemble()` array shape and a non-null EvidenceBundle from
 * `assembleForPatient()`. In Phase 1 of Track 1 the only live implementation
 * is EvidenceAssembler; the FhirEvidenceSource stub deliberately throws.
 *
 * The shape lock is what lets call sites depend on the interface without
 * implementation-specific narrowing — Track 2's FHIR adapter MUST satisfy this
 * test before it can ship.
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
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Evidence\FhirEvidenceSource;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Fhir\FhirEvidenceSourceTestBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * Stubs every fetch* method so the contract test can assert the assembled
 * shape without a live DB. The shape check, not the SQL, is what's locked.
 */
final class StubbedEvidenceAssembler extends EvidenceAssembler
{
    public function fetchMedications(int $pid): array
    {
        return [];
    }

    public function fetchAllergies(int $pid): array
    {
        return [];
    }

    public function fetchRecentEncounters(int $pid): array
    {
        return [];
    }

    public function fetchRecentNotes(int $pid): array
    {
        return [];
    }

    public function fetchProblems(int $pid): array
    {
        return [];
    }

    public function fetchRecentVitals(int $pid): ?array
    {
        return null;
    }

    public function fetchClinicalReminders(int $pid): array
    {
        return [];
    }

    protected function fetchPatientAgeAndSex(int $pid): array
    {
        return [null, null];
    }

    public function fetchRecentLabs(int $pid): array
    {
        return [];
    }

    public function fetchImmunizations(int $pid): array
    {
        return [];
    }

    public function fetchFamilyHistory(int $pid): array
    {
        return [];
    }

    public function fetchSocialHistory(int $pid): ?array
    {
        return null;
    }

    public function fetchProcedures(int $pid): array
    {
        return [];
    }
}

final class EvidenceSourceInterfaceContractTest extends TestCase
{
    private const EXPECTED_ASSEMBLE_KEYS = [
        'pid',
        'medications',
        'allergies',
        'encounters',
        'notes',
        'problems',
        'vitals',
        'reminders',
        'labs',
        'assembled_at',
    ];

    private function buildClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    public function testEvidenceAssemblerImplementsInterface(): void
    {
        // Reflection-based check — bypasses PHPStan's static narrowing so the
        // assertion stays meaningful at the contract-locking layer.
        $implements = class_implements(StubbedEvidenceAssembler::class);
        self::assertIsArray($implements);
        self::assertContains(
            EvidenceSourceInterface::class,
            $implements,
            'EvidenceAssembler must implement EvidenceSourceInterface.',
        );
    }

    public function testFhirEvidenceSourceImplementsInterface(): void
    {
        $implements = class_implements(FhirEvidenceSource::class);
        self::assertIsArray($implements);
        self::assertContains(
            EvidenceSourceInterface::class,
            $implements,
            'FhirEvidenceSource must implement EvidenceSourceInterface.',
        );
    }

    public function testAssembleReturnsLockedShape(): void
    {
        $assembler = new StubbedEvidenceAssembler($this->buildClock(), new NullLogger());

        $result = $assembler->assemble(9001);

        // Canonical-order-insensitive key enumeration: any drift triggers a
        // human-readable diff in test output.
        self::assertEqualsCanonicalizing(
            self::EXPECTED_ASSEMBLE_KEYS,
            array_keys($result),
            'EvidenceSourceInterface::assemble() return shape changed — update interface and all implementations together.',
        );

        self::assertSame(9001, $result['pid']);
    }

    public function testAssembleForPatientReturnsEvidenceBundle(): void
    {
        $assembler = new StubbedEvidenceAssembler($this->buildClock(), new NullLogger());

        $bundle = $assembler->assembleForPatient(9001);

        self::assertSame(9001, $bundle->pid);
        // Sanity check on the bundle's clock-stamped field.
        self::assertSame('2026-05-01 12:00:00', $bundle->assembledAt->format('Y-m-d H:i:s'));
    }

    /**
     * Track 2 replaced the stub with a real implementation. The shape lock
     * remains: a FhirEvidenceSource with no available patient FHIR id (e.g.
     * resolver returns null) returns a well-formed empty bundle rather than
     * throwing — the same guarantee the SQL adapter offers for an empty chart.
     *
     * Detailed FHIR adapter behavior is covered by FhirEvidenceSourceTest.
     */
    public function testFhirEvidenceSourceReturnsLockedShapeForUnknownPatient(): void
    {
        $fhirSource = FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
            $this->buildClock(),
            new NullLogger(),
        );

        $result = $fhirSource->assemble(9001);

        self::assertEqualsCanonicalizing(
            self::EXPECTED_ASSEMBLE_KEYS,
            array_keys($result),
            'FhirEvidenceSource::assemble() shape must match EvidenceSourceInterface contract.',
        );
        self::assertSame(9001, $result['pid']);
    }

    public function testFhirEvidenceSourceAssembleForPatientReturnsBundleWhenResolverEmpty(): void
    {
        $fhirSource = FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
            $this->buildClock(),
            new NullLogger(),
        );

        $bundle = $fhirSource->assembleForPatient(9001);

        self::assertSame(9001, $bundle->pid);
        self::assertSame('2026-05-01 12:00:00', $bundle->assembledAt->format('Y-m-d H:i:s'));
        self::assertSame([], $bundle->problems);
        self::assertSame([], $bundle->reminders, 'Reminders are SQL-only — FHIR source must always return [].');
    }
}
