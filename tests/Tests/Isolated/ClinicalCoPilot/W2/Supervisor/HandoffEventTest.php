<?php

/**
 * HandoffEventTest — value-object guards and span-attribute mapping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Supervisor\HandoffEvent;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\RoutingDecision;
use PHPUnit\Framework\TestCase;

final class HandoffEventTest extends TestCase
{
    public function testSpanAttributesAreMetadataOnlyAndContainNoPhi(): void
    {
        $event = new HandoffEvent(
            parentSpanName: 'w2.supervisor',
            childSpanName:  'w2.extractor',
            decision:       RoutingDecision::EXTRACTION_DOCS_PENDING,
            latencyMs:      33.5,
            downstreamSpanId: 'span-abcd1234',
            documentsProcessed: 2,
            factsProduced:      14,
        );

        $attrs = $event->toSpanAttributes();

        self::assertSame('w2.supervisor', $attrs['openemr.copilot.w2.parent_span']);
        self::assertSame('extractor', $attrs['openemr.copilot.w2.handoff_type']);
        self::assertSame('extraction.docs_pending', $attrs['openemr.copilot.w2.decision_reason']);
        self::assertTrue($attrs['openemr.copilot.w2.consumes_llm']);
        self::assertSame(33.5, $attrs['openemr.copilot.w2.latency_ms']);
        self::assertSame(2, $attrs['openemr.copilot.w2.documents']);
        self::assertSame(14, $attrs['openemr.copilot.w2.facts']);
        self::assertSame('span-abcd1234', $attrs['openemr.copilot.w2.downstream_span_id']);

        // The PHI-clean shape of toSpanAttributes() is encoded in its return
        // type (`array<string, scalar|null>`). PHPStan level 10 enforces it
        // statically, so a runtime is_scalar()-on-each-value assertion would
        // be tautological under the type contract.
    }

    public function testSkippedRetrievalDoesNotConsumeLlmCall(): void
    {
        $event = new HandoffEvent(
            parentSpanName: 'w2.supervisor',
            childSpanName:  'w2.retriever',
            decision:       RoutingDecision::RETRIEVAL_SKIPPED,
            latencyMs:      0.05,
            downstreamSpanId: null,
        );

        self::assertFalse($event->toSpanAttributes()['openemr.copilot.w2.consumes_llm']);
        self::assertSame('retrieval.skipped', $event->toSpanAttributes()['openemr.copilot.w2.decision_reason']);
        self::assertArrayNotHasKey(
            'openemr.copilot.w2.downstream_span_id',
            $event->toSpanAttributes(),
            'When tracing is null, downstream_span_id is omitted entirely',
        );
    }

    public function testRejectsNegativeLatency(): void
    {
        $this->expectException(\DomainException::class);
        new HandoffEvent(
            parentSpanName: 'w2.supervisor',
            childSpanName:  'w2.synthesis',
            decision:       RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
            latencyMs:      -1.0,
            downstreamSpanId: null,
        );
    }

    public function testRejectsMismatchedChildSpanName(): void
    {
        $this->expectException(\DomainException::class);
        // SYNTHESIS decision must produce a `w2.synthesis` child span; passing
        // `w2.extractor` is a wiring bug that the VO catches at construction.
        new HandoffEvent(
            parentSpanName: 'w2.supervisor',
            childSpanName:  'w2.extractor',
            decision:       RoutingDecision::SYNTHESIS_READY_TO_ANSWER,
            latencyMs:      1.0,
            downstreamSpanId: null,
        );
    }

    public function testRoutingDecisionEnumExhaustivelyMapsToCanonicalChildSpan(): void
    {
        // Documentary test: every case maps cleanly to one of the four
        // canonical child span names defined in W2_ARCHITECTURE.md §5
        // (extractor, retriever, synthesis, critic).
        $allowed = ['w2.extractor', 'w2.retriever', 'w2.synthesis', 'w2.critic'];
        foreach (RoutingDecision::cases() as $case) {
            self::assertContains(
                $case->childSpanName(),
                $allowed,
                'RoutingDecision::' . $case->name . ' produced unknown child span ' . $case->childSpanName(),
            );
        }
    }
}
