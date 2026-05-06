<?php

/**
 * Isolated tests for SmartFhirClient — proactive refresh, reactive 401
 * handling, 429 honoring, 5xx retry, telemetry attribution, and
 * SmartReauthRequired propagation.
 *
 * HTTP is mocked via MockHandler. Token store + discovery cache are in-memory.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartRateLimitException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartReauthRequiredException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartUpstreamException;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartFhirClient;
use OpenEMR\ClinicalCoPilot\Smart\SmartToken;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class SmartFhirClientTest extends TestCase
{
    private const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';

    private function buildConfig(bool $enabled = true): SmartClientConfig
    {
        $slug = SmartClientConfig::issToSlug(self::ISS);
        return SmartClientConfig::fromEnv(static function (string $name) use ($slug, $enabled): string|false {
            return match ($name) {
                SmartClientConfig::ENV_ENABLED => $enabled ? '1' : '0',
                SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/cb',
                SmartClientConfig::ENV_ALLOWED_ISS => self::ISS,
                SmartClientConfig::ENV_PREFIX_CLIENT_ID . $slug => 'client-abc',
                SmartClientConfig::ENV_PREFIX_CLIENT_SECRET . $slug => 'secret-xyz',
                default => false,
            };
        });
    }

    private function buildDiscovery(): InMemorySmartDiscoveryCache
    {
        return new InMemorySmartDiscoveryCache(static fn(string $iss): array => [
            'authorization_endpoint' => 'https://launch.smarthealthit.org/oauth2/authorize',
            'token_endpoint'         => 'https://launch.smarthealthit.org/oauth2/token',
        ]);
    }

    private function fixedClock(\DateTimeImmutable $now = new \DateTimeImmutable('2026-05-01 12:00:00 UTC')): ClockInterface
    {
        return new class($now) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    /**
     * @return array{client: Client, observability: RecordingObservabilityService}
     */
    private function http(Response ...$responses): array
    {
        $handler = new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        return [
            'client' => new Client(['handler' => $stack]),
            'observability' => new RecordingObservabilityService(),
        ];
    }

    private function makeFreshToken(string $accessToken = 'access-1'): SmartToken
    {
        // Expires in the far future relative to the fixed clock.
        return new SmartToken(
            userId: 7,
            fhirIss: self::ISS,
            patientFhirId: 'pat-123',
            accessToken: $accessToken,
            refreshToken: 'refresh-1',
            idToken: 'id-1',
            expiresAt: new \DateTimeImmutable('2026-05-01 13:00:00', new \DateTimeZone('UTC')),
            scopes: ['launch', 'patient/Patient.read'],
            lastRefreshAt: null,
            refreshFailed: false,
        );
    }

    private function makeStaleToken(string $accessToken = 'access-stale'): SmartToken
    {
        return new SmartToken(
            userId: 7,
            fhirIss: self::ISS,
            patientFhirId: 'pat-123',
            accessToken: $accessToken,
            refreshToken: 'refresh-1',
            idToken: 'id-1',
            // Expires within REFRESH_LEAD_SECONDS of the fixed clock.
            expiresAt: new \DateTimeImmutable('2026-05-01 12:00:30', new \DateTimeZone('UTC')),
            scopes: ['launch'],
            lastRefreshAt: null,
            refreshFailed: false,
        );
    }

    public function testConstructorThrowsWhenDisabled(): void
    {
        $http = $this->http();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $this->expectException(SmartDisabledException::class);
        new SmartFhirClient(
            config: $this->buildConfig(enabled: false),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );
    }

    public function testGetResourceReturnsBodyOnHappyPath(): void
    {
        $http = $this->http(new Response(200, [], json_encode([
            'resourceType' => 'Patient',
            'id'           => 'pat-123',
            'gender'       => 'female',
        ], JSON_THROW_ON_ERROR)));

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $body = $client->getResource('Patient', 'pat-123');
        $this->assertSame('Patient', $body['resourceType']);
        $this->assertSame('pat-123', $body['id']);

        $attrs = $http['observability']->lastSpanAttributes;
        $this->assertSame('fresh', $attrs['openemr.copilot.smart.token_state'] ?? null);
        $this->assertSame('Patient', $attrs['openemr.copilot.smart.resource_type'] ?? null);
        $this->assertSame(self::ISS, $attrs['openemr.copilot.smart.fhir_iss'] ?? null);
        $this->assertSame(200, $attrs['openemr.copilot.smart.http_status'] ?? null);
    }

    public function testProactiveRefreshHappensWhenTokenExpiresSoon(): void
    {
        $http = $this->http(
            // 1) Refresh response (token endpoint).
            new Response(200, [], json_encode([
                'access_token'  => 'access-fresh',
                'refresh_token' => 'refresh-1',
                'expires_in'    => 3600,
                'scope'         => 'launch patient/Patient.read',
            ], JSON_THROW_ON_ERROR)),
            // 2) Subsequent FHIR GET.
            new Response(200, [], json_encode([
                'resourceType' => 'Patient',
                'id'           => 'pat-123',
            ], JSON_THROW_ON_ERROR)),
        );

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeStaleToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $client->getResource('Patient', 'pat-123');

        $attrs = $http['observability']->lastSpanAttributes;
        $this->assertSame('refreshed', $attrs['openemr.copilot.smart.token_state'] ?? null);
        $this->assertSame('proactive', $attrs['openemr.copilot.smart.refresh_event'] ?? null);

        $persisted = $store->load(7, self::ISS);
        $this->assertSame('access-fresh', $persisted?->accessToken);
    }

    public function testReactive401TriggersRefreshAndRetry(): void
    {
        $http = $this->http(
            // 1) FHIR GET → 401
            new Response(401, [], ''),
            // 2) Refresh response
            new Response(200, [], json_encode([
                'access_token' => 'access-after-refresh',
                'expires_in'   => 3600,
            ], JSON_THROW_ON_ERROR)),
            // 3) FHIR GET retry → 200
            new Response(200, [], json_encode([
                'resourceType' => 'Patient',
                'id'           => 'pat-123',
            ], JSON_THROW_ON_ERROR)),
        );

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $body = $client->getResource('Patient', 'pat-123');
        $this->assertSame('Patient', $body['resourceType']);

        $attrs = $http['observability']->lastSpanAttributes;
        $this->assertSame('refreshed', $attrs['openemr.copilot.smart.token_state'] ?? null);
        $this->assertSame('reactive_401', $attrs['openemr.copilot.smart.refresh_event'] ?? null);
    }

    public function testRefreshFailureRoutesToReauthRequired(): void
    {
        $http = $this->http(
            // 1) FHIR GET → 401
            new Response(401, [], ''),
            // 2) Refresh response → 400 (refresh_token rejected)
            new Response(400, [], json_encode(['error' => 'invalid_grant'], JSON_THROW_ON_ERROR)),
        );

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        try {
            $client->getResource('Patient', 'pat-123');
            $this->fail('Expected SmartReauthRequiredException');
        } catch (SmartReauthRequiredException) {
            // Expected.
        }

        $persisted = $store->load(7, self::ISS);
        $this->assertTrue($persisted?->refreshFailed, 'refresh_failed flag must be set after refresh failure');
    }

    public function testNoTokenOnFileThrowsReauthRequired(): void
    {
        $http = $this->http();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto()); // empty

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $this->expectException(SmartReauthRequiredException::class);
        $client->getResource('Patient', 'pat-123');
    }

    public function testSecond429ThrowsRateLimitException(): void
    {
        $http = $this->http(
            new Response(429, ['Retry-After' => '5'], ''),
            new Response(429, ['Retry-After' => '10'], ''),
        );

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $this->expectException(SmartRateLimitException::class);
        $client->search('Condition', ['patient' => 'pat-123']);
    }

    public function testRepeated5xxThrowsUpstreamException(): void
    {
        $http = $this->http(
            new Response(503, [], ''),
            new Response(503, [], ''),
        );

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $this->expectException(SmartUpstreamException::class);
        $client->search('Observation', ['patient' => 'pat-123', '_count' => 50]);
    }

    public function testSearchAttachesQueryParams(): void
    {
        $http = $this->http(new Response(200, [], json_encode([
            'resourceType' => 'Bundle',
            'entry'        => [],
        ], JSON_THROW_ON_ERROR)));

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $body = $client->search('Condition', ['patient' => 'pat-123']);
        $this->assertSame('Bundle', $body['resourceType']);

        $attrs = $http['observability']->lastSpanAttributes;
        $this->assertSame('Condition', $attrs['openemr.copilot.smart.resource_type'] ?? null);
    }

    public function testTelemetryRequestIdIsUuidv4Shape(): void
    {
        $http = $this->http(new Response(200, [], json_encode([
            'resourceType' => 'Patient',
            'id'           => 'pat-1',
        ], JSON_THROW_ON_ERROR)));

        $store = new InMemorySmartTokenStore(new InMemoryCrypto());
        $store->save($this->makeFreshToken());

        $client = new SmartFhirClient(
            config: $this->buildConfig(),
            tokenStore: $store,
            discovery: $this->buildDiscovery(),
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            observability: $http['observability'],
            userId: 7,
            fhirIss: self::ISS,
        );

        $client->getResource('Patient', 'pat-1');

        $attrs = $http['observability']->lastSpanAttributes;
        $requestId = (string) ($attrs['openemr.copilot.smart.request_id'] ?? '');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $requestId,
        );
    }
}

/**
 * Recording observability service — captures the most recent span attributes
 * so tests can assert on telemetry shape without needing a real exporter.
 */
final class RecordingObservabilityService implements ObservabilityServiceInterface
{
    /** @var array<string, mixed> */
    public array $lastSpanAttributes = [];

    /** @var list<array{name: string, attributes: array<string, mixed>}> */
    public array $events = [];

    public function isEnabled(): bool
    {
        return true;
    }

    public function trace(string $spanName, callable $callback, array $attributes = [], int $spanKind = 0): mixed
    {
        return $callback();
    }

    public function addEvent(string $eventName, array $attributes = []): void
    {
        $this->events[] = ['name' => $eventName, 'attributes' => $attributes];
    }

    public function setCurrentSpanAttributes(array $attributes): void
    {
        $this->lastSpanAttributes = array_merge($this->lastSpanAttributes, $attributes);
    }

    public function currentTraceId(): ?string
    {
        return null;
    }

    public function emitTraceScore(
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $traceId = null,
        ?string $discriminator = null,
    ): void {
    }

    public function emitGeneration(
        string $name,
        string $model,
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        float $costUsd,
    ): void {
    }
}
