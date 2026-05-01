<?php

/**
 * SmartFhirClient — Guzzle-based outbound FHIR R4 client with proactive +
 * reactive token refresh.
 *
 * Refresh policy (verbatim from Track 3 spec):
 *   - Proactive (silent): every request runs `ensureFreshToken()` which
 *     refreshes when `expires_at - now() < 60s`.
 *   - Reactive (401): a 401 from the upstream EHR triggers one refresh and
 *     one retry. If the retry still fails, throw SmartReauthRequiredException.
 *   - Refresh failure: token row is marked `refresh_failed=1` and we throw
 *     SmartReauthRequiredException; no further attempts until a fresh launch.
 *   - 429: honor `Retry-After` once. Second 429 → SmartRateLimitException.
 *   - 5xx: single retry with 500ms jitter. Then SmartUpstreamException.
 *
 * Telemetry: span attributes follow the Co-Pilot allowlist
 * (`openemr.copilot.smart.*`). NEVER log: tokens, codes, state, secrets,
 * resource bodies, PHI identifiers.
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
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartRateLimitException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartReauthRequiredException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartUpstreamException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

final class SmartFhirClient
{
    public const REFRESH_LEAD_SECONDS = 60;

    public function __construct(
        private readonly SmartClientConfig $config,
        private readonly SmartTokenStore $tokenStore,
        private readonly SmartDiscoveryCache $discovery,
        private readonly ClientInterface $httpClient,
        private readonly ClockInterface $clock,
        private readonly ObservabilityServiceInterface $observability,
        private readonly int $userId,
        private readonly string $fhirIss,
    ) {
        if (!$this->config->enabled) {
            throw new SmartDisabledException(
                'Co-Pilot SMART client is disabled (feature flag off).',
            );
        }
    }

    /**
     * GET a FHIR resource. Returns the decoded JSON body.
     *
     * @param  array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    public function getResource(string $resourceType, string $id, array $query = []): array
    {
        $path = $this->joinPath($this->fhirIss, $resourceType . '/' . $id);
        return $this->doFhirJsonRequest('GET', $path, $query, $resourceType);
    }

    /**
     * Search a FHIR resource (returns the bundle's body).
     *
     * @param  array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    public function search(string $resourceType, array $query = []): array
    {
        $path = $this->joinPath($this->fhirIss, $resourceType);
        return $this->doFhirJsonRequest('GET', $path, $query, $resourceType);
    }

    /**
     * Refresh the stored token using the OAuth2 refresh_token grant. Returns
     * the new SmartToken (also persisted via SmartTokenStore::save).
     *
     * @throws SmartReauthRequiredException when refresh fails (no refresh
     *                                      token, refresh rejected, etc.).
     */
    public function refresh(): SmartToken
    {
        $token = $this->loadToken();
        if ($token->refreshFailed || $token->refreshToken === null) {
            $this->tokenStore->markRefreshFailed($this->userId, $this->fhirIss);
            throw new SmartReauthRequiredException(
                'SMART refresh token unavailable; user must re-launch.',
            );
        }

        $smartConfig = $this->discovery->get($this->fhirIss);
        $tokenEndpoint = (string) ($smartConfig['token_endpoint'] ?? '');
        if ($tokenEndpoint === '') {
            throw new SmartReauthRequiredException('SMART discovery missing token_endpoint.');
        }

        $credentials = $this->config->credentialsFor($this->fhirIss);

        try {
            $response = $this->httpClient->request('POST', $tokenEndpoint, [
                'form_params' => [
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $token->refreshToken,
                    'client_id'     => $credentials['client_id'],
                    'client_secret' => $credentials['client_secret'],
                ],
                'headers'         => ['Accept' => 'application/json'],
                'http_errors'     => true,
                'connect_timeout' => 10,
                'timeout'         => 20,
            ]);
        } catch (GuzzleException $e) {
            $this->tokenStore->markRefreshFailed($this->userId, $this->fhirIss);
            throw new SmartReauthRequiredException(
                'SMART refresh failed; user must re-launch.',
                0,
                $e,
            );
        }

        $payload = $this->decodeJson($response);
        $accessToken = (string) ($payload['access_token'] ?? '');
        if ($accessToken === '') {
            $this->tokenStore->markRefreshFailed($this->userId, $this->fhirIss);
            throw new SmartReauthRequiredException(
                'SMART refresh returned no access_token; user must re-launch.',
            );
        }

        $expiresIn = (int) ($payload['expires_in'] ?? 3600);
        $expiresAt = $this->clock->now()->modify('+' . max(1, $expiresIn) . ' seconds');
        if ($expiresAt === false) {
            throw new SmartReauthRequiredException('Failed to compute SMART token expiry.');
        }

        $scopesRaw = (string) ($payload['scope'] ?? implode(' ', $token->scopes));
        $scopes = array_values(array_filter(array_map('trim', explode(' ', $scopesRaw))));

        $refreshToken = isset($payload['refresh_token']) && is_string($payload['refresh_token']) && $payload['refresh_token'] !== ''
            ? $payload['refresh_token']
            : null;
        $idToken = isset($payload['id_token']) && is_string($payload['id_token']) && $payload['id_token'] !== ''
            ? $payload['id_token']
            : null;

        $newToken = new SmartToken(
            userId: $token->userId,
            fhirIss: $token->fhirIss,
            patientFhirId: $token->patientFhirId,
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            idToken: $idToken ?? $token->idToken,
            expiresAt: $expiresAt,
            scopes: $scopes,
            lastRefreshAt: $this->clock->now(),
            refreshFailed: false,
        );
        $this->tokenStore->save($newToken);

        return $newToken;
    }

    // -------------------------------------------------------------------
    // Internal request loop
    // -------------------------------------------------------------------

    /**
     * Run a FHIR JSON request with proactive refresh + reactive 401/429/5xx
     * handling. Each branch is wrapped in a span attribute so telemetry
     * always reports a final token_state and refresh_event.
     *
     * @param  array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    private function doFhirJsonRequest(
        string $method,
        string $url,
        array $query,
        string $resourceType,
    ): array {
        $token = $this->loadToken();
        $tokenState = 'fresh';
        $refreshEvent = null;

        if ($token->expiresWithin($this->clock->now(), self::REFRESH_LEAD_SECONDS)) {
            $token = $this->refresh();
            $tokenState = 'refreshed';
            $refreshEvent = 'proactive';
        }

        $startedAt = microtime(true);

        try {
            $response = $this->sendRequest($method, $url, $query, $token);
            $status = $response->getStatusCode();

            if ($status === 401) {
                // Reactive refresh: refresh once, retry once.
                try {
                    $token = $this->refresh();
                } catch (SmartReauthRequiredException $e) {
                    $this->emitTelemetry($resourceType, 'reauth_required', 'failed', null, $startedAt, SmartReauthRequiredException::class);
                    throw $e;
                }
                $tokenState = 'refreshed';
                $refreshEvent = 'reactive_401';
                $response = $this->sendRequest($method, $url, $query, $token);
                $status = $response->getStatusCode();
                if ($status === 401) {
                    $this->tokenStore->markRefreshFailed($this->userId, $this->fhirIss);
                    $this->emitTelemetry($resourceType, 'reauth_required', $refreshEvent, $status, $startedAt, SmartReauthRequiredException::class);
                    throw new SmartReauthRequiredException('SMART access denied after refresh; user must re-launch.');
                }
            }

            if ($status === 429) {
                $retryAfter = $this->parseRetryAfter($response);
                $response = $this->sendRequest($method, $url, $query, $token);
                $status = $response->getStatusCode();
                if ($status === 429) {
                    $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, $status, $startedAt, SmartRateLimitException::class);
                    throw new SmartRateLimitException(retryAfterSeconds: $retryAfter);
                }
            }

            if ($status >= 500 && $status < 600) {
                // 500ms jitter retry on 5xx.
                usleep(500_000 + random_int(0, 200_000));
                $response = $this->sendRequest($method, $url, $query, $token);
                $status = $response->getStatusCode();
                if ($status >= 500 && $status < 600) {
                    $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, $status, $startedAt, SmartUpstreamException::class);
                    throw new SmartUpstreamException(httpStatus: $status, message: 'SMART upstream 5xx after retry.');
                }
            }

            if ($status < 200 || $status >= 300) {
                $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, $status, $startedAt, SmartUpstreamException::class);
                throw new SmartUpstreamException(httpStatus: $status, message: 'SMART upstream non-2xx response.');
            }

            $body = $this->decodeJson($response);
            $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, $status, $startedAt, null);
            return $body;
        } catch (BadResponseException $e) {
            $status = $e->getResponse()?->getStatusCode();
            $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, $status, $startedAt, SmartUpstreamException::class);
            throw new SmartUpstreamException(httpStatus: $status, message: 'SMART upstream request failed.', previous: $e);
        } catch (GuzzleException $e) {
            $this->emitTelemetry($resourceType, $tokenState, $refreshEvent, null, $startedAt, SmartUpstreamException::class);
            throw new SmartUpstreamException(message: 'SMART upstream transport error.', previous: $e);
        }
    }

    /**
     * @param array<string, scalar|null> $query
     */
    private function sendRequest(
        string $method,
        string $url,
        array $query,
        SmartToken $token,
    ): ResponseInterface {
        $finalUrl = $url;
        if ($query !== []) {
            $separator = str_contains($url, '?') ? '&' : '?';
            $finalUrl = $url . $separator . http_build_query($query);
        }

        $request = new Psr7Request($method, $finalUrl, [
            'Authorization' => 'Bearer ' . $token->accessToken,
            'Accept'        => 'application/fhir+json',
        ]);

        return $this->httpClient->send($request, [
            'http_errors'     => false,
            'connect_timeout' => 10,
            'timeout'         => 20,
        ]);
    }

    private function loadToken(): SmartToken
    {
        $token = $this->tokenStore->load($this->userId, $this->fhirIss);
        if ($token === null) {
            throw new SmartReauthRequiredException(
                'No SMART token on file for this user/issuer; user must launch.',
            );
        }
        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        /** @var mixed $decoded */
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new SmartUpstreamException(
                httpStatus: $response->getStatusCode(),
                message: 'SMART upstream returned non-JSON payload.',
            );
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function parseRetryAfter(ResponseInterface $response): ?int
    {
        $value = $response->getHeaderLine('Retry-After');
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        return (int) $value;
    }

    private function joinPath(string $base, string $suffix): string
    {
        return rtrim($base, '/') . '/' . ltrim($suffix, '/');
    }

    private function emitTelemetry(
        string $resourceType,
        string $tokenState,
        ?string $refreshEvent,
        ?int $httpStatus,
        float $startedAt,
        ?string $errorClass,
    ): void {
        if (!$this->observability->isEnabled()) {
            return;
        }
        $attrs = [
            'openemr.copilot.smart.request_id'    => $this->requestId(),
            'openemr.copilot.smart.fhir_iss'      => $this->fhirIss,
            'openemr.copilot.smart.token_state'   => $tokenState,
            'openemr.copilot.smart.resource_type' => $resourceType,
            'openemr.copilot.smart.duration_ms'   => (int) ((microtime(true) - $startedAt) * 1000),
        ];
        if ($refreshEvent !== null) {
            $attrs['openemr.copilot.smart.refresh_event'] = $refreshEvent;
        }
        if ($httpStatus !== null) {
            $attrs['openemr.copilot.smart.http_status'] = $httpStatus;
        }
        if ($errorClass !== null) {
            $attrs['openemr.copilot.smart.error_class'] = $errorClass;
        }
        // Span attributes only — we do not emit a discrete event because the
        // Co-Pilot event allowlist (CoPilotService::ALLOWED_EVENT_NAMES) is
        // intentionally narrow. Span attributes flow through the
        // openemr.copilot.smart.* prefix which is allowlisted.
        $this->observability->setCurrentSpanAttributes($attrs);
    }

    /**
     * UUIDv4 — random 128-bit identifier formatted with the `4` version
     * nibble and the variant bits set per RFC 4122. New per-request, never
     * persisted, never PHI-bearing.
     */
    private function requestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
