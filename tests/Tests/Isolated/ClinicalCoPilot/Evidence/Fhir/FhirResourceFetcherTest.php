<?php

/**
 * FhirResourceFetcherTest — locks the 4-resource fetch orchestration.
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
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartUpstreamException;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartFhirClient;
use OpenEMR\ClinicalCoPilot\Smart\SmartToken;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemoryCrypto;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemorySmartDiscoveryCache;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart\InMemorySmartTokenStore;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class FhirResourceFetcherTest extends TestCase
{
    private const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';
    private const PATIENT_FHIR_ID = 'pat-123';

    private function fixedClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    /**
     * @param list<Response> $responses
     */
    private function buildClient(array $responses): SmartFhirClient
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
            expiresAt: new \DateTimeImmutable('2026-05-01 13:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch'],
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

        return new SmartFhirClient(
            config: $config,
            tokenStore: $tokenStore,
            discovery: $discovery,
            httpClient: $http,
            clock: $this->fixedClock(),
            observability: new NullObservabilityService(),
            userId: 7,
            fhirIss: self::ISS,
        );
    }

    /**
     * @param list<array<string, mixed>> $resources
     */
    private function searchBundle(string $resourceType, array $resources): string
    {
        $entries = [];
        foreach ($resources as $resource) {
            $entries[] = ['resource' => $resource];
        }
        return json_encode([
            'resourceType' => 'Bundle',
            'type'         => 'searchset',
            'entry'        => $entries,
        ], JSON_THROW_ON_ERROR);
    }

    public function testFetchesAllFourResourceTypes(): void
    {
        $client = $this->buildClient([
            // 1. Patient
            new Response(200, [], json_encode([
                'resourceType' => 'Patient',
                'id'           => self::PATIENT_FHIR_ID,
                'gender'       => 'female',
            ], JSON_THROW_ON_ERROR)),
            // 2. Condition search
            new Response(200, [], $this->searchBundle('Condition', [
                ['resourceType' => 'Condition', 'id' => '1', 'code' => ['text' => 'HTN']],
                ['resourceType' => 'Condition', 'id' => '2', 'code' => ['text' => 'DM']],
            ])),
            // 3. AllergyIntolerance search
            new Response(200, [], $this->searchBundle('AllergyIntolerance', [
                ['resourceType' => 'AllergyIntolerance', 'id' => '50', 'code' => ['text' => 'Penicillin']],
            ])),
            // 4. Observation lab search
            new Response(200, [], $this->searchBundle('Observation', [
                ['resourceType' => 'Observation', 'id' => '900'],
            ])),
        ]);

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $bundle = $fetcher->fetchAllForPatient(self::PATIENT_FHIR_ID);

        self::assertNotNull($bundle->patient);
        self::assertSame(self::PATIENT_FHIR_ID, $bundle->patient['id'] ?? null);
        self::assertCount(2, $bundle->conditions);
        self::assertCount(1, $bundle->allergies);
        self::assertCount(1, $bundle->labObservations);
    }

    public function testEmptyPatientFhirIdReturnsEmptyBundleWithoutHttp(): void
    {
        $client = $this->buildClient([]); // no responses queued — no HTTP should fire.

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $bundle = $fetcher->fetchAllForPatient('');

        self::assertNull($bundle->patient);
        self::assertSame([], $bundle->conditions);
        self::assertSame([], $bundle->allergies);
        self::assertSame([], $bundle->labObservations);
    }

    public function testPatient404TreatedAsAbsent(): void
    {
        $client = $this->buildClient([
            new Response(404, [], '{"resourceType":"OperationOutcome"}'),
            new Response(200, [], $this->searchBundle('Condition', [])),
            new Response(200, [], $this->searchBundle('AllergyIntolerance', [])),
            new Response(200, [], $this->searchBundle('Observation', [])),
        ]);

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $bundle = $fetcher->fetchAllForPatient(self::PATIENT_FHIR_ID);

        self::assertNull($bundle->patient);
        self::assertSame([], $bundle->conditions);
    }

    public function testSearch404TreatedAsEmpty(): void
    {
        $client = $this->buildClient([
            new Response(200, [], json_encode(['resourceType' => 'Patient', 'id' => self::PATIENT_FHIR_ID], JSON_THROW_ON_ERROR)),
            new Response(404, [], '{"resourceType":"OperationOutcome"}'),
            new Response(200, [], $this->searchBundle('AllergyIntolerance', [])),
            new Response(200, [], $this->searchBundle('Observation', [])),
        ]);

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $bundle = $fetcher->fetchAllForPatient(self::PATIENT_FHIR_ID);

        self::assertSame([], $bundle->conditions);
    }

    public function testNon404UpstreamErrorPropagates(): void
    {
        $client = $this->buildClient([
            new Response(403, [], ''),
        ]);

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $this->expectException(SmartUpstreamException::class);
        $fetcher->fetchAllForPatient(self::PATIENT_FHIR_ID);
    }

    public function testBundleWithoutEntryReturnsEmptyList(): void
    {
        $client = $this->buildClient([
            new Response(200, [], json_encode(['resourceType' => 'Patient', 'id' => self::PATIENT_FHIR_ID], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['resourceType' => 'Bundle', 'type' => 'searchset'], JSON_THROW_ON_ERROR)),
            new Response(200, [], $this->searchBundle('AllergyIntolerance', [])),
            new Response(200, [], $this->searchBundle('Observation', [])),
        ]);

        $fetcher = new FhirResourceFetcher(
            client: $client,
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
        );

        $bundle = $fetcher->fetchAllForPatient(self::PATIENT_FHIR_ID);

        self::assertSame([], $bundle->conditions);
    }
}
