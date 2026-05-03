<?php

/**
 * Isolated tests for SmartClientConfig — env parsing, allowlist behavior,
 * credentials lookup, and secret redaction.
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
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use PHPUnit\Framework\TestCase;

final class SmartClientConfigTest extends TestCase
{
    /**
     * @param array<string, string> $env
     * @return callable(string): (string|false)
     */
    private function reader(array $env): callable
    {
        return static fn(string $name): string|false => $env[$name] ?? false;
    }

    public function testFromEnvDisabledByDefault(): void
    {
        $config = SmartClientConfig::fromEnv($this->reader([]));
        $this->assertFalse($config->enabled);
        $this->assertSame([], $config->allowedIssuers);
    }

    public function testFromEnvParsesAllowedIssuers(): void
    {
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
            SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/interface/smart/callback.php',
            SmartClientConfig::ENV_ALLOWED_ISS => 'https://launch.smarthealthit.org/v/r4/fhir, https://hapi.example.com/fhir',
        ]));
        $this->assertTrue($config->enabled);
        $this->assertCount(2, $config->allowedIssuers);
        $this->assertContains('https://launch.smarthealthit.org/v/r4/fhir', $config->allowedIssuers);
        $this->assertContains('https://hapi.example.com/fhir', $config->allowedIssuers);
    }

    public function testIssToSlugMatchesEnvVarConvention(): void
    {
        $slug = SmartClientConfig::issToSlug('https://launch.smarthealthit.org/v/r4/fhir');
        $this->assertSame('LAUNCH_SMARTHEALTHIT_ORG_V_R4_FHIR', $slug);
    }

    public function testCredentialsResolvedBySlug(): void
    {
        $iss = 'https://launch.smarthealthit.org/v/r4/fhir';
        $slug = SmartClientConfig::issToSlug($iss);
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
            SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/cb',
            SmartClientConfig::ENV_ALLOWED_ISS => $iss,
            SmartClientConfig::ENV_PREFIX_CLIENT_ID . $slug => 'client-abc',
            SmartClientConfig::ENV_PREFIX_CLIENT_SECRET . $slug => 'secret-xyz',
        ]));

        $creds = $config->credentialsFor($iss);
        $this->assertSame('client-abc', $creds['client_id']);
        $this->assertSame('secret-xyz', $creds['client_secret']);
    }

    public function testCredentialsForMissingIssThrows(): void
    {
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
            SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/cb',
            SmartClientConfig::ENV_ALLOWED_ISS => 'https://launch.smarthealthit.org/v/r4/fhir',
            // No client_id / client_secret env vars provided.
        ]));

        $this->expectException(SmartLaunchFailedException::class);
        $config->credentialsFor('https://launch.smarthealthit.org/v/r4/fhir');
    }

    public function testIsIssAllowedFailsClosedOnEmptyAllowlist(): void
    {
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
        ]));
        $this->assertFalse($config->isIssAllowed('https://anything.example.com'));
    }

    public function testDebugInfoRedactsSecrets(): void
    {
        $iss = 'https://launch.smarthealthit.org/v/r4/fhir';
        $slug = SmartClientConfig::issToSlug($iss);
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
            SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/cb',
            SmartClientConfig::ENV_ALLOWED_ISS => $iss,
            SmartClientConfig::ENV_PREFIX_CLIENT_ID . $slug => 'client-abc',
            SmartClientConfig::ENV_PREFIX_CLIENT_SECRET . $slug => 'super-sensitive',
        ]));

        $debugString = print_r($config, true);
        $this->assertStringContainsString('REDACTED', $debugString);
        $this->assertStringNotContainsString('super-sensitive', $debugString);
        $this->assertStringNotContainsString('client-abc', $debugString);
    }

    public function testDefaultScopesIncludeFourV1Resources(): void
    {
        $config = SmartClientConfig::fromEnv($this->reader([
            SmartClientConfig::ENV_ENABLED => '1',
        ]));
        $scopes = $config->defaultScopes;
        $this->assertStringContainsString('patient/Patient.read', $scopes);
        $this->assertStringContainsString('patient/Condition.read', $scopes);
        $this->assertStringContainsString('patient/AllergyIntolerance.read', $scopes);
        $this->assertStringContainsString('patient/Observation.read', $scopes);
        $this->assertStringContainsString('launch', $scopes);
        $this->assertStringContainsString('openid', $scopes);
        $this->assertStringContainsString('offline_access', $scopes);
    }
}
