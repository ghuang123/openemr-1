<?php

/**
 * EvidenceSourceFactory — resolves which EvidenceSourceInterface implementation
 * to use for a given Co-Pilot request, based on the COPILOT_EVIDENCE_SOURCE
 * feature flag.
 *
 * Single-tenant v1: takes no tenant parameter. Request-scoped, NOT
 * application-scoped: the legacy assembler is constructed fresh on each
 * forPatient() call so per-request clock/logger semantics match the
 * existing direct-instantiation behavior at call sites.
 *
 * Track 2 wiring: when the flag resolves to `fhir`, the factory constructs
 * a fully-wired FhirEvidenceSource using the supplied $fhirSourceFactory
 * closure. The closure is nullable so call sites that boot before a SMART
 * launch is available (or in environments without the SMART client) still
 * work — when null and the flag is `fhir`, the factory logs a warning and
 * falls back to the SQL adapter. This preserves the off-by-default safety
 * property documented in Track 1.
 *
 * Track 5 wiring: when the flag resolves to `fhir` AND the closure is
 * wired, the factory now returns a HybridEvidenceSource that delegates
 * to BOTH the SQL adapter (for reminders + encounters + notes + vitals
 * + meds + immunizations) AND the closure-built FhirEvidenceSource (for
 * the 4 USCDI core resources). Pure-FHIR mode is no longer a production
 * code path — it remains available for `DualAdapterParityTest` only by
 * direct instantiation. The closure shape is unchanged from Track 2;
 * the WHAT the factory returns changes, not the HOW it gets the FHIR
 * adapter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class EvidenceSourceFactory
{
    private const FLAG_ENV = 'COPILOT_EVIDENCE_SOURCE';

    /** @var 'sql' */
    private const FLAG_DEFAULT = 'sql';

    /** @var list<'sql'|'fhir'> */
    private const VALID_VALUES = ['sql', 'fhir'];

    /** @var 'sql'|'fhir'|null */
    private ?string $lastResolved = null;

    /**
     * @param (\Closure(int):FhirEvidenceSource)|null $fhirSourceFactory Builds a
     *   ready-to-use FhirEvidenceSource for the supplied pid. Nullable: when
     *   absent and the flag is `fhir`, the factory logs a warning and falls
     *   back to the SQL adapter.
     * @param ObservabilityServiceInterface|null $observability Observability
     *   service used by the Track 5 HybridEvidenceSource for span attributes.
     *   Defaults to a NullObservabilityService when not supplied — this keeps
     *   call-site updates non-breaking for Track 5 while still routing real
     *   observability through when the caller wires it.
     * @param bool $extractedFactsEnabled W2/V8d wiring: when true (default),
     *   the factory wraps the chart source with `ExtractedFactsSource` so
     *   facts in `copilot_extracted_facts` flow into the EvidenceBundle
     *   alongside chart data. Set to false to disable (e.g. in tests that
     *   only want to exercise the chart-source path).
     */
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $fhirSourceFactory = null,
        private readonly ?ObservabilityServiceInterface $observability = null,
        private readonly bool $extractedFactsEnabled = true,
    ) {}

    public function forPatient(int $pid): EvidenceSourceInterface
    {
        $resolved = $this->resolveFlag();
        $fhirFactory = $this->fhirSourceFactory;

        if ($resolved === 'fhir' && $fhirFactory === null) {
            $this->logger->warning(
                'COPILOT_EVIDENCE_SOURCE=fhir set, but no FHIR source factory wired; falling back to sql.',
                ['pid' => $pid],
            );
            $resolved = 'sql';
        }

        $this->lastResolved = $resolved;

        if ($resolved === 'sql') {
            return $this->wrapWithExtractedFacts(
                new EvidenceAssembler($this->clock, $this->logger),
            );
        }
        // Narrowed: $resolved === 'fhir' implies $fhirFactory is non-null.
        // The early-return + reassignment above keeps PHPStan's flow analysis
        // happy without an `assert` or annotation.
        /** @var \Closure(int):FhirEvidenceSource $fhirFactory */
        $fhirSource = $fhirFactory($pid);

        // Track 5: wrap the FHIR adapter with the hybrid orchestrator so the
        // production path always returns reminders + encounters + notes +
        // vitals from SQL alongside the FHIR-mapped USCDI core resources.
        // Pure-FHIR mode (no SQL fallback) is no longer a production path.
        $sqlSource = new EvidenceAssembler($this->clock, $this->logger);
        $observability = $this->observability ?? new NullObservabilityService();
        $hybrid = new HybridEvidenceSource(
            sqlAdapter:    $sqlSource,
            fhirAdapter:   $fhirSource,
            logger:        $this->logger,
            observability: $observability,
        );

        // V8d: extracted-facts adapter wraps the chart sources LAST. Order
        // matters — chart sources first (SQL+FHIR), then extracted facts —
        // so D13's most-recent-wins freshness rule downstream sees both
        // signals. Extracted facts append after chart slices in each list.
        return $this->wrapWithExtractedFacts($hybrid);
    }

    /**
     * Wraps the chart source with ExtractedFactsSource when the W2 enrichment
     * is enabled. Pure passthrough when disabled.
     */
    private function wrapWithExtractedFacts(EvidenceSourceInterface $chart): EvidenceSourceInterface
    {
        if (!$this->extractedFactsEnabled) {
            return $chart;
        }
        return new ExtractedFactsSource($chart, $this->logger);
    }

    /**
     * Returns the value resolved by the most recent forPatient() call.
     * Falls back to the default flag value if forPatient() has not yet been called.
     *
     * Used by call sites to tag the active span with the closed-set
     * `openemr.copilot.evidence_source` attribute.
     *
     * @return 'sql'|'fhir'
     */
    public function lastResolved(): string
    {
        return $this->lastResolved ?? self::FLAG_DEFAULT;
    }

    /**
     * @return 'sql'|'fhir'
     */
    private function resolveFlag(): string
    {
        $env = getenv(self::FLAG_ENV);
        if ($env !== false && $env !== '') {
            if ($env === 'sql' || $env === 'fhir') {
                return $env;
            }
            $this->logger->warning('Unknown COPILOT_EVIDENCE_SOURCE value; falling back to sql', [
                'received' => $env,
                'valid_values' => self::VALID_VALUES,
            ]);
        }
        return self::FLAG_DEFAULT;
    }
}
