<?php

/**
 * FhirEvidenceSourceTestBuilder — shared test helper for instantiating a
 * FhirEvidenceSource with safe defaults (in-memory token store, mocked HTTP)
 * across the isolated test suite.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Fhir;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\FhirResourceFetcher;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\AllergyIntoleranceMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\ConditionMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\LabObservationMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\PatientMapper;
use OpenEMR\ClinicalCoPilot\Evidence\FhirEvidenceSource;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartFhirClient;
use OpenEMR\ClinicalCoPilot\Smart\SmartToken;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemoryCrypto;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemorySmartDiscoveryCache;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemorySmartTokenStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class FhirEvidenceSourceTestBuilder
{
    public const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';
    public const PATIENT_FHIR_ID = 'pat-123';

    /**
     * Build a FhirEvidenceSource whose resolver always returns null (i.e. no
     * FHIR patient id known). Used to assert the empty-bundle path without
     * spinning up an HTTP mock.
     */
    public static function buildWithEmptyResolver(
        ClockInterface $clock,
        LoggerInterface $logger,
    ): FhirEvidenceSource {
        $client = self::buildClient($clock, /* responses = */ []);

        $observability = new NullObservabilityService();

        return new FhirEvidenceSource(
            fetcher: new FhirResourceFetcher($client, $logger, $observability),
            patientMapper: new PatientMapper(),
            conditionMapper: new ConditionMapper(),
            allergyMapper: new AllergyIntoleranceMapper(),
            labMapper: new LabObservationMapper(),
            clock: $clock,
            logger: $logger,
            observability: $observability,
            patientFhirIdResolver: static fn(int $pid): ?string => null,
        );
    }

    /**
     * Build a FhirEvidenceSource backed by a queue of canned HTTP responses.
     *
     * @param list<Response> $responses Canned MockHandler responses (in order
     *                                  matching the four sequential fetches:
     *                                  Patient, Condition, AllergyIntolerance,
     *                                  Observation).
     */
    public static function buildWithResponses(
        ClockInterface $clock,
        LoggerInterface $logger,
        array $responses,
    ): FhirEvidenceSource {
        $client = self::buildClient($clock, $responses);
        $observability = new NullObservabilityService();

        return new FhirEvidenceSource(
            fetcher: new FhirResourceFetcher($client, $logger, $observability),
            patientMapper: new PatientMapper(),
            conditionMapper: new ConditionMapper(),
            allergyMapper: new AllergyIntoleranceMapper(),
            labMapper: new LabObservationMapper(),
            clock: $clock,
            logger: $logger,
            observability: $observability,
            patientFhirIdResolver: static fn(int $pid): string => self::PATIENT_FHIR_ID,
        );
    }

    /**
     * @param list<Response> $responses
     */
    private static function buildClient(ClockInterface $clock, array $responses): SmartFhirClient
    {
        $slug = SmartClientConfig::issToSlug(self::ISS);
        $config = SmartClientConfig::fromEnv(static function (string $name) use ($slug): string|false {
            return match ($name) {
                SmartClientConfig::ENV_ENABLED => '1',
                SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/cb',
                SmartClientConfig::ENV_ALLOWED_ISS => self::ISS,
                SmartClientConfig::ENV_PREFIX_CLIENT_ID . $slug => 'client-abc',
                SmartClientConfig::ENV_PREFIX_CLIENT_SECRET . $slug => 'secret-xyz',
                default => false,
            };
        });

        $tokenStore = new InMemorySmartTokenStore(new InMemoryCrypto());
        $tokenStore->save(new SmartToken(
            userId: 7,
            fhirIss: self::ISS,
            patientFhirId: self::PATIENT_FHIR_ID,
            accessToken: 'access-1',
            refreshToken: 'refresh-1',
            idToken: 'id-1',
            // Expires far enough in the future that no proactive refresh fires
            // when the test clock is 2026-05-01 12:00:00.
            expiresAt: new \DateTimeImmutable('2026-05-01 13:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch', 'patient/Patient.read'],
            lastRefreshAt: null,
            refreshFailed: false,
        ));

        $discovery = new InMemorySmartDiscoveryCache(static fn(string $iss): array => [
            'authorization_endpoint' => 'https://launch.smarthealthit.org/oauth2/authorize',
            'token_endpoint'         => 'https://launch.smarthealthit.org/oauth2/token',
        ]);

        $handler = new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        $http = new Client(['handler' => $stack]);

        $observability = new NullObservabilityService();

        return new SmartFhirClient(
            config: $config,
            tokenStore: $tokenStore,
            discovery: $discovery,
            httpClient: $http,
            clock: $clock,
            observability: $observability,
            userId: 7,
            fhirIss: self::ISS,
        );
    }
}
