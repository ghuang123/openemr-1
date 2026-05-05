<?php

/**
 * EvidenceSourceFactoryTest — locks COPILOT_EVIDENCE_SOURCE flag resolution.
 *
 * Covers:
 *  - default (unset env) → SQL adapter
 *  - explicit `sql` → SQL adapter
 *  - explicit `fhir` → FHIR stub
 *  - unknown value → warning logged + fall back to SQL
 *  - lastResolved() reflects most recent forPatient() call
 *  - PHI-clean closed-set assertion: adversarial env values never escape {sql, fhir}
 *
 * The closed-set assertion folds in what would otherwise be a separate
 * EvidenceSourceFactoryTelemetryTest — the value flowing into the
 * `openemr.copilot.evidence_source` span attribute MUST always be a member
 * of the closed enum so it cannot leak PHI.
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
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Evidence\ExtractedFactsSource;
use OpenEMR\ClinicalCoPilot\Evidence\FhirEvidenceSource;
use OpenEMR\ClinicalCoPilot\Evidence\HybridEvidenceSource;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * Minimal PSR-3 buffer logger for warning-assertion in this test.
 */
final class BufferLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $entries = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = [
            'level'   => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final class EvidenceSourceFactoryTest extends TestCase
{
    private const FLAG_ENV = 'COPILOT_EVIDENCE_SOURCE';

    private ?string $originalEnv = null;

    protected function setUp(): void
    {
        // Snapshot whatever the env had so we can restore it.
        $current = getenv(self::FLAG_ENV);
        $this->originalEnv = $current === false ? null : $current;
        // Always start with the env unset for deterministic tests.
        putenv(self::FLAG_ENV);
    }

    protected function tearDown(): void
    {
        if ($this->originalEnv === null) {
            putenv(self::FLAG_ENV);
        } else {
            putenv(self::FLAG_ENV . '=' . $this->originalEnv);
        }
    }

    private function buildClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    private function buildFactory(?LoggerInterface $logger = null): EvidenceSourceFactory
    {
        // Track 2: factory now accepts an optional FHIR-source builder. The
        // default test build supplies a stand-in closure that returns a stub
        // FhirEvidenceSource via the shared test builder so the `'fhir'`
        // branch is exercisable without HTTP wiring.
        //
        // V8d: pass `extractedFactsEnabled: false` so this suite continues to
        // assert the chart-source resolution contract directly. The wrapping
        // behavior is covered by the ExtractedFactsSource wiring assertions
        // below (and by ExtractedFactsSourceTest's coverage of the wrapped
        // bundle merge).
        return new EvidenceSourceFactory(
            clock: $this->buildClock(),
            logger: $logger ?? new BufferLogger(),
            fhirSourceFactory: static fn(int $pid): FhirEvidenceSource => \OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Fhir\FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
                clock: new class implements ClockInterface {
                    public function now(): \DateTimeImmutable
                    {
                        return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
                    }
                },
                logger: new \Psr\Log\NullLogger(),
            ),
            extractedFactsEnabled: false,
        );
    }

    private function buildFactoryWithoutFhir(?LoggerInterface $logger = null): EvidenceSourceFactory
    {
        return new EvidenceSourceFactory(
            clock: $this->buildClock(),
            logger: $logger ?? new BufferLogger(),
            extractedFactsEnabled: false,
        );
    }

    public function testDefaultFlagReturnsSqlAdapter(): void
    {
        $factory = $this->buildFactory();

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(EvidenceAssembler::class, $source);
        self::assertSame('sql', $factory->lastResolved());
    }

    public function testExplicitSqlFlagReturnsSqlAdapter(): void
    {
        putenv(self::FLAG_ENV . '=sql');
        $factory = $this->buildFactory();

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(EvidenceAssembler::class, $source);
        self::assertSame('sql', $factory->lastResolved());
    }

    public function testExplicitFhirFlagReturnsHybridSource(): void
    {
        // Track 5: when the flag resolves to `fhir`, the factory now returns
        // a HybridEvidenceSource (not pure FhirEvidenceSource). Pure-FHIR is
        // available only via direct instantiation in tests.
        putenv(self::FLAG_ENV . '=fhir');
        $factory = $this->buildFactory();

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(HybridEvidenceSource::class, $source);
        self::assertSame('fhir', $factory->lastResolved());
    }

    public function testFhirFlagWithoutFhirSourceFactoryFallsBackToSqlWithWarning(): void
    {
        putenv(self::FLAG_ENV . '=fhir');
        $logger = new BufferLogger();
        $factory = $this->buildFactoryWithoutFhir($logger);

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(EvidenceAssembler::class, $source);
        self::assertSame('sql', $factory->lastResolved(), 'Missing fhir factory must fall back to sql.');

        $warnings = array_filter(
            $logger->entries,
            static fn(array $e): bool => $e['level'] === 'warning'
        );
        self::assertNotEmpty($warnings, 'Expected a warning when fhir flag set without fhir factory.');
        $entry = array_values($warnings)[0];
        self::assertStringContainsString('no FHIR source factory wired', $entry['message']);
    }

    public function testUnknownValueLogsWarningAndFallsBackToSql(): void
    {
        putenv(self::FLAG_ENV . '=garbage');
        $logger = new BufferLogger();
        $factory = $this->buildFactory($logger);

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(EvidenceAssembler::class, $source);
        self::assertSame('sql', $factory->lastResolved());

        $warnings = array_filter(
            $logger->entries,
            static fn(array $e): bool => $e['level'] === 'warning'
        );
        self::assertNotEmpty($warnings, 'Expected a warning entry for unknown flag value.');

        $entry = array_values($warnings)[0];
        self::assertStringContainsString('Unknown COPILOT_EVIDENCE_SOURCE', $entry['message']);
        self::assertSame('garbage', $entry['context']['received'] ?? null);
        self::assertSame(['sql', 'fhir'], $entry['context']['valid_values'] ?? null);
    }

    public function testLastResolvedReflectsMostRecentForPatientCall(): void
    {
        $factory = $this->buildFactory();

        // Default before any call:
        self::assertSame('sql', $factory->lastResolved());

        putenv(self::FLAG_ENV . '=fhir');
        $factory->forPatient(9001);
        self::assertSame('fhir', $factory->lastResolved());

        putenv(self::FLAG_ENV . '=sql');
        $factory->forPatient(9001);
        self::assertSame('sql', $factory->lastResolved());

        putenv(self::FLAG_ENV . '=garbage');
        $factory->forPatient(9001);
        self::assertSame('sql', $factory->lastResolved(), 'Garbage falls back to sql.');
    }

    /**
     * PHI-clean closed-set: every adversarial env value still resolves to
     * a member of {sql, fhir}. This is the property that lets call sites
     * tag the active span with the resolved value safely.
     */
    public function testLastResolvedAlwaysInClosedSetForAdversarialInput(): void
    {
        $adversarial = [
            'empty'             => '',
            'uppercase garbage' => 'GARBAGE',
            'trailing space'    => 'sql ',
            'leading space'     => ' sql',
            'uppercase sql'     => 'SQL',
            'fhir trailing ws'  => 'fhir ',
            'random binary'     => "\x01\x02\x03",
            'sql injection'     => "sql' OR 1=1",
            'fhir mixed case'   => 'FHIR',
        ];

        foreach ($adversarial as $label => $value) {
            putenv(self::FLAG_ENV . '=' . $value);
            $factory = $this->buildFactory();
            $factory->forPatient(9001);

            self::assertContains(
                $factory->lastResolved(),
                ['sql', 'fhir'],
                sprintf('Adversarial value "%s" leaked outside closed set.', $label),
            );
        }
    }

    /**
     * V8d: when `extractedFactsEnabled` is left at its default (true), the
     * factory wraps the chart source with `ExtractedFactsSource` so facts in
     * `copilot_extracted_facts` flow into the EvidenceBundle alongside chart
     * data. This is the production-default wiring.
     */
    public function testExtractedFactsEnabledByDefaultWrapsSqlAdapter(): void
    {
        $factory = new EvidenceSourceFactory(
            clock: $this->buildClock(),
            logger: new BufferLogger(),
            // extractedFactsEnabled defaults to true.
        );

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(ExtractedFactsSource::class, $source);
    }

    /**
     * V8d: when extracted-facts wrapping is disabled (test mode), the
     * factory returns the chart source directly — verifying the opt-out
     * path documented on the constructor.
     */
    public function testExtractedFactsDisabledReturnsChartSourceDirectly(): void
    {
        $factory = new EvidenceSourceFactory(
            clock: $this->buildClock(),
            logger: new BufferLogger(),
            extractedFactsEnabled: false,
        );

        $source = $factory->forPatient(9001);

        self::assertInstanceOf(EvidenceAssembler::class, $source);
    }
}
