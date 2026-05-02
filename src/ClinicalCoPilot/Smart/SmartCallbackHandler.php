<?php

/**
 * SmartCallbackHandler — handles the second leg of the EHR-launched OAuth
 * dance: state validation + code exchange + id_token JWKS verification.
 *
 * Inputs (from the EHR's redirect to redirect_uri):
 *   - code:  the authorization code to exchange.
 *   - state: must match the value stored in the session bag.
 *
 * On success the handler:
 *   - Looks up SMART configuration via SmartDiscoveryCache.
 *   - POSTs to token_endpoint with grant_type=authorization_code, code,
 *     redirect_uri, client_id, client_secret, code_verifier.
 *   - When the response includes an id_token, verifies the signature
 *     against the EHR's JWKS via SmartIdTokenVerifier (RS256/RS384/RS512
 *     allowlist; alg=none and HS* rejected). Standard claims (iss, aud,
 *     sub, exp, iat) are also enforced. A failure throws
 *     SmartLaunchFailedException — no token is persisted.
 *   - Persists the resulting access_token / refresh_token / id_token via
 *     SmartTokenStore.
 *   - Returns the freshly-stored SmartToken to the caller (the entry-point
 *     redirects to the Co-Pilot panel).
 *
 * SECURITY: id_token verification is the cryptographic gate that binds the
 * SMART launch to a specific upstream user. Without it, a token-endpoint
 * MITM could swap in a forged id_token and we'd accept it. See
 * SmartIdTokenVerifier for the full threat model.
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
    /**
     * @param SmartIdTokenVerifier|null $idTokenVerifier When the upstream
     *   token response includes an id_token AND $idTokenVerifier is non-null,
     *   the JWT is cryptographically verified against the EHR's JWKS. Null
     *   is permitted for the legacy test path (no id_token in fixture
     *   payload); a non-null verifier is REQUIRED in production. If the
     *   token response carries an id_token but no verifier is wired, the
     *   handler throws SmartLaunchFailedException — silent skip would
     *   defeat the security gate.
     */
    public function __construct(
        private readonly SmartClientConfig $config,
        private readonly SmartDiscoveryCache $discovery,
        private readonly SmartLaunchSession $session,
        private readonly SmartTokenStore $tokenStore,
        private readonly ClientInterface $httpClient,
        private readonly ClockInterface $clock,
        private readonly ?SmartIdTokenVerifier $idTokenVerifier = null,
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

        // Cryptographic gate: if the EHR returned an id_token, verify it
        // against the EHR's JWKS BEFORE persisting. A token response that
        // carries an id_token but no verifier is wired is a production
        // misconfiguration — fail closed rather than persist an unverified
        // user-binding.
        if (isset($payload['id_token']) && is_string($payload['id_token']) && $payload['id_token'] !== '') {
            if ($this->idTokenVerifier === null) {
                throw new SmartLaunchFailedException(
                    'SMART id_token present but no verifier wired; refusing to persist unverified token.',
                );
            }
            $jwksUri = $this->resolveJwksUri($iss, $smartConfig);
            $this->idTokenVerifier->verify(
                idToken: $payload['id_token'],
                expectedIss: $iss,
                jwksUri: $jwksUri,
                expectedAud: $credentials['client_id'],
            );
        }

        $token = $this->buildTokenFromPayload($userId, $iss, $payload);
        $this->tokenStore->save($token);
        $this->session->clearLaunchContext();

        return $token;
    }

    /**
     * Resolve the EHR's JWKS URI. Discovery doc's `jwks_uri` is preferred;
     * falls back to `${iss}/.well-known/jwks.json` per OIDC convention.
     *
     * @param array<string, mixed> $smartConfig
     */
    private function resolveJwksUri(string $iss, array $smartConfig): string
    {
        $jwksUri = $smartConfig['jwks_uri'] ?? null;
        if (is_string($jwksUri) && $jwksUri !== '') {
            return $jwksUri;
        }
        return rtrim($iss, '/') . '/.well-known/jwks.json';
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
