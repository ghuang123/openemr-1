<?php

/**
 * PineconeClientTest - request-shape and error handling tests for Pinecone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval\Pinecone;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeException;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeTimeoutException;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\SpyObservabilityService;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Spec requires exact Phase 1 test names.
final class PineconeClientTest extends TestCase
{
    public function test_embed_query_returns_1024_dim_vector(): void
    {
        $vector = self::vector(1024);
        $client = self::clientWithResponses([
            self::response(200, json_encode(['data' => [['values' => $vector]]], JSON_THROW_ON_ERROR)),
        ]);

        $actual = $client->embed('HbA1c target for diabetes', 'query');

        self::assertCount(1024, $actual);
        self::assertSame($vector[0], $actual[0]);
        self::assertSame($vector[1023], $actual[1023]);
    }

    public function test_embed_includes_X_Pinecone_API_Version_2024_10_header(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode(['data' => [['values' => self::vector(1024)]]], JSON_THROW_ON_ERROR)),
        ]);

        $client->embed('metformin safety', 'query');

        self::assertSame('2024-10', $requests[0]['headers']['X-Pinecone-API-Version'] ?? null);
    }

    public function test_embed_uses_input_type_query_for_queries(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode(['data' => [['values' => self::vector(1024)]]], JSON_THROW_ON_ERROR)),
        ]);

        $client->embed('latest A1c', 'query');

        $parameters = $requests[0]['payload']['parameters'] ?? null;
        self::assertIsArray($parameters);
        self::assertSame('query', $parameters['input_type'] ?? null);
    }

    public function test_embed_uses_input_type_passage_for_storage(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode(['data' => [['values' => self::vector(1024)]]], JSON_THROW_ON_ERROR)),
        ]);

        $client->embed('ADA metformin first line passage', 'passage');

        $parameters = $requests[0]['payload']['parameters'] ?? null;
        self::assertIsArray($parameters);
        self::assertSame('passage', $parameters['input_type'] ?? null);
    }

    public function test_upsert_serializes_vectors_with_metadata(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode(['upsertedCount' => 1], JSON_THROW_ON_ERROR)),
        ]);

        $client->upsert('guidelines', [[
            'id' => 'gl-12',
            'values' => [0.1, 0.2],
            'metadata' => ['source_doc' => 'ADA', 'page_or_section' => 'p47'],
        ]]);

        $vectors = $requests[0]['payload']['vectors'] ?? null;
        self::assertIsArray($vectors);
        $firstVector = $vectors[0] ?? null;
        self::assertIsArray($firstVector);
        $metadata = $firstVector['metadata'] ?? null;
        self::assertIsArray($metadata);

        self::assertSame('gl-12', $firstVector['id'] ?? null);
        self::assertSame([0.1, 0.2], $firstVector['values'] ?? null);
        self::assertSame('ADA', $metadata['source_doc'] ?? null);
    }

    public function test_upsert_passes_namespace(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode(['upsertedCount' => 1], JSON_THROW_ON_ERROR)),
        ]);

        $client->upsert('pid-7', [[
            'id' => 'pf-7-10',
            'values' => [0.1],
            'metadata' => ['pid' => 7],
        ]]);

        self::assertSame('pid-7', $requests[0]['payload']['namespace'] ?? null);
    }

    public function test_query_namespace_isolation_works(): void
    {
        $requests = [];
        $client = self::clientCapturingRequests($requests, [
            self::response(200, json_encode([
                'matches' => [[
                    'id' => 'pf-7-10',
                    'score' => 0.82,
                    'metadata' => ['pid' => 7],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $matches = $client->query('pid-7', [0.1, 0.2], 10);

        self::assertSame('pid-7', $requests[0]['payload']['namespace'] ?? null);
        self::assertSame('pf-7-10', $matches[0]['id']);
        self::assertSame(7, $matches[0]['metadata']['pid']);
    }

    public function test_query_returns_empty_when_no_matches(): void
    {
        $client = self::clientWithResponses([
            self::response(200, json_encode(['matches' => []], JSON_THROW_ON_ERROR)),
        ]);

        self::assertSame([], $client->query('guidelines', [0.1], 3));
    }

    public function test_http_5xx_throws_PineconeException(): void
    {
        $client = self::clientWithResponses([
            self::response(503, '{"error":"temporarily unavailable"}'),
        ]);

        $this->expectException(PineconeException::class);
        $this->expectExceptionMessage('503');

        $client->query('guidelines', [0.1], 3);
    }

    public function test_http_429_includes_retry_after_in_exception(): void
    {
        $client = self::clientWithResponses([
            self::response(429, '{"error":"rate limited"}', ['Retry-After' => '17']),
        ]);

        try {
            $client->embed('rate limited query', 'query');
            self::fail('Expected PineconeException');
        } catch (PineconeException $e) {
            self::assertSame(429, $e->statusCode());
            self::assertSame('17', $e->retryAfter());
            self::assertStringContainsString('rate limited', $e->responseBody());
        }
    }

    public function test_network_timeout_throws_PineconeTimeoutException(): void
    {
        $client = new PineconeClient(
            apiKey: 'pcsk_test',
            indexHost: 'example-index.svc.test.pinecone.io',
            logger: new NullLogger(),
            clock: self::clock(),
            observability: new SpyObservabilityService(),
            transport: static function (): array {
                throw new PineconeTimeoutException('Pinecone request timed out');
            },
        );

        $this->expectException(PineconeTimeoutException::class);

        $client->query('guidelines', [0.1], 3);
    }

    public function test_observability_trace_wraps_each_method_with_spec_span_names(): void
    {
        $observability = new SpyObservabilityService();
        $client = self::clientWithResponses([
            self::response(200, json_encode(['data' => [['values' => self::vector(1024)]]], JSON_THROW_ON_ERROR)),
            self::response(200, json_encode(['upsertedCount' => 1], JSON_THROW_ON_ERROR)),
            self::response(200, json_encode(['matches' => []], JSON_THROW_ON_ERROR)),
        ], $observability);

        $client->embed('query', 'query');
        $client->upsert('guidelines', [[
            'id' => 'gl-1',
            'values' => [0.1],
            'metadata' => ['source_doc' => 'ADA'],
        ]]);
        $client->query('guidelines', [0.1], 3);

        self::assertSame(
            ['w2.retriever.embed_query', 'w2.pinecone.upsert', 'w2.retriever.query_guidelines'],
            array_map(static fn ($span): string => $span->name, $observability->spans()),
        );
    }

    public function test_query_patient_namespace_uses_patient_query_span_name(): void
    {
        $observability = new SpyObservabilityService();
        $client = self::clientWithResponses([
            self::response(200, json_encode(['matches' => []], JSON_THROW_ON_ERROR)),
        ], $observability);

        $client->query('pid-37', [0.1], 3);

        self::assertSame('w2.retriever.query_patient', $observability->spans()[0]->name);
    }

    /**
     * @param list<array{status:int, body:string, headers:array<string,string>}> $responses
     */
    private static function clientWithResponses(
        array $responses,
        ?SpyObservabilityService $observability = null,
    ): PineconeClient {
        $requests = [];
        return self::clientCapturingRequests($requests, $responses, $observability);
    }

    /**
     * @param list<array{
     *     method: string,
     *     url: string,
     *     headers: array<string,string>,
     *     payload: array<string,mixed>
     * }> $requests
     * @param list<array{status:int, body:string, headers:array<string,string>}> $responses
     */
    private static function clientCapturingRequests(
        array &$requests,
        array $responses,
        ?SpyObservabilityService $observability = null,
    ): PineconeClient {
        $queue = $responses;

        return new PineconeClient(
            apiKey: 'pcsk_test',
            indexHost: 'example-index.svc.test.pinecone.io',
            logger: new NullLogger(),
            clock: self::clock(),
            observability: $observability ?? new SpyObservabilityService(),
            transport: static function (
                string $method,
                string $url,
                array $headers,
                array $payload,
                int $connectTimeoutSeconds,
                int $readTimeoutSeconds,
            ) use (
                &$requests,
                &$queue,
            ): array {
                $requests[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'payload' => $payload,
                    'connect_timeout' => $connectTimeoutSeconds,
                    'read_timeout' => $readTimeoutSeconds,
                ];

                $response = array_shift($queue);
                if ($response === null) {
                    throw new \RuntimeException('No fake Pinecone response queued');
                }
                return $response;
            },
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private static function response(int $status, string $body, array $headers = []): array
    {
        return [
            'status' => $status,
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /**
     * @return list<float>
     */
    private static function vector(int $dimensions): array
    {
        $values = [];
        for ($i = 0; $i < $dimensions; $i++) {
            $values[] = $i / 1000.0;
        }
        return $values;
    }

    private static function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-07T00:00:00+00:00');
            }
        };
    }
}
