<?php

/**
 * Test observability double for in-visit insight generation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;

final class RecordingInsightObservabilityService implements ObservabilityServiceInterface
{
    /** @var list<array<string, mixed>> */
    public array $generations = [];

    #[\Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[\Override]
    public function trace(string $spanName, callable $callback, array $attributes = [], int $spanKind = 0): mixed
    {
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
    public function currentTraceId(): string
    {
        return 'trace-id';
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
        $this->generations[] = [
            'name' => $name,
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'latency_ms' => $latencyMs,
            'cost_usd' => $costUsd,
        ];
    }
}
