<?php

/**
 * SupervisorRunResult — result envelope returned by CoPilotW2Supervisor::run().
 *
 * Holds the synthesised briefing plus enough provenance for callers to
 * build the final HTTP response (or for tests to assert the routing path):
 *  - the ordered handoff trail (used by the eval harness and tests),
 *  - the freshly-extracted facts (used by FHIR persistence),
 *  - the retrieval result (when retrieval ran).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;

final readonly class SupervisorRunResult
{
    /**
     * @param SynthesisResult       $synthesis      Final briefing (always present).
     * @param list<ExtractedFacts>  $extractedFacts Facts produced by the extractor
     *                                              handoff this turn (or pulled
     *                                              from D14 cache).
     * @param ?EvidenceRetrievalBatch      $retrieval      Retrieval handoff output, or
     *                                              null when retrieval was skipped.
     * @param list<HandoffEvent>    $handoffs       Ordered list of handoff events
     *                                              the supervisor recorded; the
     *                                              eval harness compares this
     *                                              against expected paths in
     *                                              the regression test.
     */
    public function __construct(
        public SynthesisResult $synthesis,
        public array $extractedFacts,
        public ?EvidenceRetrievalBatch $retrieval,
        public array $handoffs,
    ) {
        if ($handoffs === []) {
            throw new \DomainException('SupervisorRunResult: handoffs must include at least the synthesis event');
        }
        // No runtime instanceof check on handoffs[]: the list<HandoffEvent>
        // PHPDoc shape is verified by PHPStan, and PHP type coercion would
        // TypeError before reaching this constructor body.
    }

    /**
     * Returns the count of handoffs that involved an actual LLM call.
     * This is the figure the iteration-cap (D16) test asserts against.
     */
    public function llmCallCount(): int
    {
        $count = 0;
        foreach ($this->handoffs as $h) {
            if ($h->decision->consumesLlmCall()) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Returns the routing decisions in the order they were dispatched.
     *
     * @return list<RoutingDecision>
     */
    public function decisionPath(): array
    {
        $out = [];
        foreach ($this->handoffs as $h) {
            $out[] = $h->decision;
        }
        return $out;
    }
}
