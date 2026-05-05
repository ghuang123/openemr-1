<?php

/**
 * DocumentToExtract — descriptor of one document the supervisor will pass
 * to the IntakeExtractor worker.
 *
 * The supervisor doesn't open files itself — that's the extractor's job.
 * This DTO is the minimal envelope the supervisor needs to dispatch the
 * extractor: where the bytes live, what schema applies, and which
 * OpenEMR `documents` row it belongs to so the resulting `ExtractedFacts`
 * can be linked via FHIR `derivedFrom → DocumentReference`.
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

final readonly class DocumentToExtract
{
    /**
     * @param string $filePath   Absolute path readable by the extractor process.
     * @param string $docType    One of {@see ExtractedFacts::DOC_TYPE_LAB_PDF},
     *                           {@see ExtractedFacts::DOC_TYPE_INTAKE_FORM}.
     * @param int    $documentId OpenEMR `documents.id` for FHIR linkage.
     */
    public function __construct(
        public string $filePath,
        public string $docType,
        public int $documentId,
    ) {
        if ($filePath === '') {
            throw new \DomainException('DocumentToExtract: filePath must not be empty');
        }
        if ($documentId <= 0) {
            throw new \DomainException('DocumentToExtract: documentId must be positive');
        }
        if (
            $docType !== ExtractedFacts::DOC_TYPE_LAB_PDF
            && $docType !== ExtractedFacts::DOC_TYPE_INTAKE_FORM
        ) {
            throw new \DomainException('DocumentToExtract: unsupported docType ' . $docType);
        }
    }
}
