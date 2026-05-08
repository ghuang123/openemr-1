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
        if (!class_exists(OpisValidator::class) || !class_exists(ErrorFormatter::class)) {
            $errors = [];
            $this->validateNode($payload, $schema, '$', $schema, $errors);
            return new SchemaValidationResult($errors === [], array_slice($errors, 0, 25));
        }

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

    /**
     * Portable fallback for the schema subset used by lab_pdf.json and intake_form.json.
     *
     * @param mixed                $value
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $rootSchema
     * @param list<string>         $errors
     */
    private function validateNode(
        mixed $value,
        array $schema,
        string $path,
        array $rootSchema,
        array &$errors,
    ): void {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $schema = $this->resolveRef($schema['$ref'], $rootSchema) ?? $schema;
        }

        $oneOf = $schema['oneOf'] ?? null;
        if (is_array($oneOf)) {
            $matches = 0;
            foreach ($oneOf as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }
                $candidateErrors = [];
                /** @var array<string, mixed> $candidate */
                $this->validateNode($value, $candidate, $path, $rootSchema, $candidateErrors);
                if ($candidateErrors === []) {
                    $matches++;
                }
            }
            if ($matches !== 1) {
                $errors[] = sprintf('%s must match exactly one allowed schema, matched %d', $path, $matches);
            }
            return;
        }

        if (!$this->matchesType($value, $schema['type'] ?? null)) {
            $errors[] = sprintf('%s has invalid type', $path);
            return;
        }

        if (
            array_key_exists('enum', $schema)
            && is_array($schema['enum'])
            && !in_array($value, $schema['enum'], true)
        ) {
            $errors[] = sprintf('%s has value outside allowed enum', $path);
        }

        if (is_string($value)) {
            if (isset($schema['minLength']) && is_int($schema['minLength']) && strlen($value) < $schema['minLength']) {
                $errors[] = sprintf('%s is shorter than minLength %d', $path, $schema['minLength']);
            }
            if (
                isset($schema['pattern'])
                && is_string($schema['pattern'])
                && preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/', $value) !== 1
            ) {
                $errors[] = sprintf('%s does not match required pattern', $path);
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < (float) $schema['minimum']) {
                $errors[] = sprintf('%s is below minimum %s', $path, (string) $schema['minimum']);
            }
            if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > (float) $schema['maximum']) {
                $errors[] = sprintf('%s is above maximum %s', $path, (string) $schema['maximum']);
            }
        }

        if (is_array($value) && array_is_list($value)) {
            if (isset($schema['minItems']) && is_int($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = sprintf('%s has fewer than %d items', $path, $schema['minItems']);
            }
            $items = $schema['items'] ?? null;
            if (is_array($items)) {
                foreach ($value as $i => $item) {
                    /** @var array<string, mixed> $items */
                    $this->validateNode($item, $items, $path . '[' . $i . ']', $rootSchema, $errors);
                }
            }
        }

        if (is_array($value) && !array_is_list($value)) {
            $required = $schema['required'] ?? [];
            if (is_array($required)) {
                foreach ($required as $field) {
                    if (is_string($field) && !array_key_exists($field, $value)) {
                        $errors[] = sprintf('%s.%s is required', $path, $field);
                    }
                }
            }

            $properties = $schema['properties'] ?? [];
            if (is_array($properties)) {
                foreach ($properties as $field => $propertySchema) {
                    if (!is_string($field) || !array_key_exists($field, $value) || !is_array($propertySchema)) {
                        continue;
                    }
                    /** @var array<string, mixed> $propertySchema */
                    $this->validateNode($value[$field], $propertySchema, $path . '.' . $field, $rootSchema, $errors);
                }

                if (($schema['additionalProperties'] ?? true) === false) {
                    $allowed = array_flip(array_filter(array_keys($properties), 'is_string'));
                    foreach ($value as $field => $_) {
                        if (is_string($field) && !isset($allowed[$field])) {
                            $errors[] = sprintf('%s.%s is not allowed', $path, $field);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param mixed $type
     */
    private function matchesType(mixed $value, mixed $type): bool
    {
        if ($type === null) {
            return true;
        }
        if (is_array($type)) {
            foreach ($type as $singleType) {
                if ($this->matchesType($value, $singleType)) {
                    return true;
                }
            }
            return false;
        }
        if (!is_string($type)) {
            return true;
        }

        return match ($type) {
            'object'  => is_array($value) && !array_is_list($value),
            'array'   => is_array($value) && array_is_list($value),
            'string'  => is_string($value),
            'number'  => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'null'    => $value === null,
            default   => true,
        };
    }

    /**
     * @param array<string, mixed> $rootSchema
     * @return array<string, mixed>|null
     */
    private function resolveRef(string $ref, array $rootSchema): ?array
    {
        if (!str_starts_with($ref, '#/')) {
            return null;
        }
        $node = $rootSchema;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($node) || !isset($node[$part])) {
                return null;
            }
            $node = $node[$part];
        }
        return is_array($node) ? $node : null;
    }
}
