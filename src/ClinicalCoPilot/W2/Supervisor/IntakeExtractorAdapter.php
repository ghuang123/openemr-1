<?php

/**
 * IntakeExtractorAdapter — bridges IntakeExtractor (V3 worker) into the
 * supervisor's IntakeExtractorPort without modifying the worker class.
 *
 * The supervisor (V8e) defines IntakeExtractorPort as a minimal extraction
 * contract so isolated tests can substitute a fake without pulling the
 * worker's full dependency graph (SchemaLoader, JsonSchemaValidator,
 * ExtractionCacheInterface, fixture files). This adapter is the production
 * bridge at the DI boundary: it delegates every call directly to the
 * concrete IntakeExtractor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;

/**
 * Wraps the concrete IntakeExtractor to satisfy IntakeExtractorPort.
 *
 * The adapter is intentionally thin — one delegating call per method — so the
 * seam is obvious and the worker class remains free of port-awareness.
 */
final class IntakeExtractorAdapter implements IntakeExtractorPort
{
    public function __construct(
        private readonly IntakeExtractor $extractor,
    ) {}

    #[\Override]
    public function extract(
        string $filePath,
        string $docType,
        int $documentId,
        int $pid,
        ?array $expectedPatient = null,
    ): ExtractedFacts {
        return $this->extractor->extract($filePath, $docType, $documentId, $pid, $expectedPatient);
    }
}
