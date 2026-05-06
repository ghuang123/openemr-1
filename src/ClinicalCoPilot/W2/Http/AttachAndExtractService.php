<?php

/**
 * AttachAndExtractService — backs the `?action=attach_and_extract` AJAX
 * endpoint.
 *
 * Resolves the document via {@see PatientDocumentLocator} (which enforces the
 * pid-vs-foreign_id ownership invariant), then delegates to
 * {@see IntakeExtractor::extract()} for the actual cache-or-extract pipeline.
 * The service does not interact with the DB directly — V3's classes own that.
 *
 * Output shape (see brief V8b):
 *   {"ok": true, "fact_count": 5, "cache_hit": false,
 *    "trace_id": "lf-xxxx", "document_id": 142}
 *
 * Ownership / security checks happen at the AJAX layer (CSRF + ACL + session
 * pid match); this service additionally enforces the document<->pid binding
 * via the locator. Callers should map ownership exceptions to HTTP 403 with
 * a generic body.
 *
 * **Future supervisor wiring (scaffolded — not yet active):**
 * When `$supervisor` is non-null, `run()` will delegate to
 * {@see CoPilotW2Supervisor::run()} rather than calling the extractor
 * directly. This routes the full supervisor graph (extraction → retrieval →
 * synthesis → critic) for a single uploaded document. The nullable+default-null
 * signature is an explicit transitional state: existing call sites are
 * unaffected; the supervisor is opt-in until the logic phase wires it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use Psr\Log\LoggerInterface;

final class AttachAndExtractService
{
    private const ALLOWED_DOC_TYPES = [
        ExtractedFacts::DOC_TYPE_LAB_PDF,
        ExtractedFacts::DOC_TYPE_INTAKE_FORM,
    ];

    public function __construct(
        private readonly PatientDocumentLocator $locator,
        private readonly IntakeExtractor $extractor,
        private readonly LoggerInterface $logger,
        // Nullable + default null = explicit transitional state. Existing call
        // sites pass no supervisor; new wiring passes a real CoPilotW2Supervisor.
        private readonly ?CoPilotW2Supervisor $supervisor = null,
    ) {
    }

    /**
     * Run the attach-and-extract flow.
     *
     * @return array{
     *     ok: true,
     *     fact_count: int,
     *     cache_hit: bool,
     *     document_id: int,
     *     doc_type: string,
     *     has_ambiguity: bool,
     * }
     *
     * @throws PatientDocumentNotFoundException
     * @throws PatientDocumentOwnershipException
     * @throws \DomainException for invalid doc_type input.
     */
    public function run(int $documentId, int $pid, string $docType): array
    {
        if (!in_array($docType, self::ALLOWED_DOC_TYPES, true)) {
            throw new \DomainException('Unsupported docType: ' . $docType);
        }

        $descriptor = $this->locator->loadDescriptorForExtraction($documentId, $pid);

        // TODO(scaffold): when $this->supervisor is non-null, route through
        // supervisor.run() instead. Build a SupervisorContext from ($pid,
        // $documentId, $docType, $descriptor) and call $this->supervisor->run($context).
        // The supervisor graph (extraction → retrieval → synthesis → critic) will then
        // own the full pipeline, replacing the direct $this->extractor->extract() call
        // below. Return shape may need to be extended (e.g. add synthesis output).
        $facts = $this->extractor->extract(
            filePath:   $descriptor->absolutePath,
            docType:    $docType,
            documentId: $descriptor->documentId,
            pid:        $pid,
        );

        $this->logger->info('W2: attach_and_extract.completed', [
            'pid_hash'      => SourceListService::pidHash($pid),
            'doc_id'        => $documentId,
            'doc_type'      => $docType,
            'filename_hash' => SourceListService::filenameHash($descriptor->filename),
            'cache_hit'     => $facts->cacheHit,
            'fact_count'    => $facts->factCount,
            'cost_usd'      => round($facts->costUsd, 6),
            'latency_ms'    => round($facts->latencyMs, 2),
        ]);

        return [
            'ok'            => true,
            'fact_count'    => $facts->factCount,
            'cache_hit'     => $facts->cacheHit,
            'document_id'   => $descriptor->documentId,
            'doc_type'      => $docType,
            'has_ambiguity' => $facts->hasAmbiguity,
        ];
    }
}
