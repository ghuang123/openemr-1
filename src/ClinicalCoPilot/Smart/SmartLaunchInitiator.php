<?php

/**
 * SmartLaunchInitiator — handles the first leg of the EHR-launched OAuth
 * dance.
 *
 * Responsibilities:
 *   1. Validate that the inbound `iss` query param is present in the
 *      configured allowlist (fail-closed).
 *   2. Look up SMART configuration from SmartDiscoveryCache (APCU-backed).
 *   3. Generate PKCE verifier + challenge (S256) and a CSRF state.
 *   4. Persist launch context to the session bag.
 *   5. Build the authorization URL the user should be redirected to.
 *
 * This class does NOT issue HTTP redirects directly — the thin entry-point
 * `interface/smart/launch.php` consumes the returned URL and sends a 302.
 * Keeps the class testable without a real HTTP environment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use Psr\Clock\ClockInterface;

final class SmartLaunchInitiator
{
    public function __construct(
        private readonly SmartClientConfig $config,
        private readonly SmartDiscoveryCache $discovery,
        private readonly SmartLaunchSession $session,
        private readonly ClockInterface $clock,
        /**
         * Random-bytes generator for PKCE / state. Test override.
         *
         * @var callable(int): string
         */
        private readonly mixed $randomBytes = null,
    ) {
    }

    /**
     * Build the authorization-endpoint URL the user must be redirected to.
     *
     * @throws SmartDisabledException if the feature flag is off.
     * @throws SmartLaunchFailedException on iss validation, discovery, or
     *                                    config failure.
     */
    public function start(string $iss, ?string $launch): string
    {
        if (!$this->config->enabled) {
            throw new SmartDisabledException('Co-Pilot SMART client is disabled (feature flag off).');
        }

        $iss = trim($iss);
        if ($iss === '') {
            throw new SmartLaunchFailedException('SMART launch missing iss parameter.');
        }
        if (!$this->config->isIssAllowed($iss)) {
            // Slug — never echo the raw iss back to the user (open-redirect risk).
            throw new SmartLaunchFailedException(sprintf(
                'SMART iss not in allowlist (slug=%s)',
                SmartClientConfig::issToSlug($iss),
            ));
        }

        $credentials = $this->config->credentialsFor($iss);
        $config = $this->discovery->get($iss);

        $authzEndpoint = (string) ($config['authorization_endpoint'] ?? '');
        if ($authzEndpoint === '') {
            throw new SmartLaunchFailedException('SMART discovery missing authorization_endpoint.');
        }

        $codeVerifier = $this->generateCodeVerifier();
        $codeChallenge = $this->codeChallengeFromVerifier($codeVerifier);
        $state = $this->generateState();

        $this->session->setLaunchContext([
            'iss'           => $iss,
            'launch'        => $launch,
            'state'         => $state,
            'code_verifier' => $codeVerifier,
            'created_at'    => $this->clock->now()->getTimestamp(),
        ]);

        $params = [
            'response_type'         => 'code',
            'client_id'             => $credentials['client_id'],
            'redirect_uri'          => $this->config->redirectUri,
            'scope'                 => $this->config->defaultScopes,
            'state'                 => $state,
            'aud'                   => $iss,
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];
        if ($launch !== null && $launch !== '') {
            $params['launch'] = $launch;
        }

        $separator = str_contains($authzEndpoint, '?') ? '&' : '?';
        return $authzEndpoint . $separator . http_build_query($params);
    }

    /**
     * Generate a 64-byte URL-safe code verifier per RFC 7636.
     */
    private function generateCodeVerifier(): string
    {
        $bytes = $this->randomBytesValue(64);
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function codeChallengeFromVerifier(string $verifier): string
    {
        $hash = hash('sha256', $verifier, true);
        return rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
    }

    private function generateState(): string
    {
        return bin2hex($this->randomBytesValue(32));
    }

    private function randomBytesValue(int $length): string
    {
        if ($this->randomBytes !== null) {
            return ($this->randomBytes)($length);
        }
        return random_bytes($length);
    }
}
