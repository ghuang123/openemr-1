<?php

/**
 * JsonSchemaValidator — wraps Opis\JsonSchema for the W2 extraction path.
 *
 * Responsible for validating the model's tool-input payload against the
 * authoritative JSON Schema files (`schemas/lab_pdf.json`, `schemas/intake_form.json`).
 *
 * The Anthropic Messages API tool-forcing envelope already constrains the
 * shape of what the model emits, but tool-forcing is a soft constraint —
 * the model can still omit required fields under load or invent enum values.
 * This validator is the second line of defense and powers the eval gate's
 * `schema_valid` rubric.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Schema;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator as OpisValidator;

final class JsonSchemaValidator
{
    /**
     * Validates the supplied payload against the supplied JSON Schema.
     *
     * @param array<string, mixed> $payload Already-decoded payload (e.g. tool input).
     * @param array<string, mixed> $schema  JSON Schema as an associative array.
     */
    public function validate(array $payload, array $schema): SchemaValidationResult
    {
        $payloadJson = json_encode($payload);
        $schemaJson  = json_encode($schema);
        if ($payloadJson === false || $schemaJson === false) {
            return new SchemaValidationResult(false, ['Failed to encode payload or schema as JSON.']);
        }

        // Round-trip via json_decode($json, false) yields a proper stdClass-rooted
        // tree where assoc-arrays become objects and lists stay as arrays — exactly
        // the shape Opis expects for spec-compliant JSON Schema validation.
        /** @var mixed $payloadObj */
        $payloadObj = json_decode($payloadJson, false);
        /** @var mixed $schemaObj */
        $schemaObj  = json_decode($schemaJson, false);

        if (!is_object($schemaObj)) {
            return new SchemaValidationResult(false, ['Schema must decode to a JSON object.']);
        }

        $validator = new OpisValidator();
        $result    = $validator->validate($payloadObj, $schemaObj);

        if ($result->isValid()) {
            return new SchemaValidationResult(true, []);
        }

        $error = $result->error();
        if ($error === null) {
            return new SchemaValidationResult(false, ['Validation failed without a specific error message.']);
        }

        $formatter = new ErrorFormatter();
        // formatFlat returns a flat list of leaf errors with full data path.
        $messages = $formatter->formatFlat($error);

        $errors = array_values(array_map(
            static fn (mixed $m): string => is_string($m) ? $m : '(non-string error)',
            $messages,
        ));

        return new SchemaValidationResult(false, $errors);
    }
}
