<?php

/**
 * SmartDiscoveryCache — APCU-backed cache for `.well-known/smart-configuration`
 * responses, keyed by FHIR `iss`.
 *
 * Per orchestrator simplification, we DO NOT use a dedicated DB table for
 * discovery results. APCU (PHP in-memory, per-FPM-process) is sufficient for
 * a single sandbox. When 2+ EHRs land, the orchestrator will add a DB-backed
 * cache as a separate task.
 *
 * Cache lifecycle:
 *   - TTL: 24h
 *   - On miss or APCU disabled: `fetcher` is invoked (HTTP GET via Guzzle).
 *   - Discovery doc shape is validated minimally before storage so a
 *     malformed payload doesn't poison the cache for 24h.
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

class SmartDiscoveryCache
{
    public const TTL_SECONDS = 24 * 3600;
    private const KEY_PREFIX = 'copilot.smart.discovery.';

    public function __construct(
        /**
         * Fetches the well-known doc on cache miss. Signature: (iss) => array
         *
         * @var callable(string): array<string, mixed>
         */
        private readonly mixed $fetcher,
    ) {
    }

    /**
     * Returns the SMART configuration for a given iss.
     *
     * @return array<string, mixed>
     */
    public function get(string $iss): array
    {
        $cached = $this->apcuGet(self::KEY_PREFIX . $iss);
        if (is_array($cached)) {
            return $cached;
        }

        $doc = ($this->fetcher)($iss);
        $this->validate($doc);

        $this->apcuSet(self::KEY_PREFIX . $iss, $doc, self::TTL_SECONDS);

        return $doc;
    }

    /**
     * Invalidate the cached discovery doc for `iss`. Used after a deploy when
     * a fresh fetch is required.
     */
    public function invalidate(string $iss): void
    {
        $this->apcuDelete(self::KEY_PREFIX . $iss);
    }

    /**
     * Validate the SMART configuration doc shape before caching. Throws
     * SmartLaunchFailedException on missing endpoints — a malformed doc cannot
     * be silently absorbed (we'd cache a poison value for 24h).
     *
     * @param array<string, mixed> $doc
     */
    protected function validate(array $doc): void
    {
        foreach (['authorization_endpoint', 'token_endpoint'] as $required) {
            if (!isset($doc[$required]) || !is_string($doc[$required]) || $doc[$required] === '') {
                throw new SmartLaunchFailedException(sprintf(
                    'SMART configuration missing required endpoint "%s"',
                    $required,
                ));
            }
        }
    }

    // -------------------------------------------------------------------
    // APCU adapter — overridable for tests
    // -------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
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
        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $value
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
