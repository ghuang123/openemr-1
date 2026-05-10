<?php

/**
 * DirectObservabilityService — implements ObservabilityServiceInterface using
 * direct REST POSTs to Langfuse instead of OpenTelemetry.
 *
 * Why this exists: the OTel-PHP path through OTLP HTTP exporter has dropped
 * spans silently in production (trace shells appear in Langfuse but no
 * observations attach). Direct REST against /api/public/ingestion is what
 * Langfuse's own SDKs use under the hood; it returns explicit per-event
 * errors and has no SDK-internal swallowing. Same trace ID + score
 * coordination as the existing LangfuseScoreEmitter, just for spans too.
 *
 * Design:
 *  - One trace per request, lazily created on the first {@see trace()} call.
 *  - Spans nest via an internal stack; child spans link to the most recent
 *    parent via parentObservationId.
 *  - All events buffer in {@see LangfuseIngestionEmitter} and flush at
 *    request shutdown (registered by the factory).
 *  - Scores route through the same emitter so they share the trace's
 *    network round-trip and traceId.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

final class DirectObservabilityService implements ObservabilityServiceInterface
{
    private const OBSERVATION_INPUT_ATTRIBUTE = 'langfuse.observation.input';

    private const OBSERVATION_OUTPUT_ATTRIBUTE = 'langfuse.observation.output';

    private string $traceId;

    private bool $traceCreated = false;

    /** @var list<string> */
    private array $spanStack = [];

    /** @var list<array<string, mixed>> */
    private array $spanAttributeStack = [];

    private ?string $lastGenerationId = null;

    /**
     * @param array<string, scalar> $resourceAttributes Static request-wide tags
     *                              (service.name, deployment.environment.name).
     */
    public function __construct(
        private readonly LangfuseIngestionEmitter $emitter,
        private readonly ?string $sessionId = null,
        private readonly array $resourceAttributes = [],
    ) {
        $this->traceId = $this->newTraceId();
    }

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
        $this->ensureTraceCreated($spanName, $attributes);

        $spanId = $this->newSpanId();
        $parent = end($this->spanStack);
        $this->spanStack[] = $spanId;
        $this->spanAttributeStack[] = $attributes;

        $startMicro = microtime(true);

        try {
            $result = $callback();
            $this->finalizeSpan($spanId, $parent ?: null, $spanName, $startMicro, $this->currentSpanAttributes($attributes), null);
            return $result;
        } catch (\Throwable $exception) {
            $this->finalizeSpan($spanId, $parent ?: null, $spanName, $startMicro, $this->currentSpanAttributes($attributes), $exception);
            throw $exception;
        } finally {
            array_pop($this->spanStack);
            array_pop($this->spanAttributeStack);
        }
    }

    #[\Override]
    public function addEvent(string $eventName, array $attributes = []): void
    {
        $parent = end($this->spanStack);
        if ($parent === false) {
            return;
        }
        $this->ensureTraceCreated($eventName);

        $now = $this->nowIso();
        $this->emitter->enqueue('event-create', [
            'id'                  => $this->newSpanId(),
            'traceId'             => $this->traceId,
            'parentObservationId' => $parent,
            'name'                => $eventName,
            'startTime'           => $now,
            'metadata'            => $this->normalizeAttributes($attributes),
        ]);
    }

    #[\Override]
    public function setCurrentSpanAttributes(array $attributes): void
    {
        $parent = end($this->spanStack);
        if ($parent === false) {
            return;
        }
        // Update the in-flight span's metadata via span-update. Langfuse
        // merges metadata across update events on the same observation id.
        $body = [
            'id'       => $parent,
            'traceId'  => $this->traceId,
        ];
        $metadataAttributes = $this->extractObservationPreviewFields($body, $attributes);
        if ($metadataAttributes !== []) {
            $body['metadata'] = $this->normalizeAttributes($metadataAttributes);
        }

        $this->emitter->enqueue('span-update', $body);

        $idx = count($this->spanAttributeStack) - 1;
        if ($idx >= 0) {
            $this->spanAttributeStack[$idx] = array_merge($this->spanAttributeStack[$idx], $attributes);
        }
    }

    #[\Override]
    public function currentTraceId(): ?string
    {
        return $this->traceId;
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
        $resolvedTraceId = $traceId ?? $this->traceId;
        if ($resolvedTraceId === '' || $name === '') {
            return;
        }

        $normalizedType = strtoupper(trim($dataType));
        if (!in_array($normalizedType, ['NUMERIC', 'CATEGORICAL', 'BOOLEAN', 'TEXT'], true)) {
            $normalizedType = 'NUMERIC';
        }

        $payload = [
            'id'       => $this->buildScoreId($resolvedTraceId, $name, $discriminator),
            'traceId'  => $resolvedTraceId,
            'name'     => $name,
            'value'    => $this->normalizeScoreValue($value, $normalizedType),
            'dataType' => $normalizedType,
        ];
        if (is_string($comment) && trim($comment) !== '') {
            $payload['comment'] = trim($comment);
        }

        $this->emitter->enqueue('score-create', $payload);

        if ($this->lastGenerationId !== null && $this->lastGenerationId !== '') {
            $observationPayload = $payload;
            $observationPayload['id'] = $this->buildScoreId(
                $resolvedTraceId,
                $name,
                ($discriminator ?? '') . '|observation|' . $this->lastGenerationId,
            );
            $observationPayload['observationId'] = $this->lastGenerationId;
            $this->emitter->enqueue('score-create', $observationPayload);
        }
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
        if ($model === '' || $name === '') {
            return;
        }
        $this->ensureTraceCreated($name);

        $parent     = end($this->spanStack);
        $genId      = $this->newSpanId();
        $nowIso     = $this->nowIso();
        $this->lastGenerationId = $genId;
        // Compute a start time from now minus latency so the generation
        // observation's start/end bracket matches the actual LLM call window.
        $startMicro = microtime(true) - ($latencyMs / 1000.0);
        $startIso   = $this->microToIso($startMicro);

        $body = [
            'id'        => $genId,
            'traceId'   => $this->traceId,
            'name'      => $name,
            'startTime' => $startIso,
            'endTime'   => $nowIso,
            'model'     => $model,
            'usage'     => [
                'input'       => $inputTokens,
                'output'      => $outputTokens,
                'total'       => $inputTokens + $outputTokens,
                'unit'        => 'TOKENS',
            ],
        ];
        if ($parent !== false) {
            $body['parentObservationId'] = $parent;
        }
        // Include computed cost when non-zero so Langfuse uses our value
        // instead of its pricing-table lookup. This is more accurate for
        // newer model versions where the pricing table may lag.
        if ($costUsd > 0.0) {
            $body['totalCost'] = round($costUsd, 8);
        }
        // Latency as metadata so it appears in the span detail panel.
        $body['metadata'] = ['latency_ms' => round($latencyMs, 2)];

        $this->emitter->enqueue('generation-create', $body);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function ensureTraceCreated(string $rootName, array $attributes = []): void
    {
        if ($this->traceCreated) {
            return;
        }

        $body = [
            'id'        => $this->traceId,
            'name'      => $rootName,
            'timestamp' => $this->nowIso(),
        ];
        $sessionId = $this->sessionId;
        if (($sessionId === null || $sessionId === '') && is_scalar($attributes['langfuse.session.id'] ?? null)) {
            $sessionId = (string) $attributes['langfuse.session.id'];
        }
        if ($sessionId !== null && $sessionId !== '') {
            $body['sessionId'] = $sessionId;
        }
        if (is_scalar($attributes['langfuse.user.id'] ?? null) && (string) $attributes['langfuse.user.id'] !== '') {
            $body['userId'] = (string) $attributes['langfuse.user.id'];
        }
        if ($this->resourceAttributes !== []) {
            $body['metadata'] = $this->resourceAttributes;
        }
        $this->emitter->enqueue('trace-create', $body);
        $this->traceCreated = true;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function finalizeSpan(
        string $spanId,
        ?string $parentObservationId,
        string $spanName,
        float $startMicro,
        array $attributes,
        ?\Throwable $exception,
    ): void {
        $body = [
            'id'        => $spanId,
            'traceId'   => $this->traceId,
            'name'      => $spanName,
            'startTime' => $this->microToIso($startMicro),
            'endTime'   => $this->nowIso(),
        ];
        if ($parentObservationId !== null) {
            $body['parentObservationId'] = $parentObservationId;
        }
        $metadataAttributes = $this->extractObservationPreviewFields($body, $attributes);
        if ($metadataAttributes !== []) {
            $body['metadata'] = $this->normalizeAttributes($metadataAttributes);
        }
        if ($exception !== null) {
            $body['level']         = 'ERROR';
            $body['statusMessage'] = $exception->getMessage();
        }

        $this->emitter->enqueue('span-create', $body);
    }

    private function newTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }

    private function buildScoreId(string $traceId, string $name, ?string $discriminator): string
    {
        return substr(sha1($traceId . '|' . $name . '|' . ($discriminator ?? '')), 0, 32);
    }

    /**
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    private function currentSpanAttributes(array $fallback): array
    {
        $idx = count($this->spanAttributeStack) - 1;
        if ($idx < 0) {
            return $fallback;
        }
        return $this->spanAttributeStack[$idx];
    }

    private function normalizeScoreValue(float|int|string $value, string $dataType): float|int|string
    {
        return match ($dataType) {
            'BOOLEAN' => (is_numeric($value) && (float) $value > 0.0) ? 1 : 0,
            'NUMERIC' => is_numeric($value) ? (float) $value : 0.0,
            default   => (string) $value,
        };
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, bool|int|float|string|null>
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

    private function normalizeValue(mixed $value): bool|int|float|string|null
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

    /**
     * Langfuse renders observation `input` and `output` in the Preview pane.
     * Keep those out of metadata so reviewers do not have to inspect raw JSON.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function extractObservationPreviewFields(array &$body, array $attributes): array
    {
        if (array_key_exists(self::OBSERVATION_INPUT_ATTRIBUTE, $attributes)) {
            $body['input'] = $this->normalizeObservationPreviewValue(
                $attributes[self::OBSERVATION_INPUT_ATTRIBUTE],
            );
            unset($attributes[self::OBSERVATION_INPUT_ATTRIBUTE]);
        }

        if (array_key_exists(self::OBSERVATION_OUTPUT_ATTRIBUTE, $attributes)) {
            $body['output'] = $this->normalizeObservationPreviewValue(
                $attributes[self::OBSERVATION_OUTPUT_ATTRIBUTE],
            );
            unset($attributes[self::OBSERVATION_OUTPUT_ATTRIBUTE]);
        }

        return $attributes;
    }

    /**
     * Preserve structured arrays for Langfuse's formatted Preview tab while
     * still collapsing objects/enums into JSON-safe scalar representations.
     *
     * @return bool|int|float|string|array<mixed>|null
     */
    private function normalizeObservationPreviewValue(mixed $value): bool|int|float|string|array|null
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
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeObservationPreviewValue($item);
            }
            return $normalized;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json === false ? '[unserializable-value]' : $json;
    }

    private function nowIso(): string
    {
        return $this->microToIso(microtime(true));
    }

    private function microToIso(float $micro): string
    {
        $sec = (int) $micro;
        $ms  = (int) round(($micro - $sec) * 1000);
        if ($ms === 1000) {
            $sec += 1;
            $ms = 0;
        }
        return gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', $ms);
    }
}
