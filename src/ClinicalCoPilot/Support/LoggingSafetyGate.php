<?php

/**
 * LoggingSafetyGate — startup safety assertion for Clinical Co-Pilot logging configuration.
 *
 * Before the co-pilot processes any patient data, this gate verifies that the
 * OpenEMR logging configuration will not capture PHI-bearing agent payloads in
 * the audit log or API log tables. If an unsafe logging posture is detected, the
 * gate returns an admin-actionable error string that can be surfaced immediately
 * rather than allowing the co-pilot to run in a known-unsafe configuration.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Support;

use OpenEMR\Core\OEGlobalsBag;

/**
 * Pure static safety gate: checks OpenEMR logging globals for PHI-unsafe postures
 * that would cause agent-read payloads to be written to the audit log or API log.
 *
 * This class has no side effects. Call {@see self::check()} before any co-pilot
 * operation and block launch if it returns a non-null error string.
 */
final class LoggingSafetyGate
{
    /**
     * Checks whether the current OpenEMR logging configuration is safe for
     * Clinical Co-Pilot use.
     *
     * Returns null when logging is safe.
     * Returns a human-readable, admin-actionable error string when an unsafe
     * posture is detected so the administrator knows exactly which setting to
     * change and where to find it in the OpenEMR UI.
     *
     * Checks performed:
     *  1. SQL SELECT query audit logging (audit_events_query): if enabled, all
     *     SQL SELECT queries — including those that retrieve chart data during
     *     co-pilot evidence assembly — are written verbatim to the audit log,
     *     creating a secondary PHI store.
     *  2. Full API payload logging (api_log_option = 2): if enabled, complete
     *     HTTP request and response bodies are captured in the API log, which
     *     would record the co-pilot evidence bundle and LLM responses as PHI.
     */
    public static function check(): ?string
    {
        $globals = OEGlobalsBag::getInstance();
        $auditEventsQuery = method_exists($globals, 'getBoolean')
            ? $globals->getBoolean('audit_events_query')
            : (bool) $globals->get('audit_events_query');
        $apiLogOption = method_exists($globals, 'getInt')
            ? $globals->getInt('api_log_option')
            : (int) $globals->get('api_log_option');

        // Check 1: SQL SELECT query audit logging.
        // When audit_events_query is enabled, every SQL SELECT executed during
        // co-pilot evidence assembly is written to the `log` table, creating a
        // secondary store of PHI-bearing query content.
        if ($auditEventsQuery) {
            return 'Co-Pilot disabled: SQL SELECT query audit logging is enabled '
                . '(Administration > Globals > Logging > \'Audit Logging SELECT Query\'). '
                . 'Disable it before using the Co-Pilot to prevent PHI-bearing query '
                . 'content from being written to the audit log.';
        }

        // Check 2: Full API payload logging.
        // api_log_option = 2 means full request and response bodies are logged,
        // which would capture the co-pilot evidence bundle and model responses
        // as PHI in the API log. Values 0 (no logging) and 1 (minimal logging,
        // bodies suppressed) are safe.
        if ($apiLogOption === 2) {
            return 'Co-Pilot disabled: Full API payload logging is enabled '
                . '(Administration > Globals > Logging > \'API Log Option\' is set to '
                . '\'Full Logging\'). Change it to \'No logging\' or \'Minimal Logging\' '
                . 'before using the Co-Pilot to prevent PHI from being written to the API log.';
        }

        return null;
    }
}
