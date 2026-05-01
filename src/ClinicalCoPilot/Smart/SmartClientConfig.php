<?php

/**
 * SmartClientConfig — env-driven configuration for the outbound SMART-on-FHIR
 * client.
 *
 * Single-tenant v1: one OpenEMR install, one set of registered clients per
 * EHR `iss`. Per-EHR client_id / client_secret pairs are resolved at runtime
 * from environment variables keyed by an upper-cased, slugified `iss` value.
 *
 * SECURITY:
 *   - `__debugInfo()` REDACTS `clientSecret`. Never let secrets show up in
 *     `var_dump`, log dumps, or stack traces.
 *   - Production deploys MUST fail-fast if `COPILOT_FHIR_CLIENT_ENABLED=1`
 *     but no client_id / client_secret are configured for the requested iss.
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

final class SmartClientConfig
{
    public const ENV_ENABLED        = 'COPILOT_FHIR_CLIENT_ENABLED';
    public const ENV_REDIRECT_URI   = 'COPILOT_SMART_REDIRECT_URI';
    public const ENV_ALLOWED_ISS    = 'COPILOT_SMART_ALLOWED_ISS';
    public const ENV_DEFAULT_SCOPES = 'COPILOT_SMART_SCOPES';

    public const ENV_PREFIX_CLIENT_ID     = 'COPILOT_SMART_CLIENT_ID_';
    public const ENV_PREFIX_CLIENT_SECRET = 'COPILOT_SMART_CLIENT_SECRET_';

    /**
     * Default v1 scope set. `offline_access` is included because both SMART
     * Health IT sandbox and Epic require it for refresh_token issuance.
     */
    public const DEFAULT_SCOPES = 'launch openid fhirUser offline_access '
        . 'patient/Patient.read '
        . 'patient/Condition.read '
        . 'patient/AllergyIntolerance.read '
        . 'patient/Observation.read';

    /**
     * @param list<string> $allowedIssuers Validated against the inbound `iss` query param.
     * @param string       $redirectUri    Absolute URL of `interface/smart/callback.php`.
     * @param string       $defaultScopes  Space-separated scope string.
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly array $allowedIssuers,
        public readonly string $redirectUri,
        public readonly string $defaultScopes,
        /** @var array<string, array{client_id: string, client_secret: string}> */
        private readonly array $perIssuerCredentials,
    ) {
    }

    /**
     * Build a config from process env. The reader function is injected so
     * tests can substitute a deterministic source — production passes
     * `getenv(...)`.
     *
     * @param ?callable(string): (string|false) $envReader
     */
    public static function fromEnv(?callable $envReader = null): self
    {
        $reader = $envReader ?? static fn(string $name): string|false => getenv($name);

        $enabled = self::parseBool(self::readString($reader, self::ENV_ENABLED));
        $redirectUri = self::readString($reader, self::ENV_REDIRECT_URI);
        $allowedIssRaw = self::readString($reader, self::ENV_ALLOWED_ISS);
        $scopes = self::readString($reader, self::ENV_DEFAULT_SCOPES);
        if ($scopes === '') {
            $scopes = self::DEFAULT_SCOPES;
        }

        $allowedIssuers = self::parseAllowedIssuers($allowedIssRaw);
        $credentials = self::resolveCredentials($reader, $allowedIssuers);

        return new self(
            enabled: $enabled,
            allowedIssuers: $allowedIssuers,
            redirectUri: $redirectUri,
            defaultScopes: $scopes,
            perIssuerCredentials: $credentials,
        );
    }

    /**
     * Slug an iss URL into the env-var suffix used for credential lookup.
     * Example: `https://launch.smarthealthit.org/v/r4/fhir`
     *       → `LAUNCH_SMARTHEALTHIT_ORG_V_R4_FHIR`
     */
    public static function issToSlug(string $iss): string
    {
        $parsed = parse_url($iss);
        $host = is_array($parsed) ? ($parsed['host'] ?? '') : '';
        $path = is_array($parsed) ? ($parsed['path'] ?? '') : '';
        $combined = $host . $path;
        $upper = strtoupper($combined);
        $slug = (string) preg_replace('/[^A-Z0-9]+/', '_', $upper);
        return trim($slug, '_');
    }

    /**
     * Returns true when `iss` is present in the configured allowlist. Empty
     * allowlist (no env value) blocks all issuers — fail-closed.
     */
    public function isIssAllowed(string $iss): bool
    {
        return in_array($iss, $this->allowedIssuers, true);
    }

    /**
     * Resolve client_id + client_secret for a specific iss. Throws if either
     * is missing — production deploys must fail-fast (no plaintext fallback).
     *
     * @return array{client_id: string, client_secret: string}
     */
    public function credentialsFor(string $iss): array
    {
        if (!array_key_exists($iss, $this->perIssuerCredentials)) {
            throw new SmartLaunchFailedException(sprintf(
                'No SMART client credentials configured for issuer slug "%s"',
                self::issToSlug($iss),
            ));
        }
        return $this->perIssuerCredentials[$iss];
    }

    /**
     * Redacts client secrets so var_dump / Sentry / Langfuse never see them.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enabled'         => $this->enabled,
            'allowedIssuers'  => $this->allowedIssuers,
            'redirectUri'     => $this->redirectUri,
            'defaultScopes'   => $this->defaultScopes,
            'credentialsCount' => count($this->perIssuerCredentials),
            'clientSecret'    => '*** REDACTED ***',
        ];
    }

    // -------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------

    private static function parseBool(string $raw): bool
    {
        $normalized = strtolower(trim($raw));
        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param callable(string): (string|false) $reader
     */
    private static function readString(callable $reader, string $name): string
    {
        $value = $reader($name);
        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<string>
     */
    private static function parseAllowedIssuers(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $parts = array_map('trim', explode(',', $raw));
        $nonEmpty = array_values(array_filter($parts, static fn(string $v): bool => $v !== ''));
        return $nonEmpty;
    }

    /**
     * @param  callable(string): (string|false) $reader
     * @param  list<string>                    $issuers
     * @return array<string, array{client_id: string, client_secret: string}>
     */
    private static function resolveCredentials(callable $reader, array $issuers): array
    {
        $out = [];
        foreach ($issuers as $iss) {
            $slug = self::issToSlug($iss);
            $clientId = self::readString($reader, self::ENV_PREFIX_CLIENT_ID . $slug);
            $clientSecret = self::readString($reader, self::ENV_PREFIX_CLIENT_SECRET . $slug);
            if ($clientId === '' || $clientSecret === '') {
                continue;
            }
            $out[$iss] = [
                'client_id'     => $clientId,
                'client_secret' => $clientSecret,
            ];
        }
        return $out;
    }
}
