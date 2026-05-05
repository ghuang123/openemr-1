<?php

/**
 * SchemaValidRubric — verifies the actual_result payload validates against
 * the W2 lab_pdf or intake_form JSON Schema.
 *
 * Pass threshold: 100% (any schema violation fails the gate).
 * Reuses {@see JsonSchemaValidator} so the eval gate enforces the same
 * contract the IntakeExtractor enforces at runtime — a single source of
 * truth for "valid extracted facts."
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;

final class SchemaValidRubric implements RubricInterface
{
    private ?string $lastFailure = null;

    public function __construct(
        private readonly JsonSchemaValidator $validator,
        private readonly SchemaLoader $schemas,
    ) {
    }

    public function name(): string
    {
        return 'schema_valid';
    }

    public function passThreshold(): float
    {
        return 1.0;
    }

    public function evaluate(array $case, array $actualResult): bool
    {
        $this->lastFailure = null;

        $payload = $actualResult['payload'] ?? null;
        if (!is_array($payload)) {
            $this->lastFailure = 'actual_result missing "payload" array';
            return false;
        }

        $docType = $actualResult['doc_type'] ?? null;
        if (!is_string($docType) || $docType === '') {
            $input = $case['input'] ?? null;
            if (is_array($input) && isset($input['doc_type']) && is_string($input['doc_type'])) {
                $docType = $input['doc_type'];
            }
        }
        if (!is_string($docType) || $docType === '') {
            $this->lastFailure = 'actual_result missing "doc_type" string';
            return false;
        }

        try {
            $schema = $this->schemas->loadFor($docType);
        } catch (CoPilotException $e) {
            $this->lastFailure = 'schema load failed for doc_type=' . $docType;
            return false;
        }

        /** @var array<string, mixed> $payload */
        $result = $this->validator->validate($payload, $schema);
        if (!$result->valid) {
            $this->lastFailure = 'schema invalid: ' . implode(' | ', array_slice($result->errors, 0, 3));
            return false;
        }

        return true;
    }

    public function lastFailureReason(): ?string
    {
        return $this->lastFailure;
    }
}
