<?php

/**
 * LangfuseScoreEmitter — writes native scores to Langfuse public API.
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

final class LangfuseScoreEmitter implements LangfuseScoreEmitterInterface
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $publicKey,
        private readonly string $secretKey,
        private readonly float $timeoutSeconds,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function emitTraceScore(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $discriminator = null,
    ): void {
        if ($traceId === '' || $name === '') {
            return;
        }

        $payload = $this->buildPayload($traceId, $name, $value, $dataType, $comment, $discriminator);

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return;
        }

        try {
            $ch = curl_init($this->endpoint);
            if ($ch === false) {
                return;
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Basic ' . base64_encode($this->publicKey . ':' . $this->secretKey),
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => max(1, (int) ceil($this->timeoutSeconds)),
            ]);

            $responseBody = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($responseBody === false || $httpCode >= 400) {
                $this->logger->warning('ClinicalCoPilot: Langfuse score emit failed', [
                    'name' => $name,
                    'trace_id' => $traceId,
                    'http_code' => $httpCode,
                    'curl_error' => curl_error($ch),
                ]);
            }

            curl_close($ch);
        } catch (\Throwable $exception) {
            $this->logger->warning('ClinicalCoPilot: Langfuse score emit exception', [
                'name' => $name,
                'trace_id' => $traceId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function normalizeValue(float|int|string $value, string $dataType): float|int|string
    {
        return match ($dataType) {
            'BOOLEAN' => (is_numeric($value) && (float) $value > 0.0) ? 1 : 0,
            'NUMERIC' => is_numeric($value) ? (float) $value : 0.0,
            default => (string) $value,
        };
    }

    /**
     * Stable-per-(trace,name,discriminator) idempotency id. Posting the same id
     * to /api/public/scores updates the existing record instead of creating a
     * duplicate, so retried requests stay consistent.
     */
    private function buildScoreId(string $traceId, string $name, ?string $discriminator): string
    {
        return substr(sha1($traceId . '|' . $name . '|' . ($discriminator ?? '')), 0, 32);
    }

    /**
     * @return array<string, scalar>
     */
    private function buildPayload(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment,
        ?string $discriminator,
    ): array {
        $normalizedType = strtoupper(trim($dataType));
        if (!in_array($normalizedType, ['NUMERIC', 'CATEGORICAL', 'BOOLEAN', 'TEXT'], true)) {
            $normalizedType = 'NUMERIC';
        }

        $payload = [
            'id' => $this->buildScoreId($traceId, $name, $discriminator),
            'traceId' => $traceId,
            'name' => $name,
            'value' => $this->normalizeValue($value, $normalizedType),
            'dataType' => $normalizedType,
        ];
        if (is_string($comment) && trim($comment) !== '') {
            $payload['comment'] = trim($comment);
        }

        return $payload;
    }
}
