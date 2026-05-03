<?php

/**
 * Isolated tests for SmartCallbackHandler — state validation, code exchange,
 * token persistence. HTTP is mocked via GuzzleHttp\Handler\MockHandler.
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
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use OpenEMR\ClinicalCoPilot\Smart\SmartCallbackHandler;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartIdTokenVerifier;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class SmartCallbackHandlerTest extends TestCase
{
    private const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';

    private function buildConfig(): SmartClientConfig
    {
        $slug = SmartClientConfig::issToSlug(self::ISS);
        return SmartClientConfig::fromEnv(static function (string $name) use ($slug): string|false {
            return match ($name) {
                SmartClientConfig::ENV_ENABLED => '1',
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
     * @return array{handler: MockHandler, client: Client}
     */
    private function mockHttp(Response ...$responses): array
    {
        $handler = new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        $client = new Client(['handler' => $stack]);
        return ['handler' => $handler, 'client' => $client];
    }

    private function primeSession(): InMemorySmartLaunchSession
    {
        $session = new InMemorySmartLaunchSession(userId: 7);
        $session->setLaunchContext([
            'iss'           => self::ISS,
            'launch'        => 'launch-tok',
            'state'         => 'state-xyz',
            'code_verifier' => 'verifier-abc',
            'created_at'    => time(),
        ]);
        return $session;
    }

    public function testSuccessfulCodeExchangePersistsToken(): void
    {
        // No id_token in this fixture — the bare code-exchange flow does not
        // require it and tests for the new JWKS-verifier path live below.
        $http = $this->mockHttp(new Response(200, [], json_encode([
            'access_token'  => 'access-1',
            'refresh_token' => 'refresh-1',
            'expires_in'    => 3600,
            'scope'         => 'launch openid patient/Patient.read',
            'patient'       => 'pat-123',
        ], JSON_THROW_ON_ERROR)));

        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        $token = $handler->handle('the-code', 'state-xyz');

        $this->assertSame('access-1', $token->accessToken);
        $this->assertSame('refresh-1', $token->refreshToken);
        $this->assertSame('pat-123', $token->patientFhirId);
        $this->assertSame(7, $token->userId);
        $this->assertSame(self::ISS, $token->fhirIss);
        $this->assertContains('patient/Patient.read', $token->scopes);

        $persisted = $store->load(7, self::ISS);
        $this->assertNotNull($persisted);
        $this->assertSame('access-1', $persisted->accessToken);

        // Launch context cleared after successful handoff.
        $this->assertNull($session->getLaunchContext());
    }

    public function testStateMismatchThrowsAndClearsSession(): void
    {
        $http = $this->mockHttp(); // No request expected.
        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        try {
            $handler->handle('the-code', 'WRONG-state');
            $this->fail('Expected SmartLaunchFailedException');
        } catch (SmartLaunchFailedException) {
            // Expected.
        }

        $this->assertNull($session->getLaunchContext(), 'session must be cleared on state mismatch');
    }

    public function testMissingLaunchContextThrows(): void
    {
        $http = $this->mockHttp();
        $session = new InMemorySmartLaunchSession(); // No launch context primed.
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $handler->handle('the-code', 'state-xyz');
    }

    public function testTokenEndpointNonJsonThrows(): void
    {
        $http = $this->mockHttp(new Response(200, [], '<html>oops</html>'));
        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $handler->handle('the-code', 'state-xyz');
    }

    public function testMissingAccessTokenThrows(): void
    {
        $http = $this->mockHttp(new Response(200, [], json_encode([
            'expires_in' => 3600,
            // 'access_token' missing
        ], JSON_THROW_ON_ERROR)));

        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $handler->handle('the-code', 'state-xyz');
    }

    public function testNoUserLoggedInThrows(): void
    {
        $http = $this->mockHttp();
        $session = new InMemorySmartLaunchSession(userId: null);
        $session->setLaunchContext([
            'iss' => self::ISS,
            'launch' => null,
            'state' => 'state-xyz',
            'code_verifier' => 'verifier',
            'created_at' => time(),
        ]);
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $handler->handle('the-code', 'state-xyz');
    }

    public function testIdTokenPresentWithoutVerifierFailsClosed(): void
    {
        // SECURITY: a token response with an id_token is invalid in
        // production unless a verifier is wired. The handler must refuse
        // to persist rather than silently skip cryptographic checks.
        $http = $this->mockHttp(new Response(200, [], json_encode([
            'access_token' => 'access-1',
            'id_token'     => 'forged-but-untested-jwt',
            'expires_in'   => 3600,
            'patient'      => 'pat-123',
        ], JSON_THROW_ON_ERROR)));
        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            // idTokenVerifier intentionally null
        );

        try {
            $handler->handle('the-code', 'state-xyz');
            $this->fail('Expected SmartLaunchFailedException for unverified id_token');
        } catch (SmartLaunchFailedException $e) {
            $this->assertStringContainsString('no verifier wired', $e->getMessage());
        }
        // No token persisted (fail closed).
        $this->assertNull($store->load(7, self::ISS));
    }

    public function testIdTokenIsVerifiedAndPersistedWhenValid(): void
    {
        // Build a real RS256 JWT against a test key, hand a matching JWKS
        // cache to the verifier, and confirm the callback handler accepts
        // it and persists the SMART token.
        $rsa = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $details = openssl_pkey_get_details($rsa);
        $this->assertIsArray($details);
        /** @var array{n: string, e: string} $rsaDetails */
        $rsaDetails = $details['rsa'];

        $kid = 'cb-test-key';
        $jwk = [
            'kty' => 'RSA',
            'kid' => $kid,
            'alg' => 'RS256',
            'use' => 'sig',
            'n'   => self::base64Url($rsaDetails['n']),
            'e'   => self::base64Url($rsaDetails['e']),
        ];

        $now = (new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $payload = [
            'iss' => self::ISS,
            'aud' => 'client-abc',
            'sub' => 'cerner-user-42',
            'exp' => $now + 3600,
            'iat' => $now - 60,
        ];
        $headerB64 = self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid], JSON_THROW_ON_ERROR));
        $payloadB64 = self::base64Url((string) json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = '';
        openssl_sign("$headerB64.$payloadB64", $signature, $rsa, OPENSSL_ALGO_SHA256);
        $jwt = "$headerB64.$payloadB64." . self::base64Url($signature);

        $jwksCache = new InMemorySmartJwksCache(static fn(string $uri): array => ['keys' => [$jwk]]);
        $verifier = new SmartIdTokenVerifier($jwksCache, $this->fixedClock());

        $http = $this->mockHttp(new Response(200, [], json_encode([
            'access_token' => 'access-1',
            'id_token'     => $jwt,
            'expires_in'   => 3600,
            'patient'      => 'pat-123',
        ], JSON_THROW_ON_ERROR)));
        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            idTokenVerifier: $verifier,
        );

        $token = $handler->handle('the-code', 'state-xyz');
        $this->assertSame('access-1', $token->accessToken);
        $this->assertSame($jwt, $token->idToken);
        $this->assertNotNull($store->load(7, self::ISS));
    }

    public function testTamperedIdTokenIsRejectedAndNoTokenPersisted(): void
    {
        // Same key + payload as the happy-path test, but the JWKS handed
        // to the verifier carries a DIFFERENT signing key. Signature must
        // mismatch and the token must NOT be persisted.
        $signingKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $publishedKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        $publishedDetails = openssl_pkey_get_details($publishedKey);
        $this->assertIsArray($publishedDetails);
        /** @var array{n: string, e: string} $rsaDetails */
        $rsaDetails = $publishedDetails['rsa'];

        $kid = 'cb-test-key';
        $publishedJwk = [
            'kty' => 'RSA',
            'kid' => $kid,
            'alg' => 'RS256',
            'use' => 'sig',
            'n'   => self::base64Url($rsaDetails['n']),
            'e'   => self::base64Url($rsaDetails['e']),
        ];

        $now = (new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $payload = ['iss' => self::ISS, 'aud' => 'client-abc', 'sub' => 'attacker', 'exp' => $now + 3600, 'iat' => $now - 60];
        $headerB64 = self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid], JSON_THROW_ON_ERROR));
        $payloadB64 = self::base64Url((string) json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = '';
        // Sign with the WRONG key — verification against the published JWK must fail.
        openssl_sign("$headerB64.$payloadB64", $signature, $signingKey, OPENSSL_ALGO_SHA256);
        $jwt = "$headerB64.$payloadB64." . self::base64Url($signature);

        $jwksCache = new InMemorySmartJwksCache(static fn(string $uri): array => ['keys' => [$publishedJwk]]);
        $verifier = new SmartIdTokenVerifier($jwksCache, $this->fixedClock());

        $http = $this->mockHttp(new Response(200, [], json_encode([
            'access_token' => 'access-1',
            'id_token'     => $jwt,
            'expires_in'   => 3600,
        ], JSON_THROW_ON_ERROR)));
        $session = $this->primeSession();
        $store = new InMemorySmartTokenStore(new InMemoryCrypto());

        $handler = new SmartCallbackHandler(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            tokenStore: $store,
            httpClient: $http['client'],
            clock: $this->fixedClock(),
            idTokenVerifier: $verifier,
        );

        $this->expectException(SmartLaunchFailedException::class);
        try {
            $handler->handle('the-code', 'state-xyz');
        } finally {
            $this->assertNull($store->load(7, self::ISS), 'unverified token must not be persisted');
        }
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
