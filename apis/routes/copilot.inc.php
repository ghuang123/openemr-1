<?php

/**
 * Clinical Co-Pilot API Routes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\ClinicalCoPilot\Controller\CoPilotRestController;
use OpenEMR\Common\Http\HttpRestRequest;

return [
    // --- Clinical Co-Pilot ---
    // Single route using :action so resource="copilot" → scope user/copilot.write authorises all three actions.
    "POST /api/copilot/:action" => function (string $action, HttpRestRequest $request) {
        if (class_exists('OpenEMR\RestControllers\Config\RestConfig')) {
             \OpenEMR\RestControllers\Config\RestConfig::request_authorization_check($request, "patients", "demo");
        }
        $data = (array) (json_decode((string) file_get_contents("php://input"), true) ?? []);
        $controller = new CoPilotRestController();
        return match ($action) {
            'session'  => $controller->postSession($data, $request),
            'briefing' => $controller->postBriefing($data, $request),
            'clarify'  => $controller->postClarify($data, $request),
            default    => ['error' => 'Unknown copilot action', 'code' => 404],
        };
    },
];
