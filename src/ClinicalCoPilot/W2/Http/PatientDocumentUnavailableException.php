<?php

/**
 * PatientDocumentUnavailableException — thrown when a document row belongs to
 * the requested patient, but its underlying file cannot be read from disk.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

final class PatientDocumentUnavailableException extends \RuntimeException
{
}
