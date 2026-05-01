<?php

/**
 * launch.php — Co-Pilot SMART-on-FHIR client launch entry point.
 *
 * The CLIENT side of SMART-on-FHIR. This is NOT the OpenEMR Authorization
 * Server (that lives at src/RestControllers/SMART/SMARTAuthorizationController).
 * This file is an outbound launcher — it accepts an EHR's launch redirect,
 * begins the OAuth dance against the upstream EHR, and stores the resulting
 * tokens for use by the Co-Pilot's FHIR adapter (Track 2).
 *
 * Off-by-default: if COPILOT_FHIR_CLIENT_ENABLED is not truthy, this file
 * returns 404 without leaking the existence of the route.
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
use OpenEMR\ClinicalCoPilot\Smart\SmartClientConfig;
use OpenEMR\ClinicalCoPilot\Smart\SmartDiscoveryCache;
use OpenEMR\ClinicalCoPilot\Smart\SmartLaunchInitiator;
use OpenEMR\ClinicalCoPilot\Smart\SmartSessionAdapter;
use Psr\Clock\ClockInterface;

$config = SmartClientConfig::fromEnv();
if (!$config->enabled) {
    http_response_code(404);
    exit;
}

try {
    $iss = isset($_GET['iss']) && is_string($_GET['iss']) ? $_GET['iss'] : '';
    $launch = isset($_GET['launch']) && is_string($_GET['launch']) ? $_GET['launch'] : null;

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
    $clock = new class implements ClockInterface {
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    };
    $initiator = new SmartLaunchInitiator(
        config: $config,
        discovery: $discovery,
        session: $session,
        clock: $clock,
    );

    $authzUrl = $initiator->start($iss, $launch);
    header('Location: ' . $authzUrl);
    exit;
} catch (SmartDisabledException) {
    http_response_code(404);
    exit;
} catch (SmartClientException $exception) {
    ServiceContainer::getLogger()->error(
        'SMART launch failed',
        ['exception' => $exception],
    );
    http_response_code(400);
    die('SMART launch failed.');
} catch (\Throwable $exception) {
    ServiceContainer::getLogger()->error(
        'SMART launch unexpected error',
        ['exception' => $exception],
    );
    die('Unknown system error occurred');
}
