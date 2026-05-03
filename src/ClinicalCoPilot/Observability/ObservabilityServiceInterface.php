<?php

/**
 * ObservabilityServiceInterface — small tracing contract for Clinical Co-Pilot.
 *
 * Keeps the co-pilot orchestration decoupled from a specific telemetry backend
 * while still allowing nested spans, trace correlation, and metadata updates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

interface ObservabilityServiceInterface
{
    /**
     * Returns true when tracing is active and spans should be emitted.
     */
    public function isEnabled(): bool;

    /**
     * Runs the callback inside a span, recording failures without changing the
     * callback's control flow.
     *
     * @param array<string, mixed> $attributes
     * @param callable(): mixed    $callback
     * @return mixed
     */
    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed;

    /**
     * Adds an event to the current active span when tracing is enabled.
     *
     * @param array<string, mixed> $attributes
     */
    public function addEvent(string $eventName, array $attributes = []): void;

    /**
     * Updates attributes on the current active span when tracing is enabled.
     *
     * @param array<string, mixed> $attributes
     */
    public function setCurrentSpanAttributes(array $attributes): void;

    /**
     * Returns the current active trace ID if one exists.
     */
    public function currentTraceId(): ?string;

    /**
     * Emits a native Langfuse score linked to a trace when available.
     *
     * @param float|int|string $value
     * @param ?string $discriminator When multiple scores share the same
     *                               (traceId, name) pair (e.g. one outcome
     *                               score per proposal in a visit), passing
     *                               a unique discriminator (e.g. proposal_id)
     *                               keeps each score row independent in
     *                               Langfuse via the W1 idempotency hash.
     */
    public function emitTraceScore(
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $traceId = null,
        ?string $discriminator = null,
    ): void;
}
