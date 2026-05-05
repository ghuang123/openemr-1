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
     * @param array<string, mixed>           $payload Already-decoded payload (e.g. tool input).
     * @param array<string, mixed>|object    $schema  JSON Schema as an associative array OR a decoded object.
     *                                                Both shapes are accepted; the validator normalises internally.
     * @return SchemaValidationResult
     */
    public function validate(array $payload, array|object $schema): SchemaValidationResult
    {
        // Opis requires both inputs as objects/stdclass for keyword spec compliance.
        $payloadObj = $this->arrayToObject($payload);
        $schemaObj  = is_object($schema) ? $schema : $this->arrayToObject($schema);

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
        // multiple=true returns a flat list of leaf errors with full data path,
        // which is the most useful shape for both eval and developer debugging.
        $messages = $formatter->formatFlat($error);

        // Normalise into list<string>: ErrorFormatter::formatFlat returns
        // list<string>, but we re-list via array_values for PHPStan ergonomics.
        $errors = array_values(array_map(static fn ($m): string => (string) $m, $messages));

        return new SchemaValidationResult(false, $errors);
    }

    /**
     * Recursively converts an associative array to a stdClass tree.
     * List arrays (numeric, sequential keys) stay as arrays — this is the
     * shape Opis expects for JSON arrays.
     *
     * @param array<int|string, mixed> $value
     */
    private function arrayToObject(array $value): \stdClass|array
    {
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = is_array($item) ? $this->arrayToObject($item) : $item;
            }
            return $out;
        }

        $obj = new \stdClass();
        foreach ($value as $k => $v) {
            $key = (string) $k;
            $obj->{$key} = is_array($v) ? $this->arrayToObject($v) : $v;
        }
        return $obj;
    }
}
