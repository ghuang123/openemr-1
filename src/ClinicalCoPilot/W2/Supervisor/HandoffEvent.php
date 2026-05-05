<?php

/**
 * HandoffEvent — typed record of a supervisor → worker dispatch.
 *
 * Every handoff is a Langfuse child span; this DTO is the in-process value
 * that becomes the span's attribute set. **Metadata only — no PHI.** The
 * shape is fixed deliberately: doc counts, decision reasons, and timing
 * survive in trace storage; the actual extracted values, lab results, and
 * doctor questions never enter span attributes.
 *
 * Constructed by the supervisor at handoff time; consumed by the
 * ObservabilityServiceInterface span emitter and by tests asserting the
 * graph topology (parent `w2.supervisor` → children `w2.{worker}`).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

final readonly class HandoffEvent
{
    /**
     * @param string           $parentSpanName     Always `w2.supervisor` in the V8e implementation.
     *                                             Held explicitly so the value object self-asserts the
     *                                             contract; nothing else has to remember it.
     * @param string           $childSpanName      `w2.extractor` | `w2.retriever` | `w2.synthesis`.
     * @param RoutingDecision  $decision           The closed-enum reason for this handoff.
     * @param float            $latencyMs          Wall-clock duration of the worker invocation, ≥ 0.
     * @param ?string          $downstreamSpanId   The OTel/Langfuse span ID of the child span when
     *                                             tracing is active; null when the observability
     *                                             service is the null implementation.
     * @param int              $documentsProcessed Counter exposed for the `extractor` handoff
     *                                             (number of new docs handed off this turn).
     *                                             Defaults to 0; non-extractor handoffs leave it 0.
     * @param int              $factsProduced      Cumulative count of facts produced by the worker
     *                                             (extractor: extracted facts; retriever: top-K
     *                                             chunks; synthesis: 1 if a briefing was returned).
     */
    public function __construct(
        public string $parentSpanName,
        public string $childSpanName,
        public RoutingDecision $decision,
        public float $latencyMs,
        public ?string $downstreamSpanId,
        public int $documentsProcessed = 0,
        public int $factsProduced = 0,
    ) {
        if ($parentSpanName === '') {
            throw new \DomainException('HandoffEvent: parentSpanName must not be empty');
        }
        if ($childSpanName === '') {
            throw new \DomainException('HandoffEvent: childSpanName must not be empty');
        }
        if ($latencyMs < 0.0) {
            throw new \DomainException('HandoffEvent: latencyMs must be non-negative');
        }
        if ($documentsProcessed < 0) {
            throw new \DomainException('HandoffEvent: documentsProcessed must be non-negative');
        }
        if ($factsProduced < 0) {
            throw new \DomainException('HandoffEvent: factsProduced must be non-negative');
        }
        if ($childSpanName !== $decision->childSpanName()) {
            throw new \DomainException(
                'HandoffEvent: childSpanName ' . $childSpanName
                . ' does not match decision target ' . $decision->childSpanName()
            );
        }
    }

    /**
     * Renders the handoff into the PHI-clean attribute map that becomes the
     * Langfuse child-span body. The supervisor passes this directly to
     * ObservabilityServiceInterface::trace() as the `$attributes` arg.
     *
     * @return array<string, scalar|null>
     */
    public function toSpanAttributes(): array
    {
        $attrs = [
            'openemr.copilot.w2.parent_span'     => $this->parentSpanName,
            'openemr.copilot.w2.handoff_type'    => $this->decision->targetWorker(),
            'openemr.copilot.w2.decision_reason' => $this->decision->value,
            'openemr.copilot.w2.consumes_llm'    => $this->decision->consumesLlmCall(),
            'openemr.copilot.w2.latency_ms'      => $this->latencyMs,
            'openemr.copilot.w2.documents'       => $this->documentsProcessed,
            'openemr.copilot.w2.facts'           => $this->factsProduced,
        ];
        if ($this->downstreamSpanId !== null) {
            $attrs['openemr.copilot.w2.downstream_span_id'] = $this->downstreamSpanId;
        }
        return $attrs;
    }
}
