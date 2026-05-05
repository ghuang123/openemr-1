<?php

/**
 * SourceListService — backs the `?action=list_sources` AJAX endpoint.
 *
 * For each document attached to a patient: hash the bytes (SHA-256), look up
 * the W2 extraction cache, and project the result to a UI-friendly summary
 * row. Documents present in `copilot_extracted_facts` are reported as
 * `status="retrieved"` with `fact_count`; documents not yet extracted are
 * `status="new"`.
 *
 * Doc-type heuristic mirrors the brief: filename matches a lab-keyword
 * regex → `lab_pdf`, otherwise `intake_form`. The frontend uses this to
 * pre-select the `doc_type` parameter for `attach_and_extract`; doctors
 * can override before clicking.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCacheInterface;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use Psr\Log\LoggerInterface;

final class SourceListService
{
    /**
     * Filenames whose lowercase form matches this regex are guessed as labs.
     * Everything else collapses to `intake_form`.
     */
    private const LAB_FILENAME_REGEX =
        '/lab|lipid|cbc|a1c|cmp|hba1c|panel|metabolic|cholesterol|glucose|tsh|cmp/i';

    public function __construct(
        private readonly PatientDocumentLocator $locator,
        private readonly ExtractionCacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Build the response payload for `?action=list_sources`.
     *
     * @return array{
     *     ok: true,
     *     sources: list<array<string, mixed>>,
     *     new_count: int,
     *     retrieved_count: int,
     * }
     */
    public function build(int $pid): array
    {
        $descriptors = $this->locator->listDescriptorsForPatient($pid);

        $sources       = [];
        $newCount       = 0;
        $retrievedCount = 0;

        foreach ($descriptors as $descriptor) {
            $row = $this->describe($descriptor);
            $sources[] = $row;
            if ($row['status'] === 'retrieved') {
                $retrievedCount++;
            } else {
                $newCount++;
            }
        }

        $this->logger->info('W2: list_sources.computed', [
            'pid_hash'        => self::pidHash($pid),
            'new_count'       => $newCount,
            'retrieved_count' => $retrievedCount,
        ]);

        return [
            'ok'              => true,
            'sources'         => $sources,
            'new_count'       => $newCount,
            'retrieved_count' => $retrievedCount,
        ];
    }

    /**
     * Per-pid PHI-safe hash for telemetry. 12 hex chars = 48 bits of entropy,
     * enough to disambiguate live patients in a trace search but too short to
     * reverse via rainbow tables.
     */
    public static function pidHash(int $pid): string
    {
        return substr(hash('sha256', (string) $pid), 0, 12);
    }

    /**
     * Per-filename PHI-safe hash for telemetry. Filenames like
     * `p30-bosco-lipid-panel.pdf` contain surnames — never log raw.
     */
    public static function filenameHash(string $filename): string
    {
        return substr(hash('sha256', $filename), 0, 12);
    }

    /**
     * Best-effort doc-type guess for a filename. The frontend can override
     * before triggering extraction.
     */
    public static function guessDocType(string $filename): string
    {
        if (preg_match(self::LAB_FILENAME_REGEX, $filename) === 1) {
            return ExtractedFacts::DOC_TYPE_LAB_PDF;
        }
        return ExtractedFacts::DOC_TYPE_INTAKE_FORM;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(PatientDocumentDescriptor $descriptor): array
    {
        $docTypeGuess = self::guessDocType($descriptor->filename);

        $base = [
            'document_id'    => $descriptor->documentId,
            'filename'       => $descriptor->filename,
            'doc_type_guess' => $docTypeGuess,
            'uploaded_at'    => $descriptor->uploadedAt,
        ];

        if (!$descriptor->fileExistsAndReadable()) {
            // We can't compute a hash, so cache lookup is impossible.
            // Mark `new` so the doctor sees the doc — but include a flag the
            // frontend can use to disable the Extract button gracefully.
            return $base + [
                'status'    => 'new',
                'available' => false,
            ];
        }

        $hash = $this->safeHashFile($descriptor->absolutePath);
        if ($hash === null) {
            return $base + [
                'status'    => 'new',
                'available' => false,
            ];
        }

        $cached = $this->cacheLookup($hash, $docTypeGuess);
        if ($cached !== null) {
            return $base + [
                'status'      => 'retrieved',
                'fact_count'  => $cached->factCount,
                'extracted_at' => $cached->extractedAt->format(\DateTimeInterface::ATOM),
                'available'   => true,
            ];
        }

        // Cache miss for the guessed type — try the other type as a fallback,
        // because a doctor may have already extracted this PDF as an intake
        // form even though the filename now matches the lab regex (or v.v.).
        $alternate = $docTypeGuess === ExtractedFacts::DOC_TYPE_LAB_PDF
            ? ExtractedFacts::DOC_TYPE_INTAKE_FORM
            : ExtractedFacts::DOC_TYPE_LAB_PDF;
        $cachedAlternate = $this->cacheLookup($hash, $alternate);
        if ($cachedAlternate !== null) {
            // Right-side wins on key conflict via array_merge, so the
            // alternate doc_type_guess overrides $base's original guess.
            return array_merge($base, [
                'doc_type_guess' => $alternate,
                'status'         => 'retrieved',
                'fact_count'     => $cachedAlternate->factCount,
                'extracted_at'   => $cachedAlternate->extractedAt->format(\DateTimeInterface::ATOM),
                'available'      => true,
            ]);
        }

        return $base + [
            'status'    => 'new',
            'available' => true,
        ];
    }

    private function cacheLookup(string $hash, string $docType): ?ExtractedFacts
    {
        // QueryUtils throws RuntimeException subclasses (SqlQueryException,
        // SqlConnectFailedException) on DB-side failures; that's the intended
        // recoverable surface here.
        try {
            return $this->cache->get($hash, IntakeExtractor::PROMPT_VERSION, $docType);
        } catch (\RuntimeException $e) {
            $this->logger->warning('W2: list_sources cache lookup failed', [
                'exception' => $e,
                'doc_type'  => $docType,
            ]);
            return null;
        }
    }

    private function safeHashFile(string $absolutePath): ?string
    {
        // hash_file uses a fixed algorithm here ('sha256'), so ValueError
        // (a \Error subclass — must propagate) cannot fire. Disk-side I/O
        // failures surface as RuntimeException, which is the bounded recovery
        // point we want to log + degrade from. Anything else is a bug.
        try {
            $hash = hash_file('sha256', $absolutePath);
        } catch (\RuntimeException $e) {
            $this->logger->warning('W2: list_sources hash_file threw', [
                'exception' => $e,
            ]);
            return null;
        }
        return $hash === false ? null : $hash;
    }
}
