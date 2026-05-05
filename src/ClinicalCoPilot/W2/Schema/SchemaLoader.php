<?php

/**
 * SchemaLoader — single source of truth for the W2 JSON Schema files.
 *
 * Loads `schemas/lab_pdf.json` and `schemas/intake_form.json` from disk on
 * demand and caches the decoded array in-process. The schemas are also the
 * `input_schema` we pass to the Anthropic Messages API tool-forcing envelope,
 * so callers receive the same canonical shape used at the LLM boundary.
 *
 * The schema files are checked into the repo at the project root under
 * `schemas/`, alongside `W2_ARCHITECTURE.md`. This loader resolves them
 * relative to the OpenEMR webroot at runtime; the path is overridable for
 * isolated unit tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Schema;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

final class SchemaLoader
{
    public const LAB_PDF_FILENAME     = 'lab_pdf.json';
    public const INTAKE_FORM_FILENAME = 'intake_form.json';

    /** @var array<string, array<string, mixed>> Filename → decoded schema. */
    private array $cache = [];

    private readonly string $schemaDir;

    public function __construct(?string $schemaDir = null)
    {
        $this->schemaDir = $schemaDir ?? self::defaultSchemaDir();
    }

    /**
     * @return array<string, mixed>
     * @throws CoPilotException when the schema file cannot be read.
     */
    public function loadFor(string $docType): array
    {
        $filename = match ($docType) {
            ExtractedFacts::DOC_TYPE_LAB_PDF     => self::LAB_PDF_FILENAME,
            ExtractedFacts::DOC_TYPE_INTAKE_FORM => self::INTAKE_FORM_FILENAME,
            default                              => throw new CoPilotException('Unknown docType: ' . $docType),
        };

        if (isset($this->cache[$filename])) {
            return $this->cache[$filename];
        }

        $path = $this->schemaDir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path) || !is_readable($path)) {
            throw new CoPilotException('Schema file not readable: ' . $path);
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new CoPilotException('Failed to read schema file: ' . $path);
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new CoPilotException('Schema file is not valid JSON: ' . $path);
        }

        /** @var array<string, mixed> $decoded */
        $this->cache[$filename] = $decoded;
        return $decoded;
    }

    /**
     * Resolves the default `schemas/` directory.
     * Walks up from this file location to the repo root.
     */
    private static function defaultSchemaDir(): string
    {
        // src/ClinicalCoPilot/W2/Schema/SchemaLoader.php → repo root is 4 levels up.
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'schemas';
    }
}
