<?php

/**
 * OpenAIWhisperSttService — calls OpenAI's Whisper API for cloud STT.
 *
 * Audio bytes pass through this service exactly once: they are uploaded
 * via multipart POST to /v1/audio/transcriptions and discarded after
 * Guzzle returns. Nothing is written to disk; nothing is logged.
 *
 * Hackathon-only path. Production deployment must use a local Whisper
 * sidecar — see docs/COPILOT_SESSION_RECORDING_PLAN.md and
 * project_voice_scribe_future.md for the full PHI/BAA discussion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

final class OpenAIWhisperSttService implements SttServiceInterface
{
    private const ENDPOINT_URL    = 'https://api.openai.com/v1/audio/transcriptions';
    private const DEFAULT_MODEL   = 'whisper-1';
    private const TIMEOUT_SECONDS = 30;
    private const MAX_AUDIO_BYTES = 25 * 1024 * 1024; // OpenAI's documented 25 MB limit.

    private readonly ClientInterface $http;

    public function __construct(
        private readonly string $apiKey,
        private readonly LoggerInterface $logger,
        private readonly string $model = self::DEFAULT_MODEL,
        private readonly string $endpointUrl = self::ENDPOINT_URL,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client([
            'timeout' => self::TIMEOUT_SECONDS,
            // OpenAI returns 4xx on bad input; let us inspect via the response.
            'http_errors' => false,
        ]);
    }

    public function transcribe(string $audioBytes, string $mimeType, string $language = 'en', string $vocabPrompt = ''): SttResult
    {
        $bytesIn = strlen($audioBytes);

        if ($bytesIn === 0) {
            throw new SttException('STT input is empty');
        }
        if ($bytesIn > self::MAX_AUDIO_BYTES) {
            throw new SttException('STT input exceeds maximum size');
        }
        if ($this->apiKey === '') {
            throw new SttException('STT API key is not configured');
        }

        $extension = $this->extensionForMimeType($mimeType);
        $filename  = 'chunk.' . $extension;

        $multipart = [
            [
                'name'     => 'file',
                'contents' => $audioBytes,
                'filename' => $filename,
                'headers'  => ['Content-Type' => $mimeType],
            ],
            [
                'name'     => 'model',
                'contents' => $this->model,
            ],
            [
                'name'     => 'language',
                'contents' => $language !== '' ? $language : 'en',
            ],
            [
                'name'     => 'response_format',
                'contents' => 'json',
            ],
        ];

        if ($vocabPrompt !== '') {
            $multipart[] = [
                'name'     => 'prompt',
                'contents' => mb_substr($vocabPrompt, 0, 900), // Whisper prompt limit ~224 tokens ≈ 900 chars
            ];
        }

        $startedAt = microtime(true);

        try {
            $response = $this->http->request('POST', $this->endpointUrl, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Accept'        => 'application/json',
                ],
                'multipart' => $multipart,
            ]);
        } catch (GuzzleException $e) {
            $latencyMs = (microtime(true) - $startedAt) * 1000.0;
            $this->logger->error('Copilot STT: request failed', [
                'latency_ms' => $latencyMs,
                'bytes_in'   => $bytesIn,
                'reason'     => $e->getMessage(),
            ]);
            throw new SttException('STT request failed', 0, $e);
        } finally {
            // Drop multipart references eagerly so the audio buffer can be GC'd.
            unset($multipart);
        }

        $latencyMs = (microtime(true) - $startedAt) * 1000.0;
        $httpCode  = $response->getStatusCode();

        if ($httpCode < 200 || $httpCode >= 300) {
            // Capture OpenAI's error body so we can diagnose 4xx causes
            // (audio format mismatch, prompt too long, auth, rate limit, etc.).
            // Body is JSON like {"error":{"message":"...","type":"...","code":"..."}}.
            // Truncate to avoid logging multi-MB bodies on edge cases.
            $body = (string) $response->getBody();
            $bodyExcerpt = mb_substr($body, 0, 1000);
            $this->logger->error('Copilot STT: API returned non-success', [
                'http_code'    => $httpCode,
                'latency_ms'   => $latencyMs,
                'bytes_in'     => $bytesIn,
                'body_excerpt' => $bodyExcerpt,
            ]);
            throw new SttException(sprintf('STT API returned HTTP %d', $httpCode));
        }

        $body    = (string) $response->getBody();
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !is_string($decoded['text'] ?? null)) {
            $this->logger->warning('Copilot STT: response missing text', [
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
            ]);
            throw new SttException('STT response missing text');
        }

        return new SttResult(
            text: trim($decoded['text']),
            modelId: $this->model,
            latencyMs: $latencyMs,
            audioBytesIn: $bytesIn,
        );
    }

    private function extensionForMimeType(string $mimeType): string
    {
        $base = strtolower(trim(explode(';', $mimeType, 2)[0]));
        return match ($base) {
            'audio/webm' => 'webm',
            'audio/ogg' => 'ogg',
            'audio/mp4', 'audio/m4a', 'audio/x-m4a' => 'm4a',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/wav', 'audio/x-wav', 'audio/wave' => 'wav',
            'audio/flac' => 'flac',
            default => 'webm',
        };
    }
}
