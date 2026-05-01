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

    public static function createFromEnvironment(LoggerInterface $logger): ObservabilityServiceInterface
    {
        // Fast path: if explicitly disabled, skip SDK initialisation entirely.
        // Uses getenv() directly (works in Apache mod_php; $_SERVER/$_ENV are not
        // populated from Docker environment variables in this deployment context).
        $enabledRaw = getenv('COPILOT_LANGFUSE_ENABLED');
        if ($enabledRaw === false || $enabledRaw === '0' || in_array(strtolower(trim((string) $enabledRaw)), ['false', 'no', 'off'], true)) {
            return new NullObservabilityService();
        }

        $enabledValue = self::readEnv('COPILOT_LANGFUSE_ENABLED');
        $publicKey    = self::readEnv('LANGFUSE_PUBLIC_KEY');
        $secretKey    = self::readEnv('LANGFUSE_SECRET_KEY');

        if (!self::shouldEnable($enabledValue, $publicKey, $secretKey)) {
            return new NullObservabilityService();
        }

        if ($publicKey === '' || $secretKey === '') {
            $logger->warning(
                'ClinicalCoPilot: Langfuse tracing requested but credentials are missing; continuing without external tracing'
            );

            return new NullObservabilityService();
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
            $headers  = [
                'Authorization'                 => 'Basic ' . base64_encode($publicKey . ':' . $secretKey),
                'x-langfuse-ingestion-version'  => '4',
            ];

            $transport = (new OtlpHttpTransportFactory())->create(
                $endpoint,
                ContentTypes::PROTOBUF,
                $headers,
                'none',
                self::resolveTimeoutSeconds(),
            );
            $exporter = new SpanExporter($transport);
            $resource = self::buildResource();
            $provider = TracerProvider::builder()
                ->setResource($resource)
                ->addSpanProcessor(new SimpleSpanProcessor($exporter))
                ->build();

            $logger->info('ClinicalCoPilot: Langfuse tracing initialised', [
                'endpoint' => $endpoint,
                'service'  => self::readEnv('COPILOT_OBSERVABILITY_SERVICE_NAME') ?: self::DEFAULT_SERVICE_NAME,
                'env'      => self::readEnv('COPILOT_OBSERVABILITY_ENVIRONMENT') ?: '<none>',
            ]);

            return new OpenTelemetryObservabilityService(
                $provider->getTracer('openemr.clinical_copilot', '1.0.0'),
                $provider,
            );
        } catch (\Throwable $exception) {
            $logger->warning('ClinicalCoPilot: failed to initialize Langfuse tracing; continuing without external tracing', [
                'error' => $exception->getMessage(),
            ]);

            return new NullObservabilityService();
        }
    }

    private static function shouldEnable(string $enabledValue, string $publicKey, string $secretKey): bool
    {
        if ($enabledValue === '') {
            return $publicKey !== '' && $secretKey !== '';
        }

        return self::parseBoolean($enabledValue);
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

    private static function readEnv(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
