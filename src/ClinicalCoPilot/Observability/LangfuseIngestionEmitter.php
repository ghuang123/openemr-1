<?php

/**
 * LangfuseIngestionEmitter — direct REST POST to Langfuse public ingestion API.
 *
 * Accumulates trace/span/score events for one PHP request and flushes them in a
 * single batched POST to /api/public/ingestion. This is the same transport
 * mechanism Langfuse's first-party Python/TS SDKs use under the hood, and it
 * mirrors the proven pattern from LangfuseScoreEmitter (direct curl, no OTel
 * black box).
 *
 * Why direct REST instead of OTel for spans: the OTel-PHP OTLP exporter has
 * historically dropped spans silently on certain SDK versions (trace shells
 * appear in Langfuse but no observations attach). Direct REST is observable
 * end-to-end, returns explicit per-event errors, and uses the same auth +
 * payload shape Langfuse's own dashboards consume.
 *
 * Events are queued in memory during the request and flushed once at the end
 * via {@see flush()}. The factory wires {@see flush()} to register_shutdown_function
 * so a single POST carries the whole trace tree to Langfuse atomically.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

use Psr\Log\LoggerInterface;

final class LangfuseIngestionEmitter
{
    /** @var list<array<string, mixed>> */
    private array $batch = [];

    private bool $flushed = false;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $publicKey,
        private readonly string $secretKey,
        private readonly float $timeoutSeconds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Append a discriminated-union event to the in-memory batch.
     *
     * @param array<string, mixed> $body
     */
    public function enqueue(string $type, array $body): void
    {
        $this->batch[] = [
            'id'        => $this->newEventId(),
            'timestamp' => $this->nowIso8601WithMillis(),
            'type'      => $type,
            'body'      => $body,
        ];
    }

    /**
     * Number of queued events. Useful for tests and the debug warning emitted
     * at request shutdown.
     */
    public function pendingCount(): int
    {
        return count($this->batch);
    }

    /**
     * POST the queued batch to Langfuse and clear the queue. Idempotent: a
     * second call with no new events between is a no-op so the shutdown hook
     * can be invoked multiple times safely.
     */
    public function flush(): bool
    {
        if ($this->flushed && $this->batch === []) {
            return true;
        }
        if ($this->batch === []) {
            $this->flushed = true;
            return true;
        }

        $payload = json_encode(
            ['batch' => $this->batch],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if (!is_string($payload)) {
            $this->logger->warning('ClinicalCoPilot: Langfuse ingestion payload encode failed', [
                'event_count' => count($this->batch),
                'json_error'  => json_last_error_msg(),
            ]);
            $this->batch = [];
            $this->flushed = true;
            return false;
        }

        $eventCount = count($this->batch);
        $this->batch = [];
        $this->flushed = true;

        try {
            $ch = curl_init($this->endpoint);
            if ($ch === false) {
                $this->logger->warning('ClinicalCoPilot: Langfuse ingestion curl_init failed');
                return false;
            }

            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Basic ' . base64_encode($this->publicKey . ':' . $this->secretKey),
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => max(1, (int) ceil($this->timeoutSeconds)),
            ]);

            $responseBody = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            // Langfuse returns 207 Multi-Status with per-event success/failure;
            // 4xx/5xx means the whole batch was rejected. Log either case so
            // partial failures stay visible without flooding logs on success.
            if ($responseBody === false || $httpCode >= 400) {
                $bodyExcerpt = is_string($responseBody) ? substr($responseBody, 0, 500) : '<no-body>';
                $this->logger->warning('ClinicalCoPilot: Langfuse ingestion POST failed', [
                    'http_code'    => $httpCode,
                    'event_count'  => $eventCount,
                    'curl_error'   => $curlError,
                    'body_excerpt' => $bodyExcerpt,
                ]);
                return false;
            }

            // 207 with per-event errors is still considered a success at the
            // batch level but worth surfacing — Langfuse includes a `errors`
            // array in the response when individual events were rejected.
            $decoded = is_string($responseBody) ? json_decode($responseBody, true) : null;
            if (is_array($decoded) && !empty($decoded['errors'])) {
                $this->logger->warning('ClinicalCoPilot: Langfuse ingestion partial failure', [
                    'http_code'   => $httpCode,
                    'event_count' => $eventCount,
                    'errors'      => $decoded['errors'],
                ]);
            }

            return true;
        } catch (\Throwable $exception) {
            $this->logger->warning('ClinicalCoPilot: Langfuse ingestion POST exception', [
                'event_count' => $eventCount,
                'error'       => $exception->getMessage(),
            ]);
            return false;
        }
    }

    private function newEventId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * ISO 8601 with millisecond precision — matches what Langfuse's own SDKs
     * send on event timestamps. Plain date('c') only has second precision and
     * collapses sibling spans onto the same instant in the dashboard.
     */
    private function nowIso8601WithMillis(): string
    {
        $micro = microtime(true);
        $sec   = (int) $micro;
        $ms    = (int) round(($micro - $sec) * 1000);
        if ($ms === 1000) {
            $sec += 1;
            $ms = 0;
        }
        return gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', $ms);
    }
}
