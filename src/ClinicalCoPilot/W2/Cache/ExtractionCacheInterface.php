<?php

/**
 * ExtractionCacheInterface — D14 cache contract for the W2 extractor.
 *
 * Lets isolated unit tests swap an in-memory implementation for the
 * MySQL-backed {@see ExtractionCache} without booting QueryUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Cache;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

interface ExtractionCacheInterface
{
    public function get(string $pdfHash, string $promptVersion, string $docType): ?ExtractedFacts;

    public function put(ExtractedFacts $facts, int $pid): void;
}
