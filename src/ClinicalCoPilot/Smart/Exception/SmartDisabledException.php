<?php

/**
 * SmartDisabledException — the SMART client was instantiated while the
 * COPILOT_FHIR_CLIENT_ENABLED feature flag is off (default). The client must
 * never make outbound calls when disabled.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

final class SmartDisabledException extends SmartClientException
{
}
