<?php

/**
 * FhirSourceFactoryBuilder — composes the closure that the
 * EvidenceSourceFactory consumes to construct a FhirEvidenceSource on
 * demand.
 *
 * Track 5 deviation #2 (closure-based wiring) split the FHIR adapter's
 * heavy dependencies (SmartFhirClient + token store + clock + logger +
 * mappers) away from the EvidenceSourceFactory's constructor. Each call
 * site that wants FHIR-mode evidence wires its own closure; the factory
 * stays oblivious to SMART internals.
 *
 * This builder centralises the closure shape so the 3 production call
 * sites (`clinical_copilot_ajax.php` briefing, `clinical_copilot_ajax.php`
 * post-visit, `CoPilotRestController.php`) cannot drift apart.
 *
 * Feature gate: returns null unless `COPILOT_FHIR_CLIENT_ENABLED=1`. When
 * the flag is off, the factory falls back to SQL — no SmartFhirClient is
 * ever instantiated.
 *
 * Behavior when flag is on but no SMART token is on file: the closure
 * fires (factory thinks FHIR is wired), but the FhirEvidenceSource then
 * receives `patientFhirId = null` from the resolver and returns an empty
 * bundle. The hybrid orchestrator falls through to SQL data on its own.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Fhir;

use GuzzleHttp\Client as GuzzleClient;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\AllergyIntoleranceMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\ConditionMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\LabObservationMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\PatientMapper;
use OpenEMR\ClinicalCoPilot\Evidence\FhirEvidenceSource;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartDiscoveryCache;
use OpenEMR\ClinicalCoPilot\Smart\SmartFhirClient;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\ClinicalCoPilot\Smart\SmartTokenStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class FhirSourceFactoryBuilder
{
    /**
     * Build the closure consumed by EvidenceSourceFactory's third arg.
     *
     * Returns null when COPILOT_FHIR_CLIENT_ENABLED is not truthy or when
     * the SMART config doesn't have a recognized issuer for the user. In
     * either case the caller leaves the EvidenceSourceFactory's third arg
     * as null and the factory falls back to SQL.
     *
     * Resolution of the per-user SMART token is deferred to closure-call
     * time: looking up "the" token at call-site boot would race with the
     * SMART launch flow (token might not exist yet on first request).
     *
     * @return (\Closure(int):FhirEvidenceSource)|null
     */
    public static function build(
        int $userId,
        ClockInterface $clock,
        LoggerInterface $logger,
        ?ObservabilityServiceInterface $observability = null,
    ): ?\Closure {
        $rawFlag = getenv('COPILOT_FHIR_CLIENT_ENABLED');
        if (!is_string($rawFlag) || !in_array(strtolower(trim($rawFlag)), ['1', 'true', 'yes', 'on'], true)) {
            return null;
        }

        // Validate SMART config at builder time so we fail fast at boot
        // rather than at first chart open. If the operator turned the flag
        // on but didn't configure issuers, fall back to SQL with a warning
        // — same posture the EvidenceSourceFactory takes for a null closure.
        $config = SmartClientConfig::fromEnv();
        if (!$config->enabled || $config->allowedIssuers === []) {
            $logger->warning(
                'COPILOT_FHIR_CLIENT_ENABLED set, but SmartClientConfig is unusable; closure will not be wired.',
                ['enabled' => $config->enabled, 'issuer_count' => count($config->allowedIssuers)],
            );
            return null;
        }

        $observability ??= new NullObservabilityService();

        // v1 single-tenant: take the first allowed issuer as the active
        // SMART context. Track 6 will replace this with a per-user launch-
        // context lookup once multi-EHR is on the table.
        $iss = $config->allowedIssuers[0];

        // Capture by closure: each call constructs a fresh FhirEvidenceSource
        // bound to (userId, iss). We construct the SMART client lazily inside
        // the closure so the off-path (closure exists but never invoked) does
        // not pay the Guzzle / discovery cost. Discovery + token store are
        // re-created per closure invocation; this keeps the builder stateless
        // and avoids any session-scoped APCU surprises across pids.
        return static function (int $pid) use ($userId, $clock, $logger, $observability, $config, $iss): FhirEvidenceSource {
            $tokenStore = new SmartTokenStore(ServiceContainer::getCrypto());
            $httpClient = new GuzzleClient();
            $discovery = new SmartDiscoveryCache(
                static function (string $issuer) use ($httpClient): array {
                    $response = $httpClient->request('GET', rtrim($issuer, '/') . '/.well-known/smart-configuration', [
                        'headers'         => ['Accept' => 'application/json'],
                        'connect_timeout' => 10,
                        'timeout'         => 20,
                    ]);
                    $body = (string) $response->getBody();
                    $decoded = json_decode($body, true);
                    if (!is_array($decoded)) {
                        throw new \RuntimeException('SMART discovery returned non-JSON');
                    }
                    /** @var array<string, mixed> $decoded */
                    return $decoded;
                },
            );

            $smartClient = new SmartFhirClient(
                config:        $config,
                tokenStore:    $tokenStore,
                discovery:     $discovery,
                httpClient:    $httpClient,
                clock:         $clock,
                observability: $observability,
                userId:        $userId,
                fhirIss:       $iss,
            );

            $fetcher = new FhirResourceFetcher($smartClient, $logger, $observability);

            // Resolver: look up the patient's FHIR id from the SMART token
            // row keyed by (userId, iss). Returns null when no launch is on
            // file — the FhirEvidenceSource then ships an empty bundle and
            // the hybrid orchestrator falls through to SQL data.
            $resolver = static function (int $pid) use ($tokenStore, $userId, $iss): ?string {
                $token = $tokenStore->load($userId, $iss);
                return $token?->patientFhirId;
            };

            return new FhirEvidenceSource(
                fetcher:               $fetcher,
                patientMapper:         new PatientMapper(),
                conditionMapper:       new ConditionMapper(),
                allergyMapper:         new AllergyIntoleranceMapper(),
                labMapper:             new LabObservationMapper(),
                clock:                 $clock,
                logger:                $logger,
                observability:         $observability,
                patientFhirIdResolver: $resolver,
            );
        };
    }
}
