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

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function forPatient(int $pid): EvidenceSourceInterface
    {
        $resolved = $this->resolveFlag();
        $this->lastResolved = $resolved;

        return match ($resolved) {
            'sql'  => new EvidenceAssembler($this->clock, $this->logger),
            'fhir' => new FhirEvidenceSource(),
        };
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
