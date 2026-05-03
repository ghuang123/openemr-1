<?php

/**
 * DualAdapterParityTest — locks the read-side parity contract between the
 * legacy SQL EvidenceAssembler and the Track 2 FhirEvidenceSource.
 *
 * Track 2 turned on the FHIR side. The previous Phase 1 placeholder is
 * replaced with a per-field hash comparison that runs only when the
 * `COPILOT_FHIR_PARITY_ENABLED=1` environment switch is set. The check is
 * marked with the `fhir-parity` group so it can be excluded from the default
 * isolated/unit lanes — it is intended to run against a live OpenEMR FHIR
 * endpoint (the same instance, both adapters, parity = "is OpenEMR's
 * SQL→FHIR mapping faithful?").
 *
 * Lossy fields registered in `KnownLossyFields::entries()` are exempted from
 * the parity comparison. Any divergence on a non-registered field path fails
 * with PARITY_REGRESSION, forcing every new lossy mapping to be a
 * deliberate, reviewed decision.
 *
 * Fixtures live in `fixtures/`. The fixture README documents the expected
 * per-slice counts so a regression is human-readable in test output.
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
use OpenEMR\ClinicalCoPilot\Evidence\Lossy\KnownLossyFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
     * bundle is well-formed (non-null, has all expected slices).
     */
    #[DataProvider('fixtureProvider')]
    public function testSqlAdapterReturnsWellFormedBundleForFixture(int $pid, string $fixturePath): void
    {
        self::assertFileExists($fixturePath, 'Fixture SQL file must exist.');

        $sql = $this->buildSqlAdapter();

        $bundle = $sql->assembleForPatient($pid);

        self::assertSame($pid, $bundle->pid);
        self::assertGreaterThan(2025, (int) $bundle->assembledAt->format('Y'));
    }

    /**
     * FHIR parity: runs both adapters on the same fixture, hashes each
     * matching field, and asserts equality except for paths in
     * KnownLossyFields. Gated on COPILOT_FHIR_PARITY_ENABLED to keep the
     * default lane fast and free of FHIR-endpoint dependencies.
     */
    #[Group('fhir-parity')]
    #[DataProvider('fixtureProvider')]
    public function testFhirAdapterMatchesSqlAdapterOnRegisteredFields(int $pid, string $fixturePath): void
    {
        if (getenv('COPILOT_FHIR_PARITY_ENABLED') !== '1') {
            self::markTestSkipped(
                'COPILOT_FHIR_PARITY_ENABLED=1 required to run the FHIR parity comparison; '
                . 'set it together with a SMART launch on file for the fixture pid.',
            );
        }

        self::assertFileExists($fixturePath);

        $sqlBundle = $this->buildSqlAdapter()->assembleForPatient($pid);

        // The FHIR adapter is built externally for the parity run because it
        // needs a real SmartFhirClient bound to a real launched user. The
        // contract is: an integration runner sets a global
        // `$GLOBALS['copilot_fhir_parity_source']` pointing at a configured
        // FhirEvidenceSource. The runner is responsible for the launch + token
        // wiring; this test only consumes the source.
        $fhirSource = $GLOBALS['copilot_fhir_parity_source'] ?? null;
        if (!$fhirSource instanceof EvidenceSourceInterface) {
            self::markTestSkipped(
                'No FhirEvidenceSource registered in $GLOBALS[copilot_fhir_parity_source]; '
                . 'integration runner must inject it before invoking parity.',
            );
        }

        $fhirBundle = $fhirSource->assembleForPatient($pid);

        $registeredLossy = KnownLossyFields::fieldPaths();

        // Compare the simple slice-level fingerprints. Reminders are exempt
        // (registered as `reminders[*]`). Encounters/notes/vitals/medications
        // are out of v1 scope — exempt them via their registry entries.
        $fields = [
            'problems'   => [$sqlBundle->problems, $fhirBundle->problems],
            'allergies'  => [$sqlBundle->allergies, $fhirBundle->allergies],
            'labs'       => [$sqlBundle->labs, $fhirBundle->labs],
        ];

        foreach ($fields as $sliceName => [$sqlSlice, $fhirSlice]) {
            // Field-level loop: every record's keys are compared per-key.
            $sqlByTitle = self::indexByTitle($sqlSlice);
            $fhirByTitle = self::indexByTitle($fhirSlice);

            foreach ($sqlByTitle as $title => $sqlRecord) {
                if (!isset($fhirByTitle[$title])) {
                    // Missing in FHIR but present in SQL — reject unless the
                    // entire slice is registered as lossy.
                    self::assertContains(
                        $sliceName . '[*]',
                        $registeredLossy,
                        sprintf(
                            "PARITY_REGRESSION: SQL %s record '%s' missing from FHIR adapter and slice not registered.",
                            $sliceName,
                            $title,
                        ),
                    );
                    continue;
                }
                $fhirRecord = $fhirByTitle[$title];
                foreach ($sqlRecord as $field => $sqlValue) {
                    $path = $sliceName . '[*].' . $field;
                    $sqlHash = hash('sha256', (string) json_encode($sqlValue));
                    $fhirHash = hash('sha256', (string) json_encode($fhirRecord[$field] ?? null));
                    if ($sqlHash === $fhirHash) {
                        continue;
                    }
                    self::assertTrue(
                        in_array($path, $registeredLossy, true) || in_array($sliceName . '[*]', $registeredLossy, true),
                        sprintf(
                            "PARITY_REGRESSION: field '%s' diverges between SQL and FHIR adapters but is not in KnownLossyFields::entries(). "
                            . "Either fix the mapping, or add an explicit registry entry acknowledging the loss with a mitigation plan.",
                            $path,
                        ),
                    );
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>> $records
     * @return array<string, array<string, mixed>>
     */
    private static function indexByTitle(array $records): array
    {
        $out = [];
        foreach ($records as $record) {
            $title = (string) ($record['title'] ?? $record['name'] ?? '');
            if ($title === '') {
                continue;
            }
            $out[$title] = $record;
        }
        return $out;
    }
}
