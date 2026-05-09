<?php

/**
 * Raised when extracted document identity does not match the active chart.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

final class PatientDocumentIdentityMismatchException extends \RuntimeException
{
}
