<?php

/**
 * SourceUploadService — validates Co-Pilot PDF uploads and detects duplicate
 * source files already attached to the same patient chart.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

final class SourceUploadService
{
    public const MAX_UPLOAD_BYTES = 10_485_760;

    /** @var list<string> */
    private const PDF_MIME_TYPES = [
        'application/pdf',
        'application/x-pdf',
        'application/acrobat',
        'application/vnd.pdf',
        'text/pdf',
        'text/x-pdf',
    ];

    public function __construct(private readonly PatientDocumentLocator $locator)
    {
    }

    /**
     * @param array<string, mixed> $file
     * @return array{name: string, type: string, tmp_name: string, size: int, sha256: string}
     */
    public function validatePdfUpload(array $file): array
    {
        $errorRaw = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $error = is_numeric($errorRaw) ? (int) $errorRaw : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_MISSING',
                'Choose a PDF before uploading.'
            );
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_TOO_LARGE',
                'Upload failed: PDF is over the 10 MB limit.',
                413
            );
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_FAILED',
                'Upload failed before the file reached OpenEMR.',
                400,
                true
            );
        }

        $tmpName = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if ($tmpName === '' || !is_file($tmpName) || !is_readable($tmpName)) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_FAILED',
                'Upload failed: temporary file is unavailable.',
                400,
                true
            );
        }

        $sizeRaw = $file['size'] ?? 0;
        $size = is_numeric($sizeRaw) ? (int) $sizeRaw : 0;
        if ($size <= 0) {
            $actualSize = filesize($tmpName);
            $size = is_int($actualSize) ? $actualSize : 0;
        }
        if ($size <= 0) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_EMPTY',
                'Upload failed: the PDF file is empty.'
            );
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_TOO_LARGE',
                'Upload failed: PDF is over the 10 MB limit.',
                413
            );
        }

        $name = $this->safeFilename(is_string($file['name'] ?? null) ? $file['name'] : '');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mimeType = $this->serverMimeType($tmpName);
        if ($extension !== 'pdf' || !in_array($mimeType, self::PDF_MIME_TYPES, true)) {
            throw new SourceUploadValidationException(
                'ERR_INVALID_UPLOAD_TYPE',
                'Upload failed: PDF files only.',
                415
            );
        }

        $hash = hash_file('sha256', $tmpName);
        if ($hash === false) {
            throw new SourceUploadValidationException(
                'ERR_UPLOAD_FAILED',
                'Upload failed: could not read the PDF bytes.',
                400,
                true
            );
        }

        return [
            'name'     => $name,
            'type'     => 'application/pdf',
            'tmp_name' => $tmpName,
            'size'     => $size,
            'sha256'   => $hash,
        ];
    }

    public function findDuplicateDocument(int $pid, string $sha256): ?PatientDocumentDescriptor
    {
        if ($pid <= 0 || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            return null;
        }

        foreach ($this->locator->listDescriptorsForPatient($pid) as $descriptor) {
            if (!$descriptor->fileExistsAndReadable()) {
                continue;
            }
            $existingBytes = $this->locator->readDocumentBytes($descriptor);
            $existingHash = is_string($existingBytes) && $existingBytes !== ''
                ? hash('sha256', $existingBytes)
                : hash_file('sha256', $descriptor->absolutePath);
            if (is_string($existingHash) && hash_equals($sha256, $existingHash)) {
                return $descriptor;
            }
        }

        return null;
    }

    private function safeFilename(string $name): string
    {
        $base = trim(basename($name));
        if ($base === '' || $base === '.' || $base === '..') {
            $base = 'copilot-source.pdf';
        }

        $safe = preg_replace('/[^\w.\- ()]+/', '_', $base);
        if (!is_string($safe) || trim($safe) === '') {
            return 'copilot-source.pdf';
        }

        return $safe;
    }

    private function serverMimeType(string $path): string
    {
        $mimeType = mime_content_type($path);
        return is_string($mimeType) ? strtolower($mimeType) : '';
    }
}
