<?php

/**
 * HapiSmokeTest — single connectivity smoke test against a public SMART/FHIR
 * sandbox.
 *
 * Skipped by default — CI must not depend on external network. Set the env
 * var `SMART_RUN_NETWORK_TESTS=1` to run it. Used to confirm Guzzle wiring
 * + discovery cache happy path against a real endpoint during local dev.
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
use PHPUnit\Framework\TestCase;

final class HapiSmokeTest extends TestCase
{
    public function testDiscoveryAgainstSmartHealthIt(): void
    {
        if (getenv('SMART_RUN_NETWORK_TESTS') !== '1') {
            $this->markTestSkipped(
                'Set SMART_RUN_NETWORK_TESTS=1 to run network-dependent SMART tests.',
            );
        }

        $client = new Client();
        $cache = new InMemorySmartDiscoveryCache(static function (string $iss) use ($client): array {
            $response = $client->request('GET', rtrim($iss, '/') . '/.well-known/smart-configuration', [
                'headers' => ['Accept' => 'application/json'],
                'connect_timeout' => 10,
                'timeout' => 20,
            ]);
            $body = (string) $response->getBody();
            $decoded = json_decode($body, true);
            self::assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            return $decoded;
        });

        $iss = 'https://launch.smarthealthit.org/v/r4/fhir';
        $config = $cache->get($iss);

        $this->assertIsString($config['authorization_endpoint'] ?? null);
        $this->assertIsString($config['token_endpoint'] ?? null);
    }
}
