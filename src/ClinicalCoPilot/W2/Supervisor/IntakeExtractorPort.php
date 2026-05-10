<?php

/**
 * IntakeExtractorPort — supervisor-side port for the IntakeExtractor worker.
 *
 * The supervisor depends on this minimal contract instead of the concrete
 * {@see \OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor} so that:
 *
 *  1. Isolated tests can substitute a fake without standing up the full
 *     IntakeExtractor dependency graph (SchemaLoader, JsonSchemaValidator,
 *     ExtractionCacheInterface, fixture files).
 *  2. The worker class stays untouched per V8e scope rules — IntakeExtractor
 *     does not implement this interface; a thin adapter at the DI boundary
 *     bridges the two when wiring production code. This keeps V3's contract
 *     stable while letting the supervisor own its own port shape.
 *
 * The signature mirrors {@see \OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor::extract()}
 * one-for-one so the adapter is a single delegating call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

interface IntakeExtractorPort
{
    /**
     * Extracts structured facts from one document.
     *
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     *
     * @throws CoPilotException on schema validation failure, file IO failure,
     *                          or upstream model failure.
     */
    public function extract(
        string $filePath,
        string $docType,
        int $documentId,
        int $pid,
        ?array $expectedPatient = null,
    ): ExtractedFacts;
}
