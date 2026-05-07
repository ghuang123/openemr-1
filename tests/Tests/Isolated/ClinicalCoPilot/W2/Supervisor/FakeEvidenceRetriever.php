<?php

/**
 * FakeEvidenceRetriever — deterministic stand-in for EvidenceRetrieverPort.
 *
 * Created here (rather than copied from V8f) because V8f's BM25/Haiku
 * implementation has not landed yet. The supervisor's contract with the
 * retriever is a single method; this fake satisfies it. When V8f ships
 * its real retriever, the supervisor's tests can either keep using this
 * fake (recommended for speed) or import V8f's own fake at integration time.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrieverPort;

final class FakeEvidenceRetriever implements EvidenceRetrieverPort
{
    private int $callCount = 0;

    /** @var list<string> */
    private array $observedQueries = [];

    /** @var list<int|null> */
    private array $observedPids = [];

    /**
     * @param list<array<string, mixed>> $chunks
     */
    public function __construct(
        private array $chunks = [],
        private string $modelId = 'fake-haiku-4-5',
        private float $latencyMs = 17.5,
        private int $inputTokens = 800,
        private int $outputTokens = 60,
        private float $costUsd = 0.0008,
    ) {
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    /**
     * @return list<string>
     */
    public function observedQueries(): array
    {
        return $this->observedQueries;
    }

    /**
     * @return list<int|null>
     */
    public function observedPids(): array
    {
        return $this->observedPids;
    }

    #[\Override]
    public function retrieve(
        string $query,
        array $extractedFacts,
        int $topK = 3,
        ?int $pid = null,
    ): EvidenceRetrievalBatch {
        $this->callCount++;
        $this->observedQueries[] = $query;
        $this->observedPids[] = $pid;

        // Truncate to topK so tests can verify the supervisor's pass-through.
        $sliced = array_slice($this->chunks, 0, $topK);
        return new EvidenceRetrievalBatch(
            chunks:       $sliced,
            modelId:      $this->modelId,
            latencyMs:    $this->latencyMs,
            inputTokens:  $this->inputTokens,
            outputTokens: $this->outputTokens,
            costUsd:      $this->costUsd,
        );
    }
}
