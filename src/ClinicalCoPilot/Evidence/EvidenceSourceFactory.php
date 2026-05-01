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
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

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
     */
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $fhirSourceFactory = null,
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
            return new EvidenceAssembler($this->clock, $this->logger);
        }
        // Narrowed: $resolved === 'fhir' implies $fhirFactory is non-null.
        // The early-return + reassignment above keeps PHPStan's flow analysis
        // happy without an `assert` or annotation.
        /** @var \Closure(int):FhirEvidenceSource $fhirFactory */
        return $fhirFactory($pid);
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
