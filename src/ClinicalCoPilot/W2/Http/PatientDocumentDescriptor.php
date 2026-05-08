<?php

/**
 * PatientDocumentDescriptor — DTO returned by {@see PatientDocumentLocator}.
 *
 * Holds the minimum fields the W2 AJAX endpoints need: the OpenEMR
 * `documents.id`, owning `foreign_id` (pid), original filename, an absolute
 * filesystem path (may be empty for CouchDB-backed uploads), and the
 * upload timestamp.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Http;

final readonly class PatientDocumentDescriptor
{
    public function __construct(
        public int $documentId,
        public int $foreignId,
        public string $filename,
        public string $absolutePath,
        public string $uploadedAt,
        public string $mimetype = '',
        public bool $encrypted = false,
    ) {
    }

    public function fileExistsAndReadable(): bool
    {
        return $this->absolutePath !== ''
            && is_file($this->absolutePath)
            && is_readable($this->absolutePath);
    }
}
