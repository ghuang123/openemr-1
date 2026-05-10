<?php

/**
 * FakeIntakeExtractor — deterministic stand-in for IntakeExtractorPort.
 *
 * Returns a pre-baked ExtractedFacts for each call, in order. Tracks the
 * call count so tests can assert that the supervisor invoked the worker
 * exactly the expected number of times.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\IntakeExtractorPort;

final class FakeIntakeExtractor implements IntakeExtractorPort
{
    /** @var list<ExtractedFacts> */
    private array $queue;

    private int $callCount = 0;

    /**
     * @param list<ExtractedFacts> $queue
     */
    public function __construct(array $queue = [])
    {
        $this->queue = $queue;
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    #[\Override]
    public function extract(
        string $filePath,
        string $docType,
        int $documentId,
        int $pid,
        ?array $expectedPatient = null,
    ): ExtractedFacts {
        $this->callCount++;

        if ($this->queue === []) {
            throw new CoPilotException(
                'FakeIntakeExtractor: queue exhausted; configure more results in the test'
            );
        }
        $next = array_shift($this->queue);
        return $next;
    }
}
