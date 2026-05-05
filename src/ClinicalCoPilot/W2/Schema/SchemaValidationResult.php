<?php

/**
 * SchemaValidationResult — outcome of a single JsonSchemaValidator run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Schema;

final readonly class SchemaValidationResult
{
    /**
     * @param list<string> $errors Flat list of leaf-level error messages with JSON-pointer paths.
     */
    public function __construct(
        public bool $valid,
        public array $errors,
    ) {}
}
