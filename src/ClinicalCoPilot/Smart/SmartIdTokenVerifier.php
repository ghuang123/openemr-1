<?php

/**
 * SmartIdTokenVerifier — cryptographic verifier for the OIDC `id_token`
 * issued alongside the SMART access token.
 *
 * Why this exists (security gate):
 *   The id_token is the only cryptographic assertion the EHR makes about
 *   *which user* the SMART launch belongs to. Without a signature check
 *   against the EHR's published JWKS we have no defense against:
 *     - A token-endpoint MITM that swaps in a forged id_token (the access
 *       token still functions; the user-binding is fabricated).
 *     - A misconfigured upstream that hands out unsigned (`alg:none`) tokens
 *       — which PHP's permissive `json_decode` would happily accept.
 *     - Replay of an id_token from a different RP/audience.
 *     - An expired token still being treated as fresh.
 *
 * Algorithms accepted:
 *   - RS256, RS384, RS512  (RSA + SHA-2). These are the algorithms SMART
 *     App Launch v2 mandates support for. HS* (HMAC) is REJECTED — it would
 *     accept a token signed with the client_secret as the HMAC key, which
 *     is a known JWT-library attack class. ES* (ECDSA) is rejected for v1
 *     scope; the SMART Health IT sandbox + Epic + Cerner all sign with RS*.
 *   - `alg: none` is REJECTED unconditionally.
 *
 * Standard claim checks:
 *   - `iss`: must equal the iss the SMART launch was bound to.
 *   - `aud`: must contain the expected client_id (RP audience).
 *   - `sub`: must be a non-empty string (binds the launch to a specific user).
 *   - `exp`: must be in the future (with `CLOCK_SKEW_SECONDS` tolerance).
 *   - `iat`: must be in the past (with same skew tolerance). Missing iat is
 *     treated as a failure — every SMART id_token MUST issue iat.
 *
 * THREAT MODEL — what this verifier protects against:
 *   1. Forged id_token at token endpoint (MITM, malicious sandbox proxy).
 *   2. `alg:none` injection attack.
 *   3. HMAC-vs-RSA confusion (HS256 with public-key-as-secret).
 *   4. Audience confusion / token replay across RPs.
 *   5. Expired-token replay outside the launch window.
 *
 * What it does NOT protect against:
 *   - Compromised EHR signing key (out of scope — root of trust).
 *   - JWKS endpoint takeover (TLS-secured fetch is our boundary).
 *   - Authorization-code interception (PKCE handles that — separate gate).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use Psr\Clock\ClockInterface;

final class SmartIdTokenVerifier
{
    /** Tolerance for `exp` and `iat` checks (NTP / WAN drift). */
    public const CLOCK_SKEW_SECONDS = 60;

    /** @var array<string, string> alg => OpenSSL constant name */
    private const ALG_TO_OPENSSL = [
        'RS256' => 'OPENSSL_ALGO_SHA256',
        'RS384' => 'OPENSSL_ALGO_SHA384',
        'RS512' => 'OPENSSL_ALGO_SHA512',
    ];

    public function __construct(
        private readonly SmartJwksCache $jwksCache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Verify a SMART id_token end-to-end. Returns the decoded payload on
     * success; throws SmartLaunchFailedException on any failure.
     *
     * @param  string $idToken     The compact-serialized JWT.
     * @param  string $expectedIss The iss the launch was bound to.
     * @param  string $jwksUri     Resolved jwks_uri (from discovery or
     *                              `${iss}/.well-known/jwks.json` fallback).
     * @param  string $expectedAud The RP's client_id (must appear in `aud`).
     * @return array<string, mixed> The verified payload claims.
     */
    public function verify(
        string $idToken,
        string $expectedIss,
        string $jwksUri,
        string $expectedAud,
    ): array {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new SmartLaunchFailedException('id_token is not a compact JWS (expected 3 segments).');
        }
        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header = $this->decodeJsonSegment($headerB64, 'header');
        $payload = $this->decodeJsonSegment($payloadB64, 'payload');

        // ---- Algorithm whitelist FIRST (defends against alg=none and HS confusion) ----
        // Check the header's alg before touching the signature bytes; an
        // alg=none token has an empty signature segment, and we want to
        // reject it on its declared algorithm rather than its bytes.
        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !array_key_exists($alg, self::ALG_TO_OPENSSL)) {
            throw new SmartLaunchFailedException(sprintf(
                'id_token alg "%s" is not in the RS256/RS384/RS512 allowlist.',
                is_string($alg) ? $alg : '(missing)',
            ));
        }

        $signature = $this->base64UrlDecode($signatureB64);
        if ($signature === '' || $signature === false) {
            throw new SmartLaunchFailedException('id_token signature segment is empty or invalid base64url.');
        }
        $opensslAlg = constant(self::ALG_TO_OPENSSL[$alg]);
        if (!is_int($opensslAlg)) {
            throw new SmartLaunchFailedException('Server is missing the required OpenSSL signature constant.');
        }

        // ---- JWK lookup by kid ----
        $kid = $header['kid'] ?? null;
        try {
            $jwks = $this->jwksCache->getKeys($expectedIss, $jwksUri);
        } catch (SmartLaunchFailedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Wrap fetcher / network failures so callers see a single
            // exception type. The original is preserved via getPrevious().
            throw new SmartLaunchFailedException('Failed to retrieve JWKS for id_token verification.', 0, $e);
        }
        $jwk = $this->selectJwk($jwks, is_string($kid) ? $kid : null, $alg);
        if ($jwk === null) {
            throw new SmartLaunchFailedException(sprintf(
                'No JWK found in JWKS matching id_token kid="%s" / alg="%s".',
                is_string($kid) ? $kid : '(none)',
                $alg,
            ));
        }

        // ---- Signature verification ----
        $publicKeyPem = $this->jwkToRsaPem($jwk);
        $signedInput = $headerB64 . '.' . $payloadB64;

        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            throw new SmartLaunchFailedException('Failed to load RSA public key from JWK.');
        }

        $verifyResult = openssl_verify($signedInput, $signature, $publicKey, $opensslAlg);
        if ($verifyResult !== 1) {
            // 0 = bad signature, -1 = OpenSSL error. Both are fatal.
            throw new SmartLaunchFailedException('id_token signature verification failed.');
        }

        // ---- Standard claim checks ----
        $this->assertClaims($payload, $expectedIss, $expectedAud);

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>> $jwks
     * @return array<string, mixed>|null
     */
    private function selectJwk(array $jwks, ?string $kid, string $alg): ?array
    {
        // Prefer kid match. RFC 7517 doesn't strictly require kid in the JWS
        // header but every production SMART implementation uses it.
        if ($kid !== null && $kid !== '') {
            foreach ($jwks as $candidate) {
                $candidateKid = $candidate['kid'] ?? null;
                if (is_string($candidateKid) && hash_equals($candidateKid, $kid)) {
                    return $candidate;
                }
            }
            return null;
        }
        // Fallback: if no kid, accept the first RSA key that matches alg
        // (or has no alg constraint, which is permitted by RFC 7517).
        foreach ($jwks as $candidate) {
            $kty = $candidate['kty'] ?? null;
            if (!is_string($kty) || $kty !== 'RSA') {
                continue;
            }
            $candidateAlg = $candidate['alg'] ?? null;
            if ($candidateAlg === null || $candidateAlg === $alg) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Convert a JWK (with `n`, `e` base64url-encoded big-endian integers)
     * into a PEM-encoded RSA public key. Uses ASN.1 DER encoding of an
     * RSAPublicKey SEQUENCE per RFC 8017 §A.1.1, then wraps the whole
     * SubjectPublicKeyInfo per RFC 5280 §4.1.
     *
     * @param array<string, mixed> $jwk
     */
    private function jwkToRsaPem(array $jwk): string
    {
        $kty = $jwk['kty'] ?? null;
        if ($kty !== 'RSA') {
            throw new SmartLaunchFailedException(sprintf(
                'JWK kty="%s" is not RSA (only RSA keys are supported in v1).',
                is_string($kty) ? $kty : '(missing)',
            ));
        }

        $n = $jwk['n'] ?? null;
        $e = $jwk['e'] ?? null;
        if (!is_string($n) || !is_string($e) || $n === '' || $e === '') {
            throw new SmartLaunchFailedException('JWK missing modulus (n) or exponent (e).');
        }

        $modulus = $this->base64UrlDecode($n);
        $exponent = $this->base64UrlDecode($e);
        if ($modulus === false || $exponent === false || $modulus === '' || $exponent === '') {
            throw new SmartLaunchFailedException('JWK modulus or exponent is not valid base64url.');
        }

        $rsaPublicKeyDer = $this->encodeRsaPublicKeyDer($modulus, $exponent);
        $spkiDer = $this->wrapInSpki($rsaPublicKeyDer);

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spkiDer), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Encode RSA modulus + exponent as ASN.1 DER:
     *
     *   RSAPublicKey ::= SEQUENCE {
     *       modulus  INTEGER,
     *       publicExponent INTEGER
     *   }
     */
    private function encodeRsaPublicKeyDer(string $modulus, string $exponent): string
    {
        $modInt = $this->derInteger($modulus);
        $expInt = $this->derInteger($exponent);
        return $this->derSequence($modInt . $expInt);
    }

    /**
     * Wrap an RSAPublicKey DER blob in a SubjectPublicKeyInfo:
     *
     *   SubjectPublicKeyInfo ::= SEQUENCE {
     *       algorithm        AlgorithmIdentifier,
     *       subjectPublicKey BIT STRING
     *   }
     *
     * The AlgorithmIdentifier for rsaEncryption is the fixed OID
     * 1.2.840.113549.1.1.1 followed by NULL parameters.
     */
    private function wrapInSpki(string $rsaPublicKeyDer): string
    {
        // OID 1.2.840.113549.1.1.1 = rsaEncryption, with NULL parameters.
        // This byte sequence is constant per RFC 8017 / 3279.
        $algId = "\x30\x0d"           // SEQUENCE, 13 bytes
              . "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01"  // OID
              . "\x05\x00";           // NULL

        // BIT STRING: 1 leading byte (number of unused bits = 0) + payload.
        $bitString = $this->derLengthPrefix("\x00" . $rsaPublicKeyDer, "\x03");

        return $this->derSequence($algId . $bitString);
    }

    private function derInteger(string $bytes): string
    {
        // Strip leading null bytes; if the high bit of the first byte is set,
        // prepend a 0x00 byte so the INTEGER is interpreted as positive.
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return $this->derLengthPrefix($bytes, "\x02");
    }

    private function derSequence(string $contents): string
    {
        return $this->derLengthPrefix($contents, "\x30");
    }

    private function derLengthPrefix(string $contents, string $tag): string
    {
        $len = strlen($contents);
        if ($len < 0x80) {
            return $tag . chr($len) . $contents;
        }
        // Long-form length (RFC 6025 §8.1.3.5).
        $lenBytes = '';
        $tmp = $len;
        while ($tmp > 0) {
            $lenBytes = chr($tmp & 0xff) . $lenBytes;
            $tmp >>= 8;
        }
        return $tag . chr(0x80 | strlen($lenBytes)) . $lenBytes . $contents;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertClaims(array $payload, string $expectedIss, string $expectedAud): void
    {
        // iss
        $iss = $payload['iss'] ?? null;
        if (!is_string($iss) || $iss === '') {
            throw new SmartLaunchFailedException('id_token missing required claim "iss".');
        }
        if (!hash_equals($expectedIss, $iss)) {
            throw new SmartLaunchFailedException('id_token "iss" does not match the launch issuer.');
        }

        // aud (string OR array per OIDC core)
        $aud = $payload['aud'] ?? null;
        $audOk = false;
        if (is_string($aud)) {
            $audOk = hash_equals($expectedAud, $aud);
        } elseif (is_array($aud)) {
            foreach ($aud as $candidate) {
                if (is_string($candidate) && hash_equals($expectedAud, $candidate)) {
                    $audOk = true;
                    break;
                }
            }
        }
        if (!$audOk) {
            throw new SmartLaunchFailedException('id_token "aud" does not contain the expected client_id.');
        }

        // sub
        $sub = $payload['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new SmartLaunchFailedException('id_token missing required claim "sub".');
        }

        $now = $this->clock->now()->getTimestamp();

        // exp
        $exp = $payload['exp'] ?? null;
        if (!is_int($exp) && !(is_float($exp) && $exp == (int) $exp)) {
            throw new SmartLaunchFailedException('id_token missing or non-numeric claim "exp".');
        }
        $expInt = (int) $exp;
        if ($expInt + self::CLOCK_SKEW_SECONDS < $now) {
            throw new SmartLaunchFailedException('id_token is expired.');
        }

        // iat
        $iat = $payload['iat'] ?? null;
        if (!is_int($iat) && !(is_float($iat) && $iat == (int) $iat)) {
            throw new SmartLaunchFailedException('id_token missing or non-numeric claim "iat".');
        }
        $iatInt = (int) $iat;
        if ($iatInt - self::CLOCK_SKEW_SECONDS > $now) {
            throw new SmartLaunchFailedException('id_token "iat" is in the future (clock skew exceeded).');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonSegment(string $segment, string $segmentName): array
    {
        $raw = $this->base64UrlDecode($segment);
        if ($raw === false || $raw === '') {
            throw new SmartLaunchFailedException(sprintf('id_token %s is not valid base64url.', $segmentName));
        }
        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new SmartLaunchFailedException(sprintf('id_token %s is not a JSON object.', $segmentName));
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return string|false
     */
    private function base64UrlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
