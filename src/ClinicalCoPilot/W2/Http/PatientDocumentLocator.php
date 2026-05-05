<?php

/**
 * PatientDocumentLocator — encapsulates OpenEMR `Document` table lookup and
 * absolute-path resolution for the W2 AJAX endpoints.
 *
 * The class is intentionally non-final so isolated tests can subclass it and
 * override `loadDescriptor()` / the `listDescriptorIds()` seam without booting
 * a database. Production callers use the default implementation, which goes
 * through the legacy `Document` class (so we inherit OpenEMR's storage
 * conventions and path-depth logic).
 *
 * Ownership semantics:
 *   - `loadDescriptorForExtraction()` enforces that the requested pid matches
 *     `Document::foreign_id`. Mismatches throw `PatientDocumentOwnershipException`
 *     rather than returning data — the caller maps that to HTTP 403 with a
 *     generic body (no specifics in the response).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

use Document;
use OpenEMR\Common\Database\QueryUtils;

class PatientDocumentLocator
{
    /**
     * Load and ownership-check a single document for an extraction call.
     *
     * @throws PatientDocumentNotFoundException if no document row matches `$documentId`.
     * @throws PatientDocumentOwnershipException if the document's foreign_id does
     *         not match the requested pid OR the underlying file is missing /
     *         unreadable. Both conditions collapse to a single exception type
     *         so the caller cannot distinguish them in the response — that's
     *         deliberate (defence-in-depth, no enumeration via error message).
     */
    public function loadDescriptorForExtraction(int $documentId, int $pid): PatientDocumentDescriptor
    {
        $descriptor = $this->loadDescriptor($documentId);
        if ($descriptor === null) {
            throw new PatientDocumentNotFoundException();
        }
        if ($descriptor->foreignId !== $pid) {
            throw new PatientDocumentOwnershipException();
        }
        if (!$descriptor->fileExistsAndReadable()) {
            throw new PatientDocumentOwnershipException();
        }
        return $descriptor;
    }

    /**
     * Returns the per-pid document descriptors used by `list_sources`.
     *
     * @return list<PatientDocumentDescriptor>
     */
    public function listDescriptorsForPatient(int $pid): array
    {
        if ($pid <= 0) {
            return [];
        }

        $ids = $this->listDescriptorIds($pid);
        $out = [];
        foreach ($ids as $id) {
            $descriptor = $this->loadDescriptor($id);
            if ($descriptor !== null && $descriptor->foreignId === $pid) {
                $out[] = $descriptor;
            }
        }
        return $out;
    }

    /**
     * Hydrates a single document by id and projects it to a descriptor.
     *
     * Public so subclasses (test fakes) can override without re-implementing
     * `loadDescriptorForExtraction()` / `listDescriptorsForPatient()`.
     */
    public function loadDescriptor(int $documentId): ?PatientDocumentDescriptor
    {
        if ($documentId <= 0) {
            return null;
        }

        // Narrow the catch to RuntimeException — the only failure modes that
        // belong here are SQL/IO errors during `Document::populate()`. Errors
        // (TypeError, AssertionError) must propagate.
        try {
            $document = new Document($documentId);
        } catch (\RuntimeException) {
            return null;
        }

        $loadedIdRaw = $document->get_id();
        $loadedId = is_numeric($loadedIdRaw) ? (int) $loadedIdRaw : 0;
        if ($loadedId !== $documentId) {
            return null;
        }

        $foreignIdRaw = $document->get_foreign_id();
        $foreignId = is_numeric($foreignIdRaw) ? (int) $foreignIdRaw : 0;

        /** @var mixed $filenameRaw */
        $filenameRaw = $document->get_url_file();
        $filename    = is_string($filenameRaw) ? $filenameRaw : '';

        /** @var mixed $uploadedRaw */
        $uploadedRaw = $document->get_date();
        $uploaded    = is_string($uploadedRaw) ? $uploadedRaw : '';

        $absolutePath = $this->resolveAbsolutePath($document);

        return new PatientDocumentDescriptor(
            documentId:   $documentId,
            foreignId:    $foreignId,
            filename:     $filename,
            absolutePath: $absolutePath,
            uploadedAt:   $uploaded,
        );
    }

    /**
     * Returns the document IDs for a pid, ordered newest-first. Test seam.
     *
     * @return list<int>
     */
    protected function listDescriptorIds(int $pid): array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT id FROM documents'
                . ' WHERE foreign_id = ? AND (deleted IS NULL OR deleted = 0)'
                . ' ORDER BY date DESC, id DESC',
                [$pid],
                noLog: true,
            );
        } catch (\RuntimeException) {
            // Treat read failure as "no sources" — UI degrades to the empty
            // state rather than 500ing the panel.
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $rawId = $row['id'] ?? null;
            if (is_numeric($rawId)) {
                $ids[] = (int) $rawId;
            }
        }
        return $ids;
    }

    /**
     * Resolves the on-disk absolute path for a hydrated Document. Returns ''
     * when the document is CouchDB-backed or the path cannot be reflected.
     */
    private function resolveAbsolutePath(Document $document): string
    {
        // get_filesystem_filepath() is `protected` on Document; we use
        // Reflection to invoke it without modifying the legacy class.
        // V8b is forbidden from touching anything outside its file boundaries,
        // and Document.class.php is not in our list.
        //
        // ReflectionMethod throws ReflectionException on missing method;
        // invoke() rethrows whatever the underlying method throws (e.g. a
        // CouchDB I/O RuntimeException). Both are recoverable for our
        // "describe a doc for the UI" use case — fall through to ''.
        try {
            $method = new \ReflectionMethod(Document::class, 'get_filesystem_filepath');
            $method->setAccessible(true);
            /** @var mixed $resolved */
            $resolved = $method->invoke($document);
        } catch (\ReflectionException | \RuntimeException) {
            $resolved = null;
        }

        if (is_string($resolved) && $resolved !== '') {
            return $resolved;
        }
        return '';
    }
}
