<?php

/**
 * Isolated tests for SmartDiscoveryCache — APCU adapter is overridden so the
 * tests don't depend on the APCU PHP extension being installed on the host.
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
use OpenEMR\ClinicalCoPilot\Smart\SmartDiscoveryCache;
use PHPUnit\Framework\TestCase;

final class SmartDiscoveryCacheTest extends TestCase
{
    public function testFetcherCalledOnMissCachedOnHit(): void
    {
        $calls = 0;
        $fetcher = function (string $iss) use (&$calls): array {
            $calls++;
            return [
                'authorization_endpoint' => 'https://ehr.example.com/oauth2/authorize',
                'token_endpoint'         => 'https://ehr.example.com/oauth2/token',
                'issuer'                 => $iss,
            ];
        };

        $cache = new InMemorySmartDiscoveryCache($fetcher);

        $iss = 'https://ehr.example.com/fhir';
        $first = $cache->get($iss);
        $second = $cache->get($iss);

        $this->assertSame($first, $second);
        $this->assertSame(1, $calls, 'fetcher should be invoked exactly once when the result is cached');
    }

    public function testInvalidateForcesRefetch(): void
    {
        $calls = 0;
        $fetcher = function (string $iss) use (&$calls): array {
            $calls++;
            return [
                'authorization_endpoint' => 'https://ehr.example.com/authorize',
                'token_endpoint'         => 'https://ehr.example.com/token',
                'call_count'             => $calls,
            ];
        };

        $cache = new InMemorySmartDiscoveryCache($fetcher);
        $iss = 'https://ehr.example.com/fhir';

        $cache->get($iss);
        $cache->invalidate($iss);
        $second = $cache->get($iss);

        $this->assertSame(2, $calls);
        $this->assertSame(2, $second['call_count']);
    }

    public function testMissingAuthorizationEndpointThrows(): void
    {
        $fetcher = static fn(string $iss): array => [
            // 'authorization_endpoint' missing
            'token_endpoint' => 'https://ehr.example.com/token',
        ];
        $cache = new InMemorySmartDiscoveryCache($fetcher);

        $this->expectException(SmartLaunchFailedException::class);
        $cache->get('https://ehr.example.com/fhir');
    }

    public function testMissingTokenEndpointThrows(): void
    {
        $fetcher = static fn(string $iss): array => [
            'authorization_endpoint' => 'https://ehr.example.com/authorize',
            // 'token_endpoint' missing
        ];
        $cache = new InMemorySmartDiscoveryCache($fetcher);

        $this->expectException(SmartLaunchFailedException::class);
        $cache->get('https://ehr.example.com/fhir');
    }
}

/**
 * In-memory cache for tests. Overrides the APCU adapter methods so we don't
 * depend on the PHP APCU extension or pollute shared APCU state across tests.
 */
final class InMemorySmartDiscoveryCache extends SmartDiscoveryCache
{
    /** @var array<string, array<string, mixed>> */
    private array $store = [];

    /**
     * @return array<string, mixed>|null
     */
    protected function apcuGet(string $key): ?array
    {
        return $this->store[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $value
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
