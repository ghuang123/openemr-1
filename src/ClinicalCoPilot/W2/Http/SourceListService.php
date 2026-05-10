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
use OpenEMR\ClinicalCoPilot\W2\Safety\PatientIdentityGuard;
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
     *     mismatch_count: int,
     * }
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     */
    public function build(int $pid, ?array $expectedPatient = null): array
    {
        $descriptors = $this->locator->listDescriptorsForPatient($pid);

        $sources       = [];
        $newCount       = 0;
        $retrievedCount = 0;
        $mismatchCount  = 0;

        foreach ($descriptors as $descriptor) {
            $row = $this->describe($descriptor, $expectedPatient);
            $sources[] = $row;
            if ($row['status'] === 'retrieved') {
                $retrievedCount++;
            } elseif ($row['status'] === 'patient_mismatch') {
                $mismatchCount++;
            } else {
                $newCount++;
            }
        }

        $this->logger->info('W2: list_sources.computed', [
            'pid_hash'        => self::pidHash($pid),
            'new_count'       => $newCount,
            'retrieved_count' => $retrievedCount,
            'mismatch_count'  => $mismatchCount,
        ]);

        return [
            'ok'              => true,
            'sources'         => $sources,
            'new_count'       => $newCount,
            'retrieved_count' => $retrievedCount,
            'mismatch_count'  => $mismatchCount,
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

    public static function displayMimeType(PatientDocumentDescriptor $descriptor): string
    {
        $mimeType = strtolower(trim($descriptor->mimetype));
        if ($mimeType !== '') {
            return $mimeType;
        }

        return match (strtolower(pathinfo($descriptor->filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            default => 'application/octet-stream',
        };
    }

    public static function previewTypeForDescriptor(PatientDocumentDescriptor $descriptor): string
    {
        return self::previewTypeForMimeType(self::displayMimeType($descriptor));
    }

    public static function previewTypeForMimeType(string $mimeType): string
    {
        $normalized = strtolower(trim($mimeType));
        if ($normalized === 'application/pdf') {
            return 'pdf';
        }
        if ($normalized === 'image/png' || $normalized === 'image/jpeg') {
            return 'image';
        }
        return 'unsupported';
    }

    /**
     * @return array<string, mixed>
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     */
    private function describe(PatientDocumentDescriptor $descriptor, ?array $expectedPatient): array
    {
        $docTypeGuess = self::guessDocType($descriptor->filename);

        $base = [
            'document_id'    => $descriptor->documentId,
            'filename'       => $descriptor->filename,
            'doc_type_guess' => $docTypeGuess,
            'mimetype'       => self::displayMimeType($descriptor),
            'preview_type'   => self::previewTypeForDescriptor($descriptor),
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

        $hash = $this->safeHashDescriptor($descriptor);
        if ($hash === null) {
            return $base + [
                'status'    => 'new',
                'available' => false,
            ];
        }

        $cached = $this->cacheLookup($hash, $docTypeGuess);
        if ($cached !== null) {
            if (!PatientIdentityGuard::extractedFactsMatch($cached, $expectedPatient)) {
                $this->logger->warning('W2: list_sources hid patient-mismatched cached source', [
                    'doc_id'        => $descriptor->documentId,
                    'doc_type'      => $docTypeGuess,
                    'filename_hash' => self::filenameHash($descriptor->filename),
                ]);
                return $base + [
                    'status'     => 'patient_mismatch',
                    'available'  => false,
                    'error_code' => 'ERR_DOCUMENT_PATIENT_MISMATCH',
                ];
            }
            return $base + [
                'status'       => 'retrieved',
                'fact_count'   => $cached->factCount,
                'facts'        => self::flattenPayloadToFacts(
                    $cached->payload,
                    $docTypeGuess,
                    (string) $descriptor->documentId,
                ),
                'extracted_at' => $cached->extractedAt->format(\DateTimeInterface::ATOM),
                'available'    => true,
            ];
        }

        // Cache miss for the guessed type — try the other type as a fallback,
        // because a doctor may have already extracted this source as an intake
        // form even though the filename now matches the lab regex (or v.v.).
        $alternate = $docTypeGuess === ExtractedFacts::DOC_TYPE_LAB_PDF
            ? ExtractedFacts::DOC_TYPE_INTAKE_FORM
            : ExtractedFacts::DOC_TYPE_LAB_PDF;
        $cachedAlternate = $this->cacheLookup($hash, $alternate);
        if ($cachedAlternate !== null) {
            if (!PatientIdentityGuard::extractedFactsMatch($cachedAlternate, $expectedPatient)) {
                $this->logger->warning('W2: list_sources hid patient-mismatched cached source', [
                    'doc_id'        => $descriptor->documentId,
                    'doc_type'      => $alternate,
                    'filename_hash' => self::filenameHash($descriptor->filename),
                ]);
                return $base + [
                    'doc_type_guess' => $alternate,
                    'status'         => 'patient_mismatch',
                    'available'      => false,
                    'error_code'     => 'ERR_DOCUMENT_PATIENT_MISMATCH',
                ];
            }
            // Right-side wins on key conflict via array_merge, so the
            // alternate doc_type_guess overrides $base's original guess.
            return array_merge($base, [
                'doc_type_guess' => $alternate,
                'status'         => 'retrieved',
                'fact_count'     => $cachedAlternate->factCount,
                'facts'          => self::flattenPayloadToFacts(
                    $cachedAlternate->payload,
                    $alternate,
                    (string) $descriptor->documentId,
                ),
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

    private function safeHashDescriptor(PatientDocumentDescriptor $descriptor): ?string
    {
        $bytes = $this->locator->readDocumentBytes($descriptor);
        if (is_string($bytes) && $bytes !== '') {
            return hash('sha256', $bytes);
        }
        return $this->safeHashFile($descriptor->absolutePath);
    }

    /**
     * Flatten a schema-validated extraction payload into a uniform facts list
     * for the V9 chips renderer. Each fact has the shape consumed by
     * copilot-sources.js _buildChip(): {test_name, value, unit, abnormal_flag, citation}.
     *
     * lab_pdf  → tests[]
     * intake_form → active_problems[] + current_medications[] + allergies[]
     *
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private static function flattenPayloadToFacts(array $payload, string $docType, string $documentIdStr): array
    {
        $facts = [];

        if ($docType === ExtractedFacts::DOC_TYPE_LAB_PDF) {
            $tests = is_array($payload['tests'] ?? null) ? $payload['tests'] : [];
            foreach ($tests as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $facts[] = [
                    'test_name'     => (string) ($t['test_name'] ?? ''),
                    'value'         => $t['value'] ?? '',
                    'unit'          => (string) ($t['unit'] ?? ''),
                    'abnormal_flag' => (string) ($t['abnormal_flag'] ?? 'N'),
                    'citation'      => self::normalizeCitation($t['citation'] ?? null, $docType, $documentIdStr),
                ];
            }
            return $facts;
        }

        if ($docType === ExtractedFacts::DOC_TYPE_INTAKE_FORM) {
            $problems = is_array($payload['active_problems'] ?? null) ? $payload['active_problems'] : [];
            foreach ($problems as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $facts[] = [
                    'test_name'     => (string) ($p['condition'] ?? 'Problem'),
                    'value'         => (string) ($p['status'] ?? ''),
                    'unit'          => '',
                    'abnormal_flag' => 'N',
                    'citation'      => self::normalizeCitation($p['citation'] ?? null, $docType, $documentIdStr),
                ];
            }
            $meds = is_array($payload['current_medications'] ?? null) ? $payload['current_medications'] : [];
            foreach ($meds as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $dose = trim((string) ($m['dose'] ?? '') . ' ' . (string) ($m['route_frequency'] ?? ''));
                $facts[] = [
                    'test_name'     => (string) ($m['name'] ?? 'Med'),
                    'value'         => $dose,
                    'unit'          => '',
                    'abnormal_flag' => 'N',
                    'citation'      => self::normalizeCitation($m['citation'] ?? null, $docType, $documentIdStr),
                ];
            }
            $allergies = is_array($payload['allergies'] ?? null) ? $payload['allergies'] : [];
            foreach ($allergies as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $facts[] = [
                    'test_name'     => (string) ($a['substance'] ?? 'Allergy'),
                    'value'         => (string) ($a['reaction'] ?? ''),
                    'unit'          => (string) ($a['severity'] ?? ''),
                    'abnormal_flag' => 'A',
                    'citation'      => self::normalizeCitation($a['citation'] ?? null, $docType, $documentIdStr),
                ];
            }
            return $facts;
        }

        return $facts;
    }

    /**
     * Normalize the citation block used by pdf-citation-modal.js. Missing
     * fields collapse to empty strings; source_type defaults to the source's
     * doc_type while document_id is always the canonical OpenEMR document row.
     *
     * @param mixed $raw
     * @return array<string, string>
     */
    private static function normalizeCitation($raw, string $docType, string $documentIdStr): array
    {
        $c = is_array($raw) ? $raw : [];
        return [
            'source_type'        => (string) ($c['source_type'] ?? $docType),
            'source_id'          => (string) ($c['source_id'] ?? $documentIdStr),
            'document_id'        => $documentIdStr,
            'page_or_section'    => (string) ($c['page_or_section'] ?? ($c['page'] ?? '')),
            'field_or_chunk_id'  => (string) ($c['field_or_chunk_id'] ?? ($c['field'] ?? '')),
            'quote_or_value'     => (string) ($c['quote_or_value'] ?? ($c['quote'] ?? '')),
        ];
    }
}
