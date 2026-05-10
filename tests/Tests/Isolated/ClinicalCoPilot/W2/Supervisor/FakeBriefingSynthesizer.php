<?php

/**
 * FakeBriefingSynthesizer — deterministic stand-in for the W1 synthesis
 * port. Records the inputs the supervisor handed off so tests can assert
 * the retrieval-result wiring crosses the boundary intact.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\BriefingSynthesizerInterface;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;

final class FakeBriefingSynthesizer implements BriefingSynthesizerInterface
{
    private int $callCount = 0;

    private ?int $observedPid = null;

    private ?string $observedQuestion = null;

    /** @var list<ExtractedFacts> */
    private array $observedExtractedFacts = [];

    private ?EvidenceRetrievalBatch $observedRetrieval = null;

    public function __construct(
        private string $briefingText = 'Pre-visit briefing for patient (synthetic test output).',
        private string $modelId = 'fake-sonnet-4-6',
    ) {
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    public function observedPid(): ?int
    {
        return $this->observedPid;
    }

    public function observedQuestion(): ?string
    {
        return $this->observedQuestion;
    }

    /**
     * @return list<ExtractedFacts>
     */
    public function observedExtractedFacts(): array
    {
        return $this->observedExtractedFacts;
    }

    public function observedRetrieval(): ?EvidenceRetrievalBatch
    {
        return $this->observedRetrieval;
    }

    #[\Override]
    public function synthesize(
        int $pid,
        ?string $doctorQuestion,
        array $extractedFacts,
        ?EvidenceRetrievalBatch $retrieval,
        ?VerifiedBundle $verifiedBundle = null,
        ?string $questionType = null,
        ?int $currentDocumentId = null,
    ): SynthesisResult {
        $this->callCount++;
        $this->observedPid            = $pid;
        $this->observedQuestion       = $doctorQuestion;
        $this->observedExtractedFacts = $extractedFacts;
        $this->observedRetrieval      = $retrieval;

        return new SynthesisResult(
            briefingText: $this->briefingText,
            modelId:      $this->modelId,
            latencyMs:    142.5,
            inputTokens:  3000,
            outputTokens: 500,
            costUsd:      0.0165,
            usedFallback: false,
        );
    }
}
