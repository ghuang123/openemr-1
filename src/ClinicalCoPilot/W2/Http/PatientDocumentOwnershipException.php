<?php

/**
 * PatientDocumentOwnershipException — thrown by {@see PatientDocumentLocator}
 * when a document's foreign_id does not match the requested pid.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

final class PatientDocumentOwnershipException extends \RuntimeException
{
}
