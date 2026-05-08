<?php

/**
 * FakePatientDocumentLocator — in-memory subclass for V8b isolated tests.
 *
 * Production callers go through {@see PatientDocumentLocator::loadDescriptor()}
 * which loads via the legacy `Document` class (DB-backed). Tests instead
 * register a fixed map of descriptor → document_id and short-circuit the
 * load with a fixture file on disk.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentDescriptor;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentLocator;

final class FakePatientDocumentLocator extends PatientDocumentLocator
{
    /** @var array<int, PatientDocumentDescriptor> */
    private array $byId = [];

    /** @var array<int, list<int>> */
    private array $idsByPid = [];

    /** @var array<int, string> */
    private array $bytesById = [];

    public function register(PatientDocumentDescriptor $descriptor): void
    {
        $this->byId[$descriptor->documentId] = $descriptor;
        $bucket = $this->idsByPid[$descriptor->foreignId] ?? [];
        $bucket[] = $descriptor->documentId;
        $this->idsByPid[$descriptor->foreignId] = $bucket;
    }

    public function setDocumentBytes(int $documentId, string $bytes): void
    {
        $this->bytesById[$documentId] = $bytes;
    }

    public function loadDescriptor(int $documentId): ?PatientDocumentDescriptor
    {
        return $this->byId[$documentId] ?? null;
    }

    public function readDocumentBytes(PatientDocumentDescriptor $descriptor): ?string
    {
        if (array_key_exists($descriptor->documentId, $this->bytesById)) {
            return $this->bytesById[$descriptor->documentId];
        }
        if ($descriptor->fileExistsAndReadable()) {
            $bytes = file_get_contents($descriptor->absolutePath);
            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        }
        return null;
    }

    /**
     * @return list<int>
     */
    protected function listDescriptorIds(int $pid): array
    {
        $ids = $this->idsByPid[$pid] ?? [];
        // Newest first to match production semantics. array_reverse on a list
        // already returns a list, no need to re-key.
        return array_reverse($ids);
    }
}
