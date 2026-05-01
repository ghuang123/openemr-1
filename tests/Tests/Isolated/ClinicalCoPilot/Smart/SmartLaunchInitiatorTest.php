<?php

/**
 * Isolated tests for SmartLaunchInitiator — iss validation, PKCE generation,
 * session storage, and authorization-URL construction.
 *
 * No HTTP, no DB. Discovery is stubbed via the InMemorySmartDiscoveryCache;
 * session is an in-memory adapter; clock is fixed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartLaunchInitiator;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class SmartLaunchInitiatorTest extends TestCase
{
    private const ISS = 'https://launch.smarthealthit.org/v/r4/fhir';

    private function buildConfig(bool $enabled = true): SmartClientConfig
    {
        $slug = SmartClientConfig::issToSlug(self::ISS);
        return SmartClientConfig::fromEnv(static function (string $name) use ($slug, $enabled): string|false {
            return match ($name) {
                SmartClientConfig::ENV_ENABLED => $enabled ? '1' : '0',
                SmartClientConfig::ENV_REDIRECT_URI => 'https://oe.example.com/interface/smart/callback.php',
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
            'issuer'                 => $iss,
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

    public function testStartReturnsAuthorizationUrlWithRequiredParams(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $url = $initiator->start(self::ISS, 'launch-token-abc');

        $this->assertStringStartsWith(
            'https://launch.smarthealthit.org/oauth2/authorize?',
            $url,
        );
        $parsed = parse_url($url, PHP_URL_QUERY);
        $this->assertIsString($parsed);
        parse_str($parsed, $params);

        $this->assertSame('code', $params['response_type'] ?? null);
        $this->assertSame('client-abc', $params['client_id'] ?? null);
        $this->assertSame(self::ISS, $params['aud'] ?? null);
        $this->assertSame('https://oe.example.com/interface/smart/callback.php', $params['redirect_uri'] ?? null);
        $this->assertSame('S256', $params['code_challenge_method'] ?? null);
        $this->assertSame('launch-token-abc', $params['launch'] ?? null);
        $this->assertNotEmpty($params['code_challenge'] ?? '');
        $this->assertNotEmpty($params['state'] ?? '');
        $this->assertStringContainsString('patient/Patient.read', (string) ($params['scope'] ?? ''));
    }

    public function testStartPersistsLaunchContextIncludingPkceVerifier(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $initiator->start(self::ISS, 'launch-token');
        $context = $session->getLaunchContext();

        $this->assertNotNull($context);
        $this->assertSame(self::ISS, $context['iss']);
        $this->assertSame('launch-token', $context['launch']);
        $this->assertNotEmpty((string) ($context['state'] ?? ''));
        $this->assertNotEmpty((string) ($context['code_verifier'] ?? ''));
        $this->assertSame(strtotime('2026-05-01 12:00:00 UTC'), (int) ($context['created_at'] ?? 0));
    }

    public function testStartRejectsUnknownIss(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $initiator->start('https://attacker.example.com/fhir', null);
    }

    public function testStartRejectsEmptyIss(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartLaunchFailedException::class);
        $initiator->start('', null);
    }

    public function testStartThrowsWhenFlagDisabled(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(enabled: false),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $this->expectException(SmartDisabledException::class);
        $initiator->start(self::ISS, null);
    }

    public function testCodeChallengeIsSha256OfVerifier(): void
    {
        $session = new InMemorySmartLaunchSession();
        $initiator = new SmartLaunchInitiator(
            config: $this->buildConfig(),
            discovery: $this->buildDiscovery(),
            session: $session,
            clock: $this->fixedClock(),
        );

        $url = $initiator->start(self::ISS, null);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $context = $session->getLaunchContext();
        $this->assertNotNull($context);

        $verifier = (string) $context['code_verifier'];
        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, (string) $params['code_challenge']);
    }
}
