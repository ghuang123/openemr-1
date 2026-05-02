<?php

/**
 * SmartJwksCache — APCU-backed cache for the EHR's JSON Web Key Set
 * (RFC 7517) keyed by FHIR `iss`.
 *
 * Mirrors the SmartDiscoveryCache pattern: 24h TTL, APCU-only (no DB), an
 * injected fetcher closure that performs the actual HTTPS GET on miss. The
 * fetcher receives a `jwks_uri` rather than the raw `iss` because the URL is
 * resolved upstream from the discovery doc (or `${iss}/.well-known/jwks.json`
 * as fallback) — keeping URL resolution out of the cache keeps the cache
 * dumb and easy to test.
 *
 * Validation on miss: a JWKS doc must be `{"keys": [...]}`. A malformed
 * payload throws SmartLaunchFailedException so a poison value cannot be
 * cached for 24h.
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

class SmartJwksCache
{
    public const TTL_SECONDS = 24 * 3600;
    private const KEY_PREFIX = 'copilot.smart.jwks.';

    public function __construct(
        /**
         * Fetches the JWKS document on cache miss. Signature: (jwks_uri) => array
         *
         * @var callable(string): array<string, mixed>
         */
        private readonly mixed $fetcher,
    ) {
    }

    /**
     * Returns the JWKS for the given iss. The supplied `jwks_uri` is used on
     * cache miss; the cache key is the iss so concurrent SMART connections to
     * the same EHR share a single cache slot.
     *
     * @return list<array<string, mixed>>
     */
    public function getKeys(string $iss, string $jwksUri): array
    {
        $cached = $this->apcuGet(self::KEY_PREFIX . $iss);
        if (is_array($cached)) {
            return $cached;
        }

        $doc = ($this->fetcher)($jwksUri);
        $keys = $this->extractKeys($doc);

        $this->apcuSet(self::KEY_PREFIX . $iss, $keys, self::TTL_SECONDS);

        return $keys;
    }

    public function invalidate(string $iss): void
    {
        $this->apcuDelete(self::KEY_PREFIX . $iss);
    }

    /**
     * @param  array<string, mixed> $doc
     * @return list<array<string, mixed>>
     */
    protected function extractKeys(array $doc): array
    {
        $keys = $doc['keys'] ?? null;
        if (!is_array($keys) || $keys === []) {
            throw new SmartLaunchFailedException('JWKS document missing "keys" array.');
        }
        $out = [];
        foreach ($keys as $key) {
            if (is_array($key)) {
                $out[] = $key;
            }
        }
        if ($out === []) {
            throw new SmartLaunchFailedException('JWKS document contains no usable keys.');
        }
        return $out;
    }

    // -------------------------------------------------------------------
    // APCU adapter — overridable for tests
    // -------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>|null
     */
    protected function apcuGet(string $key): ?array
    {
        if (!\function_exists('apcu_fetch')) {
            return null;
        }
        $success = false;
        /** @var mixed $value */
        $value = \apcu_fetch($key, $success);
        if (!$success || !is_array($value)) {
            return null;
        }
        /** @var list<array<string, mixed>> $value */
        return $value;
    }

    /**
     * @param list<array<string, mixed>> $value
     */
    protected function apcuSet(string $key, array $value, int $ttl): void
    {
        if (!\function_exists('apcu_store')) {
            return;
        }
        \apcu_store($key, $value, $ttl);
    }

    protected function apcuDelete(string $key): void
    {
        if (!\function_exists('apcu_delete')) {
            return;
        }
        \apcu_delete($key);
    }
}
