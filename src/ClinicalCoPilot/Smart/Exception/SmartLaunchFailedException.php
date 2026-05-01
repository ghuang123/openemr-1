<?php

/**
 * SmartLaunchFailedException — the EHR-launched OAuth dance failed before a
 * token was obtained (invalid `iss`, missing `launch`, state mismatch, code
 * exchange rejected, id_token validation failed, etc.).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

final class SmartLaunchFailedException extends SmartClientException
{
}
