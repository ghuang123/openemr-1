<?php

/**
 * NullObservabilityService — no-op implementation used when Langfuse/OTel is
 * not configured.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

final class NullObservabilityService implements ObservabilityServiceInterface
{
    #[\Override]
    public function isEnabled(): bool
    {
        return false;
    }

    #[\Override]
    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed {
        return $callback();
    }

    #[\Override]
    public function addEvent(string $eventName, array $attributes = []): void
    {
    }

    #[\Override]
    public function setCurrentSpanAttributes(array $attributes): void
    {
    }

    #[\Override]
    public function currentTraceId(): ?string
    {
        return null;
    }

    #[\Override]
    public function emitTraceScore(
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $traceId = null,
        ?string $discriminator = null,
    ): void {
    }

    #[\Override]
    public function emitGeneration(
        string $name,
        string $model,
        int $inputTokens,
        int $outputTokens,
        float $latencyMs,
        float $costUsd,
    ): void {
    }
}
