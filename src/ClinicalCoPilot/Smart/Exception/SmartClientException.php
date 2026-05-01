<?php

/**
 * SmartClientException — base exception for the outbound SMART-on-FHIR client.
 *
 * Subclasses signal specific failure categories that the FHIR adapter (Track 2)
 * and clinical orchestrator (Track 5) can map to verification statuses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

class SmartClientException extends \RuntimeException
{
}
