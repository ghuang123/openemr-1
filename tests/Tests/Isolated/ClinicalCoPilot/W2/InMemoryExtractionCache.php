<?php

/**
 * InMemoryExtractionCache — process-local stand-in for the MySQL ExtractionCache,
 * for use in W2 isolated tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2;

use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCacheInterface;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;

final class InMemoryExtractionCache implements ExtractionCacheInterface
{
    /** @var array<string, array{facts: ExtractedFacts, pid: int}> */
    private array $rows = [];

    private int $hits = 0;
    private int $misses = 0;
    private int $writes = 0;

    public function get(string $pdfHash, string $promptVersion, string $docType): ?ExtractedFacts
    {
        $key = $this->key($pdfHash, $promptVersion, $docType);
        if (!isset($this->rows[$key])) {
            $this->misses++;
            return null;
        }
        $this->hits++;
        return $this->rows[$key]['facts'];
    }

    public function put(ExtractedFacts $facts, int $pid): void
    {
        $key = $this->key($facts->sourceDocHash, $facts->promptVersion, $facts->docType);
        $this->rows[$key] = ['facts' => $facts, 'pid' => $pid];
        $this->writes++;
    }

    public function size(): int
    {
        return count($this->rows);
    }

    public function hits(): int
    {
        return $this->hits;
    }

    public function misses(): int
    {
        return $this->misses;
    }

    public function writes(): int
    {
        return $this->writes;
    }

    private function key(string $hash, string $promptVersion, string $docType): string
    {
        return $hash . '|' . $promptVersion . '|' . $docType;
    }
}
