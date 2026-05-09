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
 * Security checks happen at the AJAX layer (CSRF + ACL). This service
 * additionally enforces the document<->pid binding via the locator. Callers
 * should map ownership exceptions to HTTP 403 and unavailable-file exceptions
 * to a doctor-actionable "re-upload the source" response.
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

use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\DocumentToExtract;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\PatientFactVectorIndexer;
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
        private readonly ?PatientFactVectorIndexer $patientFactIndexer = null,
    ) {
    }

    /**
     * Run the attach-and-extract flow.
     *
     * When a `$verifiedBundle` is supplied, the supervisor's critic node runs
     * real validation (PostGenerationValidator + VerifiedBundle). When it is null
     * (default), the critic logs a WARNING and passes through — the fallback path
     * used when the caller cannot or does not assemble the chart evidence bundle.
     *
     * Callers that have access to the W1 EvidenceAssembler SHOULD assemble the
     * bundle and pass it here so the critic produces meaningful verdicts. The AJAX
     * handler does this by calling the EvidenceSourceFactory before invoking run().
     *
     * @return array{
     *     ok: true,
     *     fact_count: int,
     *     cache_hit: bool,
     *     document_id: int,
     *     doc_type: string,
     *     has_ambiguity: bool,
     *     indexed_fact_count: int,
     * }
     *
     * @throws PatientDocumentNotFoundException
     * @throws PatientDocumentOwnershipException
     * @throws PatientDocumentUnavailableException
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     * @throws PatientDocumentIdentityMismatchException when extracted demographics do not match `$expectedPatient`.
     * @throws \DomainException for invalid doc_type input.
     */
    public function run(
        int $documentId,
        int $pid,
        string $docType,
        ?VerifiedBundle $verifiedBundle = null,
        ?array $expectedPatient = null,
    ): array {
        if (!in_array($docType, self::ALLOWED_DOC_TYPES, true)) {
            throw new \DomainException('Unsupported docType: ' . $docType);
        }

        $descriptor = $this->locator->loadDescriptorForExtraction($documentId, $pid);
        $extractionPath = $descriptor->absolutePath;
        $tempPath = null;
        $plainBytes = $this->locator->readDocumentBytes($descriptor);
        if ($plainBytes !== null && $plainBytes !== '') {
            $temp = tempnam(sys_get_temp_dir(), 'copilot_extract_');
            if ($temp === false || file_put_contents($temp, $plainBytes) === false) {
                if (is_string($temp)) {
                    @unlink($temp);
                }
                throw new \RuntimeException('Unable to prepare document for extraction.');
            }
            $tempPath = $temp;
            $extractionPath = $temp;
        }

        try {
            // When the supervisor is wired, route the full pipeline through it
            // (extraction → retrieval → synthesis → critic). The supervisor returns
            // a SupervisorRunResult; we project the first extracted-facts entry
            // into the AJAX response shape for backwards compatibility.
            //
            // When supervisor is absent (null), fall back to the direct extractor
            // path so existing call sites remain functional.
            if ($this->supervisor !== null) {
                try {
                    $context = new SupervisorContext(
                        pid: $pid,
                        doctorQuestion: null,
                        justUploadedDocId: $documentId,
                        unextractedDocuments: [
                            new DocumentToExtract(
                                filePath:   $extractionPath,
                                docType:    $docType,
                                documentId: $descriptor->documentId,
                            ),
                        ],
                        hasAbnormalChartLabs: false,
                        // When the caller assembled the chart evidence and ran
                        // VerificationLayer::verify(), the bundle is passed through
                        // here so the critic can run real validation.
                        // Null means the critic will log a WARNING and passes through.
                        verifiedBundle: $verifiedBundle,
                    );

                    $supervisorResult = $this->supervisor->run($context);

                    // Project extracted facts to the AJAX response shape.
                    // If extraction returned facts (normal path), use the first entry.
                    // If no facts were produced (all cached with empty list), use safe defaults.
                    $firstFacts = $supervisorResult->extractedFacts[0] ?? null;
                    $factCount  = $firstFacts !== null ? $firstFacts->factCount : 0;
                    $cacheHit   = $firstFacts !== null ? $firstFacts->cacheHit : false;
                    $hasAmbig   = $firstFacts !== null ? $firstFacts->hasAmbiguity : false;
                    $indexedCount = 0;
                    if ($firstFacts !== null) {
                        $this->assertPatientIdentityMatch($firstFacts, $expectedPatient);
                        $indexedCount = $this->indexApprovedFacts($firstFacts, $pid);
                    }

                    $this->logger->info('W2: attach_and_extract.supervisor.completed', [
                        'pid_hash'      => SourceListService::pidHash($pid),
                        'doc_id'        => $documentId,
                        'doc_type'      => $docType,
                        'cache_hit'     => $cacheHit,
                        'fact_count'    => $factCount,
                        'used_fallback' => $supervisorResult->synthesis->usedFallback,
                        'llm_calls'     => $supervisorResult->llmCallCount(),
                    ]);

                    return [
                        'ok'            => true,
                        'fact_count'    => $factCount,
                        'cache_hit'     => $cacheHit,
                        'document_id'   => $descriptor->documentId,
                        'doc_type'      => $docType,
                        'has_ambiguity' => $hasAmbig,
                        'indexed_fact_count' => $indexedCount,
                    ];
                } catch (
                    PatientDocumentNotFoundException
                    | PatientDocumentOwnershipException
                    | PatientDocumentUnavailableException
                    | PatientDocumentIdentityMismatchException $e
                ) {
                    // Let ownership/not-found exceptions propagate unchanged so the
                    // AJAX layer can map them to the correct doctor-facing shape.
                    throw $e;
                } catch (\Throwable $e) {
                    // Any other supervisor failure collapses to a generic error so
                    // the PHI in the pipeline (synthesis text, extracted values)
                    // never appears in the error body.
                    $this->logger->error('W2: attach_and_extract supervisor failure', [
                        'pid_hash'  => SourceListService::pidHash($pid),
                        'doc_id'    => $documentId,
                        'doc_type'  => $docType,
                        'exception' => $e,
                    ]);
                    throw new \RuntimeException('Supervisor pipeline failed. Please retry.', 0, $e);
                }
            }

            // Direct path (no supervisor) — backwards-compatible.
            $facts = $this->extractor->extract(
                filePath:   $extractionPath,
                docType:    $docType,
                documentId: $descriptor->documentId,
                pid:        $pid,
            );
            $this->assertPatientIdentityMatch($facts, $expectedPatient);
            $indexedCount = $this->indexApprovedFacts($facts, $pid);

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
                'indexed_fact_count' => $indexedCount,
            ];
        } finally {
            if ($tempPath !== null) {
                @unlink($tempPath);
            }
        }
    }

    private function indexApprovedFacts(ExtractedFacts $facts, int $pid): int
    {
        if ($this->patientFactIndexer === null) {
            return 0;
        }

        try {
            return $this->patientFactIndexer->upsertApprovedFacts($facts, $pid);
        } catch (\Throwable $e) {
            $this->logger->warning('W2: patient fact indexing skipped after approved extraction', [
                'pid_hash'  => SourceListService::pidHash($pid),
                'doc_id'    => $facts->documentId,
                'doc_type'  => $facts->docType,
                'exception' => $e,
            ]);
            return 0;
        }
    }

    /**
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     */
    private function assertPatientIdentityMatch(ExtractedFacts $facts, ?array $expectedPatient): void
    {
        if ($expectedPatient === null) {
            return;
        }

        $patient = $facts->patient();
        $docName = self::normalizedName(self::scalarString($patient['full_name'] ?? null));
        $docDob = substr(self::scalarString($patient['dob'] ?? null), 0, 10);
        $expectedFirst = self::normalizedName(self::scalarString($expectedPatient['fname'] ?? null));
        $expectedLast = self::normalizedName(self::scalarString($expectedPatient['lname'] ?? null));
        $expectedDob = substr(self::scalarString($expectedPatient['DOB'] ?? null), 0, 10);
        if ($expectedFirst === '' || $expectedLast === '' || $expectedDob === '') {
            return;
        }

        $nameMatches = $docName !== ''
            && str_contains(' ' . $docName . ' ', ' ' . $expectedFirst . ' ')
            && str_contains(' ' . $docName . ' ', ' ' . $expectedLast . ' ');
        $dobMatches = $expectedDob !== '' && $docDob !== '' && $docDob === $expectedDob;

        if ($nameMatches && $dobMatches) {
            return;
        }

        $this->logger->warning('W2: document identity mismatch', [
            'expected_name_hash' => SourceListService::filenameHash(trim($expectedFirst . ' ' . $expectedLast)),
            'document_name_hash' => SourceListService::filenameHash($docName),
            'dob_match'          => $dobMatches,
            'doc_type'           => $facts->docType,
            'document_id'        => $facts->documentId,
        ]);

        throw new PatientDocumentIdentityMismatchException(
            'This PDF appears to belong to a different patient. Upload stopped before using it as evidence.'
        );
    }

    private static function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function normalizedName(string $value): string
    {
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
