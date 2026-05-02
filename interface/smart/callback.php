<?php

/**
 * callback.php — Co-Pilot SMART-on-FHIR client OAuth callback.
 *
 * The CLIENT side of SMART-on-FHIR. Receives the authorization code + state
 * back from the upstream EHR's authorization endpoint, validates state, and
 * exchanges the code for an access token via the token endpoint. Stores the
 * token (encrypted) and redirects the user into the Co-Pilot panel.
 *
 * Off-by-default: if COPILOT_FHIR_CLIENT_ENABLED is not truthy, this file
 * returns 404.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartClientException;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartDisabledException;
use OpenEMR\ClinicalCoPilot\Smart\SmartCallbackHandler;
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartDiscoveryCache;
use OpenEMR\ClinicalCoPilot\Smart\SmartIdTokenVerifier;
use OpenEMR\ClinicalCoPilot\Smart\SmartJwksCache;
use OpenEMR\ClinicalCoPilot\Smart\SmartSessionAdapter;
use OpenEMR\ClinicalCoPilot\Smart\SmartTokenStore;
use OpenEMR\Common\Crypto\CryptoGen;
use Psr\Clock\ClockInterface;

$config = SmartClientConfig::fromEnv();
if (!$config->enabled) {
    http_response_code(404);
    exit;
}

try {
    $code = isset($_GET['code']) && is_string($_GET['code']) ? $_GET['code'] : '';
    $state = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';

    $httpClient = new \GuzzleHttp\Client();
    $discovery = new SmartDiscoveryCache(
        function (string $iss) use ($httpClient): array {
            $response = $httpClient->request('GET', rtrim($iss, '/') . '/.well-known/smart-configuration', [
                'headers' => ['Accept' => 'application/json'],
                'connect_timeout' => 10,
                'timeout' => 20,
            ]);
            $body = (string) $response->getBody();
            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('Discovery returned non-JSON');
            }
            /** @var array<string, mixed> $decoded */
            return $decoded;
        },
    );

    $session = new SmartSessionAdapter();
    $tokenStore = new SmartTokenStore(new CryptoGen());
    $clock = new class implements ClockInterface {
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    };

    // Cryptographic gate: id_token JWKS verifier. The JWKS cache is APCU-
    // backed (24h TTL) and shares the same fetcher pattern as discovery —
    // a Guzzle GET against the resolved jwks_uri. Without this, a token
    // endpoint MITM could forge the user-binding claim.
    $jwksCache = new SmartJwksCache(
        function (string $jwksUri) use ($httpClient): array {
            $response = $httpClient->request('GET', $jwksUri, [
                'headers' => ['Accept' => 'application/json'],
                'connect_timeout' => 10,
                'timeout' => 20,
            ]);
            $body = (string) $response->getBody();
            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('JWKS endpoint returned non-JSON');
            }
            /** @var array<string, mixed> $decoded */
            return $decoded;
        },
    );
    $idTokenVerifier = new SmartIdTokenVerifier($jwksCache, $clock);

    $handler = new SmartCallbackHandler(
        config: $config,
        discovery: $discovery,
        session: $session,
        tokenStore: $tokenStore,
        httpClient: $httpClient,
        clock: $clock,
        idTokenVerifier: $idTokenVerifier,
    );

    $handler->handle($code, $state);

    // Successful — bounce into the Co-Pilot panel. Track 6 will tighten this
    // to a deep link to the launching encounter; for v1 we land at the patient
    // finder so the user can confirm the SMART context loaded.
    header('Location: ' . ($GLOBALS['web_root'] ?? '') . '/interface/main/main_screen.php');
    exit;
} catch (SmartDisabledException) {
    http_response_code(404);
    exit;
} catch (SmartClientException $exception) {
    ServiceContainer::getLogger()->error(
        'SMART callback failed',
        ['exception' => $exception],
    );
    http_response_code(400);
    die('SMART callback failed.');
} catch (\Throwable $exception) {
    ServiceContainer::getLogger()->error(
        'SMART callback unexpected error',
        ['exception' => $exception],
    );
    die('Unknown system error occurred');
}
