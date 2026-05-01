<?php

/**
 * SmartCallbackHandler — handles the second leg of the EHR-launched OAuth
 * dance: state validation + code exchange.
 *
 * Inputs (from the EHR's redirect to redirect_uri):
 *   - code:  the authorization code to exchange.
 *   - state: must match the value stored in the session bag.
 *
 * On success the handler:
 *   - Looks up SMART configuration via SmartDiscoveryCache.
 *   - POSTs to token_endpoint with grant_type=authorization_code, code,
 *     redirect_uri, client_id, client_secret, code_verifier.
 *   - Persists the resulting access_token / refresh_token / id_token via
 *     SmartTokenStore.
 *   - Returns the freshly-stored SmartToken to the caller (the entry-point
 *     redirects to the Co-Pilot panel).
 *
 * The handler does NOT cryptographically validate the id_token signature
 * against the EHR's JWKS in v1. We extract the `sub` / `iss` / `aud` claims
 * for telemetry but rely on the TLS-secured token-endpoint POST + state
 * binding for the trust boundary. Full JWKS validation is a follow-up
 * (tracked in capability matrix).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartLaunchFailedException;
use Psr\Clock\ClockInterface;

final class SmartCallbackHandler
{
    public function __construct(
        private readonly SmartClientConfig $config,
        private readonly SmartDiscoveryCache $discovery,
        private readonly SmartLaunchSession $session,
        private readonly SmartTokenStore $tokenStore,
        private readonly ClientInterface $httpClient,
        private readonly ClockInterface $clock,
    ) {
    }

    public function handle(string $code, string $state): SmartToken
    {
        if (!$this->config->enabled) {
            throw new SmartDisabledException('Co-Pilot SMART client is disabled (feature flag off).');
        }

        if (trim($code) === '' || trim($state) === '') {
            throw new SmartLaunchFailedException('SMART callback missing code or state.');
        }

        $context = $this->session->getLaunchContext();
        if ($context === null) {
            throw new SmartLaunchFailedException('SMART callback received but no launch context in session.');
        }

        $expectedState = (string) ($context['state'] ?? '');
        if ($expectedState === '' || !hash_equals($expectedState, $state)) {
            // Clear the in-flight context so the user must restart the dance.
            $this->session->clearLaunchContext();
            throw new SmartLaunchFailedException('SMART callback state mismatch.');
        }

        $iss = (string) ($context['iss'] ?? '');
        if ($iss === '' || !$this->config->isIssAllowed($iss)) {
            $this->session->clearLaunchContext();
            throw new SmartLaunchFailedException('SMART callback iss invalid.');
        }

        $codeVerifier = (string) ($context['code_verifier'] ?? '');
        if ($codeVerifier === '') {
            $this->session->clearLaunchContext();
            throw new SmartLaunchFailedException('SMART callback missing PKCE code_verifier.');
        }

        $userId = $this->session->userId();
        if ($userId === null) {
            throw new SmartLaunchFailedException('SMART callback received but no user logged in.');
        }

        $credentials = $this->config->credentialsFor($iss);
        $smartConfig = $this->discovery->get($iss);
        $tokenEndpoint = (string) ($smartConfig['token_endpoint'] ?? '');
        if ($tokenEndpoint === '') {
            throw new SmartLaunchFailedException('SMART discovery missing token_endpoint.');
        }

        $payload = $this->postTokenExchange($tokenEndpoint, [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->config->redirectUri,
            'client_id'     => $credentials['client_id'],
            'client_secret' => $credentials['client_secret'],
            'code_verifier' => $codeVerifier,
        ]);

        $token = $this->buildTokenFromPayload($userId, $iss, $payload);
        $this->tokenStore->save($token);
        $this->session->clearLaunchContext();

        return $token;
    }

    /**
     * @param array<string, string> $form
     * @return array<string, mixed>
     */
    private function postTokenExchange(string $endpoint, array $form): array
    {
        try {
            $response = $this->httpClient->request('POST', $endpoint, [
                'form_params' => $form,
                'headers'     => [
                    'Accept' => 'application/json',
                ],
                'http_errors' => true,
                'connect_timeout' => 10,
                'timeout'         => 20,
            ]);
        } catch (GuzzleException $e) {
            throw new SmartLaunchFailedException('SMART token exchange failed.', 0, $e);
        }

        $body = (string) $response->getBody();
        /** @var mixed $decoded */
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new SmartLaunchFailedException('SMART token endpoint returned non-JSON payload.');
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildTokenFromPayload(int $userId, string $iss, array $payload): SmartToken
    {
        $accessToken = (string) ($payload['access_token'] ?? '');
        if ($accessToken === '') {
            throw new SmartLaunchFailedException('SMART token endpoint returned no access_token.');
        }

        $expiresIn = (int) ($payload['expires_in'] ?? 3600);
        if ($expiresIn <= 0) {
            $expiresIn = 3600;
        }
        $expiresAt = $this->clock->now()->modify('+' . $expiresIn . ' seconds');
        if ($expiresAt === false) {
            throw new SmartLaunchFailedException('Failed to compute SMART token expiry.');
        }

        $scopesRaw = (string) ($payload['scope'] ?? $this->config->defaultScopes);
        $scopes = array_values(array_filter(array_map('trim', explode(' ', $scopesRaw))));

        $refreshToken = isset($payload['refresh_token']) && is_string($payload['refresh_token']) && $payload['refresh_token'] !== ''
            ? $payload['refresh_token']
            : null;
        $idToken = isset($payload['id_token']) && is_string($payload['id_token']) && $payload['id_token'] !== ''
            ? $payload['id_token']
            : null;
        $patientFhirId = isset($payload['patient']) && is_string($payload['patient']) && $payload['patient'] !== ''
            ? $payload['patient']
            : null;

        return new SmartToken(
            userId: $userId,
            fhirIss: $iss,
            patientFhirId: $patientFhirId,
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            idToken: $idToken,
            expiresAt: $expiresAt,
            scopes: $scopes,
            lastRefreshAt: null,
            refreshFailed: false,
        );
    }
}
