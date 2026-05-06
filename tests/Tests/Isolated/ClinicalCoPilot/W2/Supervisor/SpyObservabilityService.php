<?php

/**
 * SpyObservabilityService — records spans, parent-child relationships, and
 * attribute updates so handoff-logging tests can assert the supervisor
 * built the graph correctly.
 *
 * Structurally mirrors a real OTel/Langfuse span tree: a stack tracks
 * the active parent; each `trace()` call pushes a Span node, executes the
 * callback, and pops. setCurrentSpanAttributes() merges into the active
 * span's attribute map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;

/**
 * @phpstan-type SpyGenerationRecord array{
 *     name: string,
 *     model: string,
 *     inputTokens: int,
 *     outputTokens: int,
 *     latencyMs: float,
 *     costUsd: float,
 *     parentName: ?string
 * }
 */
final class SpyObservabilityService implements ObservabilityServiceInterface
{
    /** @var list<SpyObservedSpan> */
    private array $spans = [];

    /** @var list<int> Indexes into $spans pointing at currently-open spans. */
    private array $stack = [];

    private int $nextId = 1;

    /** @var list<SpyGenerationRecord> */
    private array $generations = [];

    #[\Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[\Override]
    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed {
        $parentIdx = $this->stack !== []
            ? $this->stack[count($this->stack) - 1]
            : null;
        $parentName = $parentIdx !== null ? $this->spans[$parentIdx]->name : null;

        $span = new SpyObservedSpan(
            id: 'span-' . $this->nextId++,
            name: $spanName,
            parentName: $parentName,
            attributes: $attributes,
        );
        $this->spans[] = $span;
        $idx = count($this->spans) - 1;
        $this->stack[] = $idx;

        try {
            return $callback();
        } finally {
            array_pop($this->stack);
        }
    }

    #[\Override]
    public function addEvent(string $eventName, array $attributes = []): void
    {
    }

    #[\Override]
    public function setCurrentSpanAttributes(array $attributes): void
    {
        if ($this->stack === []) {
            return;
        }
        $idx = $this->stack[count($this->stack) - 1];
        $this->spans[$idx]->mergeAttributes($attributes);
    }

    #[\Override]
    public function currentTraceId(): ?string
    {
        if ($this->stack === []) {
            return null;
        }
        $idx = $this->stack[count($this->stack) - 1];
        return $this->spans[$idx]->id;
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
        $parentIdx  = $this->stack !== [] ? $this->stack[count($this->stack) - 1] : null;
        $parentName = $parentIdx !== null ? $this->spans[$parentIdx]->name : null;
        $this->generations[] = [
            'name'         => $name,
            'model'        => $model,
            'inputTokens'  => $inputTokens,
            'outputTokens' => $outputTokens,
            'latencyMs'    => $latencyMs,
            'costUsd'      => $costUsd,
            'parentName'   => $parentName,
        ];
    }

    /**
     * @return list<SpyGenerationRecord>
     */
    public function generations(): array
    {
        return $this->generations;
    }

    /**
     * @return list<SpyObservedSpan>
     */
    public function spans(): array
    {
        return $this->spans;
    }

    /**
     * @return list<SpyObservedSpan>
     */
    public function spansByName(string $name): array
    {
        $out = [];
        foreach ($this->spans as $s) {
            if ($s->name === $name) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * @return list<SpyObservedSpan>
     */
    public function childrenOf(string $parentName): array
    {
        $out = [];
        foreach ($this->spans as $s) {
            if ($s->parentName === $parentName) {
                $out[] = $s;
            }
        }
        return $out;
    }
}
