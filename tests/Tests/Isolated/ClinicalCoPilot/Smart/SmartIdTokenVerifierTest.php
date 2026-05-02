<?php

/**
 * Isolated tests for SmartIdTokenVerifier — the cryptographic gate that
 * verifies SMART-on-FHIR id_tokens against the EHR's JWKS.
 *
 * Test plan covers:
 *   - Happy path: known-good RS256 JWT signed by an in-test key pair.
 *   - Tampered payload (signature mismatch).
 *   - alg=none rejection.
 *   - HS256 rejection (algorithm confusion attack).
 *   - Missing kid + malformed header.
 *   - Missing claims (exp, iat, iss, aud, sub).
 *   - Audience mismatch + issuer mismatch.
 *   - Expired token + iat-in-future.
 *   - JWKS fetcher failure (bubbles up as SmartLaunchFailedException).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use OpenEMR\ClinicalCoPilot\Smart\SmartIdTokenVerifier;
use OpenEMR\ClinicalCoPilot\Smart\SmartJwksCache;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class SmartIdTokenVerifierTest extends TestCase
{
    private const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';
    private const AUD = 'client-abc';
    private const KID = 'test-key-1';
    private const JWKS_URI = 'https://launch.smarthealthit.org/.well-known/jwks.json';

    private \OpenSSLAsymmetricKey $rsaKey;

    /** @var array<string, mixed> */
    private array $jwk;

    protected function setUp(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $this->rsaKey = $key;

        $details = openssl_pkey_get_details($this->rsaKey);
        $this->assertIsArray($details);
        $this->assertArrayHasKey('rsa', $details);
        $rsa = $details['rsa'];
        $this->assertIsArray($rsa);
        $this->assertArrayHasKey('n', $rsa);
        $this->assertArrayHasKey('e', $rsa);
        $n = $rsa['n'];
        $e = $rsa['e'];
        $this->assertIsString($n);
        $this->assertIsString($e);

        $this->jwk = [
            'kty' => 'RSA',
            'kid' => self::KID,
            'alg' => 'RS256',
            'use' => 'sig',
            'n'   => $this->base64UrlEncode($n),
            'e'   => $this->base64UrlEncode($e),
        ];
    }

    private function fixedClock(int $epoch = 1746100800): ClockInterface // 2026-05-01 12:00:00 UTC
    {
        return new class ($epoch) implements ClockInterface {
            public function __construct(private readonly int $epoch)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return (new \DateTimeImmutable('@' . $this->epoch))->setTimezone(new \DateTimeZone('UTC'));
            }
        };
    }

    /**
     * @param array<string, mixed> $extraJwks
     */
    private function jwksCache(array $extraJwks = []): SmartJwksCache
    {
        $keys = array_merge([$this->jwk], $extraJwks);
        $doc = ['keys' => $keys];
        return new InMemorySmartJwksCache(static fn(string $uri): array => $doc);
    }

    /**
     * @param  array<string, mixed> $payload
     * @param  array<string, mixed> $headerOverride
     */
    private function buildJwt(
        array $payload,
        string $alg = 'RS256',
        array $headerOverride = [],
        bool $tamperPayload = false,
    ): string {
        $header = array_merge(['alg' => $alg, 'typ' => 'JWT', 'kid' => self::KID], $headerOverride);
        $h = $this->base64UrlEncode((string) json_encode($header, JSON_THROW_ON_ERROR));
        $p = $this->base64UrlEncode((string) json_encode($payload, JSON_THROW_ON_ERROR));
        $signingInput = $h . '.' . $p;

        $opensslAlg = match ($alg) {
            'RS256' => OPENSSL_ALGO_SHA256,
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => OPENSSL_ALGO_SHA256,
        };

        $signature = '';
        openssl_sign($signingInput, $signature, $this->rsaKey, $opensslAlg);
        // openssl_sign writes the signature into $signature by reference;
        // narrow back to string for PHPStan.
        $sigB64 = $this->base64UrlEncode(is_string($signature) ? $signature : '');

        if ($tamperPayload) {
            $tampered = array_merge($payload, ['sub' => 'tampered']);
            $p = $this->base64UrlEncode((string) json_encode($tampered, JSON_THROW_ON_ERROR));
        }

        return $h . '.' . $p . '.' . $sigB64;
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultPayload(int $now = 1746100800): array
    {
        return [
            'iss' => self::ISS,
            'aud' => self::AUD,
            'sub' => 'user-123',
            'exp' => $now + 3600,
            'iat' => $now - 60,
        ];
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    // -----------------------------------------------------------------
    // Happy path
    // -----------------------------------------------------------------

    public function testValidIdTokenPasses(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $jwt = $this->buildJwt($this->defaultPayload());

        $claims = $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);

        $this->assertSame('user-123', $claims['sub']);
        $this->assertSame(self::ISS, $claims['iss']);
    }

    public function testRs384AndRs512AreAccepted(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());

        foreach (['RS384', 'RS512'] as $alg) {
            $jwt = $this->buildJwt($this->defaultPayload(), $alg);
            $claims = $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
            $this->assertSame('user-123', $claims['sub'], "Failed for $alg");
        }
    }

    public function testAudAsArrayIsAccepted(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        $payload['aud'] = ['other-rp', self::AUD];
        $jwt = $this->buildJwt($payload);

        $claims = $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
        $this->assertSame('user-123', $claims['sub']);
    }

    // -----------------------------------------------------------------
    // Signature attacks
    // -----------------------------------------------------------------

    public function testInvalidSignatureThrowsLaunchFailedException(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $jwt = $this->buildJwt($this->defaultPayload(), tamperPayload: true);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('signature verification failed');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testAlgNoneIsRejected(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        // alg=none token: header.payload. (no signature)
        $header = ['alg' => 'none', 'typ' => 'JWT', 'kid' => self::KID];
        $h = $this->base64UrlEncode((string) json_encode($header, JSON_THROW_ON_ERROR));
        $p = $this->base64UrlEncode((string) json_encode($this->defaultPayload(), JSON_THROW_ON_ERROR));
        $jwt = $h . '.' . $p . '.';

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('not in the RS256/RS384/RS512 allowlist');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testHs256IsRejected(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());

        // HS256 algorithm-confusion attack: header claims HS256, signature
        // is HMAC of the public-key-as-secret. Even if the bytes happened to
        // verify, our allowlist must reject the algorithm by name.
        $header = ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => self::KID];
        $h = $this->base64UrlEncode((string) json_encode($header, JSON_THROW_ON_ERROR));
        $p = $this->base64UrlEncode((string) json_encode($this->defaultPayload(), JSON_THROW_ON_ERROR));
        $sig = $this->base64UrlEncode(hash_hmac('sha256', "$h.$p", 'any-secret', true));
        $jwt = "$h.$p.$sig";

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('not in the RS256/RS384/RS512 allowlist');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testMalformedJwtThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());

        $this->expectException(SmartLaunchFailedException::class);
        $verifier->verify('only.two', self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testKidMismatchThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $jwt = $this->buildJwt($this->defaultPayload(), headerOverride: ['kid' => 'unknown-kid']);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('No JWK found in JWKS matching');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    // -----------------------------------------------------------------
    // Missing / malformed claims
    // -----------------------------------------------------------------

    public function testMissingClaimThrowsLaunchFailedException(): void
    {
        // Missing exp.
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        unset($payload['exp']);
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('"exp"');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testMissingIatThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        unset($payload['iat']);
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('"iat"');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testMissingSubThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        unset($payload['sub']);
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('"sub"');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testIssMismatchThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        $payload['iss'] = 'https://attacker.example.com/fhir';
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('"iss" does not match');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testAudienceMismatchThrows(): void
    {
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock());
        $payload = $this->defaultPayload();
        $payload['aud'] = 'different-rp';
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('"aud" does not contain');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testExpiredTokenThrows(): void
    {
        $now = 1746100800;
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock($now));
        $payload = $this->defaultPayload($now);
        $payload['exp'] = $now - 3600; // expired 1h ago
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('expired');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testIatInFutureThrows(): void
    {
        $now = 1746100800;
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock($now));
        $payload = $this->defaultPayload($now);
        $payload['iat'] = $now + 3600; // 1h in the future, well past skew
        $jwt = $this->buildJwt($payload);

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('iat');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testClockSkewToleratesSmallExpDrift(): void
    {
        // Token expired 30s ago — within 60s skew tolerance.
        $now = 1746100800;
        $verifier = new SmartIdTokenVerifier($this->jwksCache(), $this->fixedClock($now));
        $payload = $this->defaultPayload($now);
        $payload['exp'] = $now - 30;
        $jwt = $this->buildJwt($payload);

        $claims = $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
        $this->assertSame('user-123', $claims['sub']);
    }

    // -----------------------------------------------------------------
    // JWKS endpoint failures
    // -----------------------------------------------------------------

    public function testJwksFetchFailureThrowsLaunchFailedException(): void
    {
        $cache = new InMemorySmartJwksCache(static function (string $uri): array {
            throw new \RuntimeException('JWKS endpoint 503 Service Unavailable');
        });
        $verifier = new SmartIdTokenVerifier($cache, $this->fixedClock());
        $jwt = $this->buildJwt($this->defaultPayload());

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('Failed to retrieve JWKS');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }

    public function testEmptyJwksThrows(): void
    {
        $cache = new InMemorySmartJwksCache(static fn(string $uri): array => ['keys' => []]);
        $verifier = new SmartIdTokenVerifier($cache, $this->fixedClock());
        $jwt = $this->buildJwt($this->defaultPayload());

        $this->expectException(SmartLaunchFailedException::class);
        $this->expectExceptionMessage('JWKS document missing "keys" array.');
        $verifier->verify($jwt, self::ISS, self::JWKS_URI, self::AUD);
    }
}

/**
 * In-memory JWKS cache for tests. Overrides the APCU adapter to avoid
 * dependence on the apcu extension and to keep tests hermetic.
 */
final class InMemorySmartJwksCache extends SmartJwksCache
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $store = [];

    /**
     * @return list<array<string, mixed>>|null
     */
    protected function apcuGet(string $key): ?array
    {
        return $this->store[$key] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $value
     */
    protected function apcuSet(string $key, array $value, int $ttl): void
    {
        $this->store[$key] = $value;
    }

    protected function apcuDelete(string $key): void
    {
        unset($this->store[$key]);
    }
}
