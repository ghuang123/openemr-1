<?php

/**
 * FhirMappingException — domain exception raised by FHIR resource mappers when
 * a single resource row is malformed or missing a required field.
 *
 * Mappers raise this exception, the fetcher logs it at WARNING level and
 * skips the row. The bundle as a whole is not aborted; partial bundles are
 * preferred over complete failure when only a subset of resources is bad.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Fhir\Exception;

final class FhirMappingException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $resourceType = '',
        public readonly ?string $resourceId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
