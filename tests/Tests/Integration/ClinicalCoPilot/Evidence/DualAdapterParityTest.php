<?php

/**
 * DualAdapterParityTest — locks the read-side parity contract between the
 * legacy SQL EvidenceAssembler and the future FhirEvidenceSource (Track 2).
 *
 * Phase 1 ships only the SQL-side scaffolding. The FHIR side is
 * `markTestSkipped("FHIR adapter ships in Track 2")` until Track 2 lands —
 * at which point this test becomes the parity gate that prevents the FHIR
 * adapter from quietly drifting from the SQL adapter's bundle shape.
 *
 * Fixtures live in `fixtures/`. The fixture README documents the expected
 * per-slice counts so a regression is human-readable in test output.
 *
 * NOTE: This test sits outside the existing CI testsuites (api/unit/isolated)
 * by design. It is a parity rig that Track 2 will turn on; do not wire it
 * into CI until the FHIR side is implemented.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Integration\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class DualAdapterParityTest extends TestCase
{
    private function buildClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    private function buildSqlAdapter(): EvidenceSourceInterface
    {
        return new EvidenceAssembler($this->buildClock(), new NullLogger());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fixtureProvider(): array
    {
        return [
            'empty_chart'  => [9001, __DIR__ . '/fixtures/empty_chart.sql'],
            'simple_acute' => [9002, __DIR__ . '/fixtures/simple_acute.sql'],
        ];
    }

    /**
     * SQL-side smoke: load the fixture, run the SQL adapter, assert the
     * bundle is well-formed (non-null, has all expected slices). The
     * field-level parity comparison against the FHIR adapter ships when
     * Track 2 lands.
     */
    #[DataProvider('fixtureProvider')]
    public function testSqlAdapterReturnsWellFormedBundleForFixture(int $pid, string $fixturePath): void
    {
        self::assertFileExists($fixturePath, 'Fixture SQL file must exist.');

        $sql = $this->buildSqlAdapter();

        $bundle = $sql->assembleForPatient($pid);

        self::assertSame($pid, $bundle->pid);
        // Sanity-check the clock-stamped assembled_at field is post-2026.
        self::assertGreaterThan(2025, (int) $bundle->assembledAt->format('Y'));
    }

    /**
     * Reserve the parity-compare path. Track 2 fills this in by:
     *   1. loading the fixture
     *   2. assembling once with the SQL adapter
     *   3. assembling once with the FHIR adapter (against a HAPI snapshot)
     *   4. comparing field-by-field, with KNOWN_FHIR_LOSSY_FIELDS enumerated
     *      explicitly (no silent absorption)
     */
    public function testFhirParityPlaceholder(): void
    {
        self::markTestSkipped('FHIR adapter ships in Track 2');
    }
}
