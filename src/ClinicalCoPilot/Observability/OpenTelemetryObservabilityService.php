<?php

/**
 * OpenTelemetryObservabilityService — span helper used by Clinical Co-Pilot.
 *
 * This wrapper keeps tracing usage compact inside the service layer while
 * preserving metadata-only observability.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

final class OpenTelemetryObservabilityService implements ObservabilityServiceInterface
{
    public function __construct(
        private readonly TracerInterface $tracer,
        private readonly ?TracerProviderInterface $tracerProvider = null,
        private readonly ?LangfuseScoreEmitterInterface $scoreEmitter = null,
    ) {}

    public function __destruct()
    {
        $this->tracerProvider?->shutdown();
    }

    #[\Override]
    public function isEnabled(): bool
    {
        return $this->tracer->isEnabled();
    }

    #[\Override]
    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed {
        if (!$this->isEnabled()) {
            return $callback();
        }

        $span = $this->tracer
            ->spanBuilder($spanName)
            ->setSpanKind($spanKind)
            ->setAttributes($this->normalizeAttributes($attributes))
            ->startSpan();
        $scope = $span->activate();

        try {
            $result = $callback();
            if ($span->isRecording()) {
                $span->setStatus(StatusCode::STATUS_OK);
            }

            return $result;
        } catch (\Throwable $exception) {
            if ($span->isRecording()) {
                $span->recordException($exception);
                $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            }

            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    #[\Override]
    public function addEvent(string $eventName, array $attributes = []): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $span = Span::getCurrent();
        if (!$span->isRecording()) {
            return;
        }

        $span->addEvent($eventName, $this->normalizeAttributes($attributes));
    }

    #[\Override]
    public function setCurrentSpanAttributes(array $attributes): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $span = Span::getCurrent();
        if (!$span->isRecording()) {
            return;
        }

        $span->setAttributes($this->normalizeAttributes($attributes));
    }

    #[\Override]
    public function currentTraceId(): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $context = Span::getCurrent()->getContext();

        return $context->isValid() ? $context->getTraceId() : null;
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
        $resolvedTraceId = $traceId ?? $this->currentTraceId();
        if ($resolvedTraceId === null || $resolvedTraceId === '') {
            return;
        }

        $this->scoreEmitter?->emitTraceScore(
            $resolvedTraceId,
            $name,
            $value,
            $dataType,
            $comment,
            $discriminator,
        );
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
        // OTel has no native GENERATION concept; record as a span event with
        // token-count attributes so cost metadata is preserved in the OTel
        // pipeline. The Langfuse OTel receiver may map this to a generation
        // observation depending on the receiver version.
        if (!$this->isEnabled()) {
            return;
        }
        $this->addEvent($name, [
            'gen.model'         => $model,
            'gen.input_tokens'  => $inputTokens,
            'gen.output_tokens' => $outputTokens,
            'gen.latency_ms'    => round($latencyMs, 2),
            'gen.cost_usd'      => round($costUsd, 8),
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, bool|int|float|string|array|null>
     */
    private function normalizeAttributes(array $attributes): array
    {
        $normalized = [];

        foreach ($attributes as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            $normalized[$key] = $this->normalizeValue($value);
        }

        return $normalized;
    }

    /**
     * Converts arbitrary values into OTel-safe attribute scalars.
     */
    private function normalizeValue(mixed $value): bool|int|float|string|array|null
    {
        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return $value;
        }

        if ($value instanceof \BackedEnum) {
            return is_scalar($value->value) ? (string) $value->value : $value->name;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_array($value)) {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $json === false ? '[unserializable-array]' : $json;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '[unserializable-value]' : $json;
    }
}
