<?php

/**
 * PineconeRetriever - dense retrieval over guideline and patient namespaces.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class PineconeRetriever implements DenseRetrieverInterface
{
    /** @var array<string, list<float>> */
    private array $embeddingCache = [];

    public function __construct(
        private readonly PineconeClient $pinecone,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return list<RetrievalResult>
     */
    #[\Override]
    public function retrieveGuidelines(string $query, int $topN = 50): array
    {
        if (trim($query) === '' || $topN <= 0) {
            return [];
        }

        try {
            $vector = $this->embedQuery($query);
            $matches = $this->pinecone->query('guidelines', $vector, $topN);
        } catch (PineconeException $e) {
            $this->logger->warning('w2.retriever.dense.degraded', [
                'operation' => 'guidelines',
                'exception' => $e::class,
            ]);
            return [];
        }

        $results = [];
        foreach ($matches as $match) {
            $results[] = $this->guidelineResult($match);
        }
        return $results;
    }

    /**
     * @return list<RetrievalResult>
     */
    #[\Override]
    public function retrievePatientFacts(string $query, int $pid, int $topN = 10): array
    {
        if ($pid <= 0) {
            throw new \DomainException('PineconeRetriever: pid must be positive for patient-fact retrieval');
        }
        if (trim($query) === '' || $topN <= 0) {
            return [];
        }

        $namespace = 'pid-' . $pid;
        $this->assertPatientNamespace($namespace, $pid);

        try {
            $vector = $this->embedQuery($query);
            $matches = $this->pinecone->query($namespace, $vector, $topN);
        } catch (PineconeException $e) {
            $this->logger->warning('w2.retriever.dense.degraded', [
                'operation' => 'patient_facts',
                'exception' => $e::class,
            ]);
            return [];
        }

        $results = [];
        foreach ($matches as $match) {
            $results[] = $this->patientFactResult($match);
        }
        return $results;
    }

    /**
     * @return list<float>
     */
    private function embedQuery(string $query): array
    {
        $key = hash('sha256', $query . "\0query");
        if (!isset($this->embeddingCache[$key])) {
            $this->embeddingCache[$key] = $this->pinecone->embed($query, 'query');
        }
        return $this->embeddingCache[$key];
    }

    /**
     * @param array{id:string, score:float, metadata:array<string,mixed>} $match
     */
    private function guidelineResult(array $match): RetrievalResult
    {
        $metadata = $match['metadata'];
        $chunkText = self::metadataString($metadata, 'chunk_text');
        if ($chunkText === '') {
            $chunkText = self::metadataString($metadata, 'text');
        }
        if ($chunkText === '') {
            $chunkText = 'Dense guideline match ' . $match['id'];
        }

        $sourceDoc = self::metadataString($metadata, 'source_doc');
        $pageOrSection = self::metadataString($metadata, 'page_or_section');

        return new RetrievalResult(
            chunkId:       self::numericIdFromVectorId($match['id']),
            chunkText:     $chunkText,
            sourceDoc:     $sourceDoc !== '' ? $sourceDoc : 'guidelines',
            pageOrSection: $pageOrSection !== '' ? $pageOrSection : $match['id'],
            score:         $match['score'],
            denseScore:    $match['score'],
        );
    }

    /**
     * @param array{id:string, score:float, metadata:array<string,mixed>} $match
     */
    private function patientFactResult(array $match): RetrievalResult
    {
        $metadata = $match['metadata'];
        $factId = self::metadataString($metadata, 'fact_id');
        $docId = self::metadataString($metadata, 'doc_id');
        $text = self::metadataString($metadata, 'text');
        if ($text === '') {
            $text = trim(sprintf(
                'Patient fact %s value %s %s observed %s',
                $factId !== '' ? $factId : $match['id'],
                self::metadataString($metadata, 'value'),
                self::metadataString($metadata, 'unit'),
                self::metadataString($metadata, 'observed_at'),
            ));
        }

        return new RetrievalResult(
            chunkId:       self::numericIdFromVectorId($match['id']),
            chunkText:     $text !== '' ? $text : 'Dense patient fact match ' . $match['id'],
            sourceDoc:     $docId !== '' ? 'patient_fact:' . $docId : 'patient_fact',
            pageOrSection: $factId !== '' ? $factId : $match['id'],
            score:         $match['score'],
            denseScore:    $match['score'],
        );
    }

    private function assertPatientNamespace(string $namespace, int $sessionPid): void
    {
        $expected = 'pid-' . $sessionPid;
        if ($namespace !== $expected) {
            throw new \DomainException('PineconeRetriever: patient namespace must match session pid');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function metadataString(array $metadata, string $key): string
    {
        $value = $metadata[$key] ?? '';
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        return '';
    }

    private static function numericIdFromVectorId(string $vectorId): int
    {
        if (preg_match('/^gl-(\d+)$/', $vectorId, $matches) === 1) {
            return (int) $matches[1];
        }
        if (preg_match('/^pf-\d+-(\d+)/', $vectorId, $matches) === 1) {
            return (int) $matches[1];
        }

        return (int) sprintf('%u', crc32($vectorId));
    }
}
