<?php

/**
 * LangfuseObservabilityFactory — builds an optional Langfuse-backed OTel tracer.
 *
 * Tracing is metadata-only and opt-in through environment variables. When
 * configuration is missing or invalid, the factory falls back to a no-op
 * implementation so the co-pilot remains available.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\ResourceAttributes;
use Psr\Log\LoggerInterface;

final class LangfuseObservabilityFactory
{
    private const DEFAULT_LANGFUSE_HOST = 'https://cloud.langfuse.com';
    private const DEFAULT_SERVICE_NAME = 'openemr-clinical-copilot';
    private const DEFAULT_TIMEOUT_SECONDS = 5.0;

    private ?TracerProvider $tracerProvider = null;
    private string $resolvedExporterClass = '';

    /**
     * Process-static singletons so all factory calls within one PHP request
     * share the same trace tree. Without this, each of the ~14 factory calls
     * in clinical_copilot_ajax.php would create its own trace_id and the
     * Langfuse dashboard would see one logical request as 14 disjoint traces.
     */
    private static ?LangfuseIngestionEmitter $sharedEmitter = null;
    private static ?DirectObservabilityService $sharedDirectService = null;
    private static ?string $currentSessionId = null;
    private static bool $shutdownHookRegistered = false;

    /**
     * Set by the AJAX entry point to associate this request with a workflow
     * session id. Subsequent factory calls plumb it through to Langfuse as
     * the trace's sessionId so the dashboard groups all events for one
     * encounter (briefing + clarify + voice + post-visit) into one card.
     */
    public static function setCurrentSessionId(?string $sessionId): void
    {
        self::$currentSessionId = ($sessionId !== null && $sessionId !== '')
            ? $sessionId
            : null;
    }

    /**
     * Test/long-running-process hook to drop the per-request singletons.
     * In PHP-FPM each request gets a fresh process (or at minimum a request
     * boundary that resets globals), so production code rarely needs this,
     * but it keeps isolated tests independent.
     */
    public static function resetSharedState(): void
    {
        self::$sharedEmitter = null;
        self::$sharedDirectService = null;
        self::$currentSessionId = null;
        self::$shutdownHookRegistered = false;
    }

    public static function createFromEnvironment(LoggerInterface $logger): ObservabilityServiceInterface
    {
        return (new self())->build($logger);
    }

    /**
     * Instance variant of {@see self::createFromEnvironment()}. Stores the
     * underlying TracerProvider on $this so {@see self::forceFlush()} and
     * {@see self::healthProbe()} can drive it directly.
     */
    public function build(LoggerInterface $logger): ObservabilityServiceInterface
    {
        // Observability must be explicitly enabled in production-facing setups.
        // We do not auto-enable based on key presence to avoid accidental data egress.
        $enabledRaw = self::readEnv('COPILOT_LANGFUSE_ENABLED');
        if (!self::parseBoolean($enabledRaw)) {
            return new NullObservabilityService();
        }

        $publicKey    = self::readEnv('LANGFUSE_PUBLIC_KEY');
        $secretKey    = self::readEnv('LANGFUSE_SECRET_KEY');

        if ($publicKey === '' || $secretKey === '') {
            $logger->warning(
                'ClinicalCoPilot: Langfuse tracing requested but credentials are missing; continuing without external tracing'
            );

            return new NullObservabilityService();
        }

        // Backend selection. Default = direct REST to /api/public/ingestion
        // (the path Langfuse's own SDKs use). Set COPILOT_OBSERVABILITY_BACKEND=otel
        // to fall back to the OTLP exporter — kept available for W3C tracecontext
        // interop or for comparing failure modes.
        $backend = strtolower(trim(self::readEnv('COPILOT_OBSERVABILITY_BACKEND')));
        if ($backend === '' || $backend === 'direct') {
            return $this->buildDirect($logger, $publicKey, $secretKey);
        }

        try {
            // Route OTel SDK internal warnings/errors through our PSR-3 logger so
            // exporter failures (silent by default) become visible in Apache logs.
            // This was the missing piece that caused empty trace shells on Railway —
            // the SDK was silently failing to serialise span data and we had no log
            // signal to diagnose it.
            if (class_exists(Logging::class) && method_exists(Logging::class, 'setLogWriter')) {
                Logging::setLogWriter(new OtelPsrLogWriter($logger));
            }

            $endpoint = self::resolveEndpoint();
            $scoresEndpoint = self::resolveScoresEndpoint();
            $headers  = [
                'Authorization'                 => 'Basic ' . base64_encode($publicKey . ':' . $secretKey),
                'x-langfuse-ingestion-version'  => '4',
            ];

            // Use JSON transport: the protobuf path triggers GPBDecodeException on
            // some installations due to php-protobuf library version mismatches;
            // JSON is equally supported by LangFuse and avoids the binary codec entirely.
            $transport = (new OtlpHttpTransportFactory())->create(
                $endpoint,
                ContentTypes::JSON,
                $headers,
                'none',
                self::resolveTimeoutSeconds(),
            );
            $exporter = new SpanExporter($transport);
            $this->resolvedExporterClass = $exporter::class;
            $logger->warning('ClinicalCoPilot: OTel exporter wired', [
                'exporter_class'  => $exporter::class,
                'transport_class' => is_object($transport) ? $transport::class : 'unknown',
                'endpoint'        => $endpoint,
                'content_type'    => 'json',
                'timeout_seconds' => self::resolveTimeoutSeconds(),
            ]);
            $resource = self::buildResource();
            $processor = self::buildSpanProcessor($exporter, $logger);
            $provider = TracerProvider::builder()
                ->setResource($resource)
                ->addSpanProcessor($processor)
                ->build();
            $this->tracerProvider = $provider;

            // Critical: BatchSpanProcessor queues spans in-memory and only exports
            // periodically. PHP-FPM tears down the worker at request end; without
            // this hook, queued spans are dropped and Langfuse receives empty
            // trace shells. The shutdown flush is what converts batch buffering
            // from a leak into a controlled batch.
            register_shutdown_function(function () use ($logger): void {
                $logger->warning('ClinicalCoPilot: OTel shutdown hook firing', [
                    'tracer_provider_present' => $this->tracerProvider !== null,
                ]);
                try {
                    $flushed = $this->forceFlush(3000);
                    $logger->warning('ClinicalCoPilot: OTel shutdown flush result', [
                        'flush_succeeded' => $flushed,
                    ]);
                    $this->tracerProvider?->shutdown();
                } catch (\Throwable $e) {
                    $logger->warning('ClinicalCoPilot: shutdown flush failed', [
                        'error' => $e->getMessage(),
                    ]);
                }
            });

            $scoreEmitter = new LangfuseScoreEmitter(
                $scoresEndpoint,
                $publicKey,
                $secretKey,
                self::resolveTimeoutSeconds(),
                $logger,
            );

            if (self::debugEnabled()) {
                $logger->warning('ClinicalCoPilot: Langfuse observability diagnostics', [
                    'endpoint' => $endpoint,
                    'timeout_seconds' => self::resolveTimeoutSeconds(),
                    'content_type' => ContentTypes::PROTOBUF,
                    'span_processor' => get_class($processor),
                    'otel_service_class_exists' => class_exists(OpenTelemetryObservabilityService::class),
                    'otel_null_class_exists' => class_exists(NullObservabilityService::class),
                ]);
            }

            $logger->info('ClinicalCoPilot: Langfuse tracing initialised', [
                'endpoint' => $endpoint,
                'service'  => self::readEnv('COPILOT_OBSERVABILITY_SERVICE_NAME') ?: self::DEFAULT_SERVICE_NAME,
                'env'      => self::readEnv('COPILOT_OBSERVABILITY_ENVIRONMENT') ?: '<none>',
            ]);

            return new OpenTelemetryObservabilityService(
                $provider->getTracer('openemr.clinical_copilot', '1.0.0'),
                $provider,
                $scoreEmitter,
            );
        } catch (\Throwable $exception) {
            $logger->warning('ClinicalCoPilot: failed to initialize Langfuse tracing; continuing without external tracing', [
                'error' => $exception->getMessage(),
            ]);

            return new NullObservabilityService();
        }
    }

    /**
     * Direct REST path: build (or reuse) the request-shared LangfuseIngestionEmitter
     * and DirectObservabilityService. All factory calls in one request return the
     * same service so spans, events, and scores land in the same Langfuse trace.
     */
    private function buildDirect(LoggerInterface $logger, string $publicKey, string $secretKey): ObservabilityServiceInterface
    {
        if (self::$sharedDirectService !== null) {
            return self::$sharedDirectService;
        }

        $ingestionEndpoint = self::resolveIngestionEndpoint();

        try {
            self::$sharedEmitter = new LangfuseIngestionEmitter(
                $ingestionEndpoint,
                $publicKey,
                $secretKey,
                self::resolveTimeoutSeconds(),
                $logger,
            );

            self::$sharedDirectService = new DirectObservabilityService(
                self::$sharedEmitter,
                self::$currentSessionId,
                self::buildResourceAttributes(),
            );

            // One shutdown hook per request, regardless of how many factory
            // calls happen. The hook flushes the in-memory event batch via a
            // single POST. Because PHP-FPM tears down the worker after the
            // response is sent, this is the only safe place to flush.
            if (!self::$shutdownHookRegistered) {
                $emitter = self::$sharedEmitter;
                register_shutdown_function(static function () use ($emitter, $logger): void {
                    $pending = $emitter->pendingCount();
                    if ($pending === 0) {
                        return;
                    }
                    $ok = $emitter->flush();
                    $logger->info('ClinicalCoPilot: Langfuse ingestion flushed', [
                        'event_count' => $pending,
                        'ok'          => $ok,
                    ]);
                });
                self::$shutdownHookRegistered = true;
            }

            $this->resolvedExporterClass = LangfuseIngestionEmitter::class;

            $logger->info('ClinicalCoPilot: Langfuse direct ingestion wired', [
                'endpoint'        => $ingestionEndpoint,
                'service'         => self::readEnv('COPILOT_OBSERVABILITY_SERVICE_NAME') ?: self::DEFAULT_SERVICE_NAME,
                'env'             => self::readEnv('COPILOT_OBSERVABILITY_ENVIRONMENT') ?: '<none>',
                'session_id_set'  => self::$currentSessionId !== null,
            ]);

            return self::$sharedDirectService;
        } catch (\Throwable $exception) {
            $logger->warning('ClinicalCoPilot: Langfuse direct ingestion init failed', [
                'error' => $exception->getMessage(),
            ]);
            return new NullObservabilityService();
        }
    }

    /**
     * @return array<string, scalar>
     */
    private static function buildResourceAttributes(): array
    {
        $service = self::readEnv('COPILOT_OBSERVABILITY_SERVICE_NAME') ?: self::DEFAULT_SERVICE_NAME;
        $env     = self::readEnv('COPILOT_OBSERVABILITY_ENVIRONMENT');

        $attrs = [
            'service.name'      => $service,
            'service.namespace' => 'openemr',
        ];
        if ($env !== '') {
            $attrs['deployment.environment.name'] = $env;
        }
        return $attrs;
    }

    private static function resolveIngestionEndpoint(): string
    {
        $explicit = self::readEnv('LANGFUSE_INGESTION_ENDPOINT');
        if ($explicit !== '') {
            return $explicit;
        }
        $host = self::readEnv('LANGFUSE_HOST');
        if ($host === '') {
            $host = self::readEnv('LANGFUSE_BASE_URL');
        }
        if ($host === '') {
            $host = self::DEFAULT_LANGFUSE_HOST;
        }
        return rtrim($host, '/') . '/api/public/ingestion';
    }

    /**
     * Force-flush any spans buffered by the BatchSpanProcessor. Returns the
     * underlying TracerProvider's bool result, or false if no provider is held
     * (i.e. {@see self::build()} either was not called or returned a Null
     * service). The $timeoutMs argument is accepted for forward-compatibility
     * with future cancellation-token plumbing; the current OTel SDK signature
     * does not expose a millisecond cap on flush.
     */
    public function forceFlush(int $timeoutMs): bool
    {
        if ($this->tracerProvider === null) {
            return false;
        }
        try {
            return $this->tracerProvider->forceFlush();
        } catch (\Throwable $exception) {
            return false;
        }
    }

    /**
     * Operator-facing health probe. Mirrors the JSON shape the
     * langfuse_health AJAX action returns.
     *
     * @return array<string, scalar|null>
     */
    public function healthProbe(LoggerInterface $logger): array
    {
        $start = microtime(true);

        if (!self::parseBoolean(self::readEnv('COPILOT_LANGFUSE_ENABLED'))) {
            return [
                'ok' => true,
                'enabled' => false,
                'reason' => 'tracing disabled by env',
            ];
        }

        try {
            $service = $this->build($logger);
            if (!$service->isEnabled()) {
                return [
                    'ok' => false,
                    'enabled' => true,
                    'reason' => 'observability service unavailable (config invalid or credentials missing)',
                ];
            }

            $service->trace(
                'clinical_copilot.health_probe',
                static function () use ($service): void {
                    $service->setCurrentSpanAttributes([
                        'openemr.copilot.request_type' => 'health_probe',
                    ]);
                },
            );

            // Direct backend: flush the in-memory ingestion batch synchronously
            // so the probe response reflects whether the POST actually landed,
            // not just whether the SDK queued it. OTel backend: defer to
            // forceFlush() which drives the TracerProvider.
            $flushed = self::$sharedEmitter !== null
                ? self::$sharedEmitter->flush()
                : $this->forceFlush(3000);
            $elapsedMs = (int) round((microtime(true) - $start) * 1000);

            return [
                'ok' => true,
                'enabled' => true,
                'host' => self::readEnv('LANGFUSE_HOST') ?: self::DEFAULT_LANGFUSE_HOST,
                'exporter_class' => $this->resolvedExporterClass !== ''
                    ? $this->resolvedExporterClass
                    : $service::class,
                'flush_succeeded' => $flushed,
                'elapsed_ms' => $elapsedMs,
            ];
        } catch (\Throwable $exception) {
            $logger->warning('ClinicalCoPilot: langfuse_health probe error', [
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'enabled' => true,
                'reason' => 'internal_error',
            ];
        }
    }

    private static function buildSpanProcessor(SpanExporter $exporter, LoggerInterface $logger): SimpleSpanProcessor
    {
        // PHP-FPM tears down each worker at request end, making BatchSpanProcessor
        // counterproductive — the batch window never fires before shutdown. Use
        // SimpleSpanProcessor which exports synchronously at span-end; the
        // register_shutdown_function flush below is a belt-and-suspenders guard.
        return new SimpleSpanProcessor($exporter);
    }

    private static function resolveEndpoint(): string
    {
        $explicitEndpoint = self::readEnv('LANGFUSE_OTEL_ENDPOINT');
        if ($explicitEndpoint !== '') {
            return $explicitEndpoint;
        }

        $host = self::readEnv('LANGFUSE_HOST');
        if ($host === '') {
            $host = self::readEnv('LANGFUSE_BASE_URL');
        }
        if ($host === '') {
            $host = self::DEFAULT_LANGFUSE_HOST;
        }

        return rtrim($host, '/') . '/api/public/otel/v1/traces';
    }

    private static function resolveScoresEndpoint(): string
    {
        $explicitEndpoint = self::readEnv('LANGFUSE_SCORES_ENDPOINT');
        if ($explicitEndpoint !== '') {
            return $explicitEndpoint;
        }

        $host = self::readEnv('LANGFUSE_HOST');
        if ($host === '') {
            $host = self::readEnv('LANGFUSE_BASE_URL');
        }
        if ($host === '') {
            $host = self::DEFAULT_LANGFUSE_HOST;
        }

        return rtrim($host, '/') . '/api/public/scores';
    }

    private static function resolveTimeoutSeconds(): float
    {
        $raw = self::readEnv('COPILOT_LANGFUSE_TIMEOUT_SECONDS');

        return is_numeric($raw) && (float) $raw > 0 ? (float) $raw : self::DEFAULT_TIMEOUT_SECONDS;
    }

    private static function buildResource(): ResourceInfo
    {
        $resource = ResourceInfoFactory::defaultResource();
        $serviceName = self::readEnv('COPILOT_OBSERVABILITY_SERVICE_NAME');
        $environment = self::readEnv('COPILOT_OBSERVABILITY_ENVIRONMENT');

        if ($serviceName === '') {
            $serviceName = self::DEFAULT_SERVICE_NAME;
        }

        $customAttributes = [
            ResourceAttributes::SERVICE_NAME => $serviceName,
            ResourceAttributes::SERVICE_NAMESPACE => 'openemr',
        ];

        if ($environment !== '') {
            $customAttributes[ResourceAttributes::DEPLOYMENT_ENVIRONMENT_NAME] = $environment;
        }

        return $resource->merge(
            ResourceInfo::create(Attributes::create($customAttributes))
        );
    }

    private static function parseBoolean(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function readPositiveIntEnv(string $name, int $default): int
    {
        $raw = self::readEnv($name);
        if ($raw === '' || !is_numeric($raw)) {
            return $default;
        }

        $value = (int) $raw;
        return $value > 0 ? $value : $default;
    }

    private static function readEnv(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    private static function debugEnabled(): bool
    {
        return self::parseBoolean(self::readEnv('COPILOT_DEBUG_OBSERVABILITY'));
    }
}
