<?php

/**
 * PineconeRetrieverTest - dense retrieval namespace and degradation tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeException;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\PineconeRetriever;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Spec requires exact Phase 3 test names.
final class PineconeRetrieverTest extends TestCase
{
    public function test_retrieveGuidelines_queries_guidelines_namespace(): void
    {
        $requests = [];
        $retriever = new PineconeRetriever(self::client($requests, [
            self::embedResponse(),
            self::queryResponse('gl-12', [
                'chunk_text'      => 'ADA A1c target text',
                'source_doc'      => 'ADA Standards',
                'page_or_section' => 'p47',
            ]),
        ]));

        $results = $retriever->retrieveGuidelines('a1c target', 5);

        self::assertSame('guidelines', $requests[1]['payload']['namespace'] ?? null);
        self::assertSame(12, $results[0]->chunkId);
        self::assertSame('ADA A1c target text', $results[0]->chunkText);
    }

    public function test_retrievePatientFacts_queries_pid_namespace_with_session_pid(): void
    {
        $requests = [];
        $retriever = new PineconeRetriever(self::client($requests, [
            self::embedResponse(),
            self::queryResponse('pf-37-8-test-1', [
                'pid'         => 37,
                'doc_id'      => 30007,
                'doc_type'    => 'lab_pdf',
                'fact_id'     => '8-test-1',
                'value'       => '238',
                'unit'        => 'mg/dL',
                'observed_at' => '2026-05-04',
                'abnormal'    => true,
                'text'        => 'Total cholesterol 238 mg/dL',
            ]),
        ]));

        $results = $retriever->retrievePatientFacts('lipids', 37, 10);

        self::assertSame('pid-37', $requests[1]['payload']['namespace'] ?? null);
        self::assertSame('Total cholesterol 238 mg/dL', $results[0]->chunkText);
        self::assertSame('patient_fact:30007', $results[0]->sourceDoc);
    }

    public function test_query_embedding_is_cached_within_single_call(): void
    {
        $requests = [];
        $retriever = new PineconeRetriever(self::client($requests, [
            self::embedResponse(),
            self::queryResponse('gl-1', [
                'chunk_text'      => 'Guideline text',
                'source_doc'      => 'ADA',
                'page_or_section' => 'p1',
            ]),
            self::queryResponse('pf-37-8-test-1', [
                'pid'      => 37,
                'doc_id'   => 30007,
                'doc_type' => 'lab_pdf',
                'fact_id'  => '8-test-1',
                'value'    => '238',
                'text'     => 'Total cholesterol 238',
            ]),
        ]));

        $retriever->retrieveGuidelines('same query', 5);
        $retriever->retrievePatientFacts('same query', 37, 5);

        $embedRequests = array_filter(
            $requests,
            static fn (array $request): bool => str_ends_with($request['url'], '/embed'),
        );
        self::assertCount(1, $embedRequests);
    }

    public function test_namespace_assertion_blocks_cross_patient_query(): void
    {
        $requests = [];
        $retriever = new PineconeRetriever(self::client($requests, []));

        $this->expectException(\DomainException::class);

        $retriever->retrievePatientFacts('lipids', 0, 10);
    }

    public function test_pinecone_5xx_returns_empty_list_and_logs_warning(): void
    {
        $requests = [];
        $logger = new class extends AbstractLogger {
            /** @var list<array{level:mixed,message:string,context:array<mixed>}> */
            private array $records = [];

            /**
             * @param mixed $level
             * @param string|\Stringable $message
             * @param array<mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level'   => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }

            public function hasWarningContaining(string $needle): bool
            {
                foreach ($this->records as $record) {
                    if ($record['level'] === 'warning' && str_contains($record['message'], $needle)) {
                        return true;
                    }
                }
                return false;
            }
        };
        $retriever = new PineconeRetriever(
            self::client($requests, [
                self::embedResponse(),
                self::response(503, '{"error":"unavailable"}'),
            ]),
            $logger,
        );

        self::assertSame([], $retriever->retrieveGuidelines('a1c target', 5));
        self::assertTrue($logger->hasWarningContaining('dense.degraded'));
    }

    /**
     * @param list<array{
     *     method:string,
     *     url:string,
     *     headers:array<string,string>,
     *     payload:array<string,mixed>
     * }> $requests
     * @param list<array{status:int, body:string, headers:array<string,string>}> $responses
     */
    private static function client(array &$requests, array $responses): PineconeClient
    {
        $queue = $responses;

        return new PineconeClient(
            apiKey:        'pcsk_test',
            indexHost:     'example-index.svc.test.pinecone.io',
            logger:        new \Psr\Log\NullLogger(),
            clock:         self::clock(),
            observability: new NullObservabilityService(),
            transport:     static function (
                string $method,
                string $url,
                array $headers,
                array $payload,
            ) use (
                &$requests,
                &$queue,
            ): array {
                $requests[] = [
                    'method'  => $method,
                    'url'     => $url,
                    'headers' => $headers,
                    'payload' => $payload,
                ];
                $response = array_shift($queue);
                if ($response === null) {
                    throw new PineconeException('No fake Pinecone response queued');
                }
                return $response;
            },
        );
    }

    /**
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private static function embedResponse(): array
    {
        return self::response(200, json_encode(['data' => [['values' => [0.1, 0.2]]]], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private static function queryResponse(string $id, array $metadata): array
    {
        return self::response(200, json_encode([
            'matches' => [[
                'id'       => $id,
                'score'    => 0.82,
                'metadata' => $metadata,
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{status:int, body:string, headers:array<string,string>}
     */
    private static function response(int $status, string $body): array
    {
        return [
            'status'  => $status,
            'body'    => $body,
            'headers' => [],
        ];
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
