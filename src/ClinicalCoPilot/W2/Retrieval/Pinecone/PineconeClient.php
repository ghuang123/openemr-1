<?php

/**
 * PineconeClient - HTTP wrapper for Pinecone inference and vector APIs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * @phpstan-type PineconeHeaders array<string, string>
 * @phpstan-type PineconePayload array<string, mixed>
 * @phpstan-type PineconeTransportResponse array{status:int, body:string, headers:PineconeHeaders}
 */
final class PineconeClient
{
    private const API_VERSION = '2024-10';
    private const EMBED_MODEL = 'llama-text-embed-v2';
    private const EMBED_URL = 'https://api.pinecone.io/embed';
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const READ_TIMEOUT_SECONDS = 30;

    /** @var \Closure(string, string, PineconeHeaders, PineconePayload, int, int): PineconeTransportResponse|null */
    private readonly ?\Closure $transport;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $indexHost,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly ObservabilityServiceInterface $observability,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * @return list<float>
     */
    public function embed(string $text, string $inputType): array
    {
        $traced = $this->observability->trace(
            self::embedSpanName($inputType),
            function () use ($text, $inputType): array {
                $trimmedInputType = trim($inputType);
                if (!in_array($trimmedInputType, ['query', 'passage'], true)) {
                    throw new \DomainException('PineconeClient: inputType must be query or passage');
                }

                $decoded = $this->postJson(self::EMBED_URL, [
                    'model'      => self::EMBED_MODEL,
                    'inputs'     => [['text' => $text]],
                    'parameters' => [
                        'input_type' => $trimmedInputType,
                        'truncate'   => 'END',
                    ],
                ]);

                $data = $decoded['data'] ?? null;
                if (!is_array($data)) {
                    throw new PineconeException(
                        'Pinecone embed response missing data array',
                        0,
                        json_encode($decoded, JSON_THROW_ON_ERROR),
                    );
                }
                $firstEmbedding = $data[0] ?? null;
                if (!is_array($firstEmbedding)) {
                    throw new PineconeException(
                        'Pinecone embed response missing data[0]',
                        0,
                        json_encode($decoded, JSON_THROW_ON_ERROR),
                    );
                }
                $values = $firstEmbedding['values'] ?? null;
                if (!is_array($values)) {
                    throw new PineconeException(
                        'Pinecone embed response missing data[0].values',
                        0,
                        json_encode($decoded, JSON_THROW_ON_ERROR),
                    );
                }

                $vector = [];
                foreach ($values as $value) {
                    if (!is_numeric($value)) {
                        throw new PineconeException('Pinecone embed response contained a non-numeric value');
                    }
                    $vector[] = (float) $value;
                }

                return $vector;
            },
            [
                'openemr.copilot.w2.pinecone.operation'  => 'embed',
                'openemr.copilot.w2.pinecone.input_type' => $inputType,
                'openemr.copilot.w2.pinecone.started_at' => $this->clock->now()->getTimestamp(),
                'openemr.copilot.w2.retrieval.embed_cost_usd' => 0.0,
            ],
        );
        assert(is_array($traced));
        /** @var list<float> $traced */
        return $traced;
    }

    /**
     * @param list<array{id:string, values:list<float>, metadata:array<string,mixed>}> $vectors
     */
    public function upsert(string $namespace, array $vectors): void
    {
        $this->observability->trace(
            'w2.pinecone.upsert',
            function () use ($namespace, $vectors): void {
                $this->postJson($this->dataPlaneUrl('/vectors/upsert'), [
                    'namespace' => $namespace,
                    'vectors'   => $vectors,
                ]);
            },
            [
                'openemr.copilot.w2.pinecone.operation' => 'upsert',
                'openemr.copilot.w2.pinecone.namespace' => $namespace,
                'openemr.copilot.w2.pinecone.count'     => count($vectors),
                'openemr.copilot.w2.pinecone.started_at' => $this->clock->now()->getTimestamp(),
            ],
        );
    }

    /**
     * @param list<float> $queryVector
     * @return list<array{id:string, score:float, metadata:array<string,mixed>}>
     */
    public function query(string $namespace, array $queryVector, int $topK): array
    {
        $traced = $this->observability->trace(
            self::querySpanName($namespace),
            function () use ($namespace, $queryVector, $topK): array {
                if ($topK <= 0) {
                    return [];
                }

                $decoded = $this->postJson($this->dataPlaneUrl('/query'), [
                    'namespace'       => $namespace,
                    'vector'          => $queryVector,
                    'topK'            => $topK,
                    'includeMetadata' => true,
                ]);

                $matches = $decoded['matches'] ?? [];
                if (!is_array($matches) || $matches === []) {
                    return [];
                }

                $out = [];
                foreach ($matches as $match) {
                    if (!is_array($match)) {
                        continue;
                    }
                    $id = $match['id'] ?? null;
                    $score = $match['score'] ?? null;
                    if (!is_string($id) || !is_numeric($score)) {
                        continue;
                    }
                    $metadata = $match['metadata'] ?? [];
                    $out[] = [
                        'id'       => $id,
                        'score'    => (float) $score,
                        'metadata' => is_array($metadata) ? $metadata : [],
                    ];
                }

                return $out;
            },
            [
                'openemr.copilot.w2.pinecone.operation' => 'query',
                'openemr.copilot.w2.pinecone.namespace' => $namespace,
                'openemr.copilot.w2.pinecone.top_k'     => $topK,
                'openemr.copilot.w2.pinecone.started_at' => $this->clock->now()->getTimestamp(),
            ],
        );
        assert(is_array($traced));
        /** @var list<array{id:string, score:float, metadata:array<string,mixed>}> $traced */
        return $traced;
    }

    private static function embedSpanName(string $inputType): string
    {
        return trim($inputType) === 'query'
            ? 'w2.retriever.embed_query'
            : 'w2.pinecone.embed_passage';
    }

    private static function querySpanName(string $namespace): string
    {
        if ($namespace === 'guidelines') {
            return 'w2.retriever.query_guidelines';
        }
        if (preg_match('/^pid-\d+$/', $namespace) === 1) {
            return 'w2.retriever.query_patient';
        }

        return 'w2.pinecone.query';
    }

    /**
     * @param PineconePayload $payload
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $payload): array
    {
        $response = $this->request('POST', $url, $payload);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $retryAfter = self::headerValue($response['headers'], 'Retry-After');
            $message = sprintf('Pinecone HTTP %d response from %s', $response['status'], $url);
            if ($retryAfter !== null) {
                $message .= sprintf(' (Retry-After: %s)', $retryAfter);
            }

            $this->logger->warning('PineconeClient: non-2xx response', [
                'status'      => $response['status'],
                'retry_after' => $retryAfter,
            ]);

            throw new PineconeException(
                $message,
                $response['status'],
                $response['body'],
                $retryAfter,
            );
        }

        if (trim($response['body']) === '') {
            return [];
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new PineconeException(
                'Pinecone response body was not valid JSON',
                $response['status'],
                $response['body'],
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param PineconePayload $payload
     * @return PineconeTransportResponse
     */
    private function request(string $method, string $url, array $payload): array
    {
        $headers = [
            'Api-Key'                => $this->apiKey,
            'Content-Type'           => 'application/json',
            'X-Pinecone-API-Version' => self::API_VERSION,
        ];

        try {
            if ($this->transport !== null) {
                $transport = $this->transport;
                $response = $transport(
                    $method,
                    $url,
                    $headers,
                    $payload,
                    self::CONNECT_TIMEOUT_SECONDS,
                    self::READ_TIMEOUT_SECONDS,
                );
                assert(is_array($response));
                /** @var PineconeTransportResponse $response */
                return $response;
            }

            return $this->curlRequest($method, $url, $headers, $payload);
        } catch (PineconeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PineconeException(
                'Pinecone transport failed: ' . $e->getMessage(),
                0,
                '',
                null,
                $e,
            );
        }
    }

    /**
     * @param PineconeHeaders $headers
     * @param PineconePayload $payload
     * @return PineconeTransportResponse
     */
    private function curlRequest(string $method, string $url, array $headers, array $payload): array
    {
        if ($method === '') {
            throw new \DomainException('PineconeClient: HTTP method must be non-empty');
        }
        /** @var non-empty-string $customRequest */
        $customRequest = $method;

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new PineconeException('Pinecone cURL init failed');
        }

        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_CUSTOMREQUEST  => $customRequest,
            CURLOPT_HEADER         => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::READ_TIMEOUT_SECONDS,
        ]);

        $raw = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($handle, CURLINFO_HEADER_SIZE);

        if ($raw === false) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new PineconeTimeoutException('Pinecone request timed out: ' . $error);
            }
            throw new PineconeException('Pinecone cURL error: ' . $error);
        }
        if (!is_string($raw)) {
            throw new PineconeException('Pinecone cURL returned an unexpected response type');
        }

        $rawHeaders = substr($raw, 0, $headerSize);
        $responseBody = substr($raw, $headerSize);

        return [
            'status'  => $status,
            'body'    => $responseBody,
            'headers' => self::parseHeaders($rawHeaders),
        ];
    }

    private function dataPlaneUrl(string $path): string
    {
        $host = trim($this->indexHost);
        $base = str_starts_with($host, 'http://') || str_starts_with($host, 'https://')
            ? $host
            : 'https://' . $host;

        return rtrim($base, '/') . $path;
    }

    /**
     * @return PineconeHeaders
     */
    private static function parseHeaders(string $rawHeaders): array
    {
        $headers = [];
        $lines = preg_split('/\r\n|\n|\r/', $rawHeaders);
        if ($lines === false) {
            return [];
        }
        foreach ($lines as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[trim($name)] = trim($value);
        }
        return $headers;
    }

    /**
     * @param PineconeHeaders $headers
     */
    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }
        return null;
    }
}
