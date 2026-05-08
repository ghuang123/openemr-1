<?php

/**
 * W2SupervisorFactory - shared construction for W2 AJAX supervisor paths.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCache;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticAdapter;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\AnthropicRerankerClientAdapter;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\BM25Retriever;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\DenseRetrieverInterface;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\PineconeRetriever;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\RRFFuser;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\CoPilotSynthesizerAdapter;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class W2SupervisorFactory
{
    /**
     * @param list<array<string, mixed>>|null $guidelineRows Test override for the DB guideline corpus.
     */
    public function __construct(
        private LoggerInterface $logger,
        private ObservabilityServiceInterface $observability,
        private string $anthropicApiKey,
        private string $llmModel,
        private string $llmBaseUrl,
        private string $schemaDir,
        private ?array $guidelineRows = null,
        private ?string $pineconeApiKey = null,
        private ?string $pineconeIndexHost = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function build(): CoPilotW2Supervisor
    {
        $haikuClient = new AnthropicRerankerClientAdapter(
            new AnthropicClient($this->anthropicApiKey, $this->logger, 'claude-haiku-4-5', $this->llmBaseUrl)
        );

        $dense = $this->buildDenseRetriever();
        $retrieverWorker = new EvidenceRetrieverWorker(
            bm25: new BM25Retriever($this->bm25Corpus()),
            reranker: new HaikuReranker($haikuClient, $this->logger, $this->observability),
            logger: $this->logger,
            dense: $dense,
            fuser: $dense !== null ? new RRFFuser() : null,
        );

        return new CoPilotW2Supervisor(
            extractor: new IntakeExtractorAdapter($this->buildExtractor()),
            retriever: new EvidenceRetrieverAdapter($retrieverWorker, $this->observability),
            synthesizer: new CoPilotSynthesizerAdapter(
                new AnthropicClient($this->anthropicApiKey, $this->logger, $this->llmModel, $this->llmBaseUrl),
                $this->logger,
            ),
            observability: $this->observability,
            logger: $this->logger,
            clock: $this->clock(),
            critic: new CriticAdapter(
                new PostGenerationValidator($this->logger),
                $this->logger,
            ),
        );
    }

    public function buildExtractor(): IntakeExtractor
    {
        return new IntakeExtractor(
            anthropic: new AnthropicClient($this->anthropicApiKey, $this->logger, $this->llmModel, $this->llmBaseUrl),
            schemaLoader: new SchemaLoader($this->schemaDir),
            validator: new JsonSchemaValidator(),
            cache: new ExtractionCache($this->logger),
            logger: $this->logger,
        );
    }

    public static function hasAbnormalChartLabs(?VerifiedBundle $verifiedBundle): bool
    {
        if ($verifiedBundle === null) {
            return false;
        }

        foreach ($verifiedBundle->evidence->labs as $lab) {
            $abnormal = $lab['abnormal'] ?? null;
            if (is_string($abnormal) && trim($abnormal) !== '') {
                return true;
            }
        }

        return false;
    }

    private function buildDenseRetriever(): ?DenseRetrieverInterface
    {
        $apiKey = trim($this->pineconeApiKey ?? self::envString('PINECONE_API_KEY'));
        $indexHost = trim($this->pineconeIndexHost ?? self::envString('PINECONE_INDEX_HOST'));
        if ($apiKey === '' || $indexHost === '') {
            return null;
        }

        return new PineconeRetriever(
            new PineconeClient(
                apiKey: $apiKey,
                indexHost: $indexHost,
                logger: $this->logger,
                clock: $this->clock(),
                observability: $this->observability,
            ),
            $this->logger,
        );
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private function bm25Corpus(): array
    {
        $corpus = [];
        foreach ($this->loadGuidelineRows() as $row) {
            $corpus[] = [
                'id' => self::rowInt($row, 'id'),
                'chunk_text' => self::rowString($row, 'chunk_text'),
                'source_doc' => self::rowString($row, 'source_doc'),
                'page_or_section' => self::rowString($row, 'page_or_section'),
            ];
        }

        return array_values(array_filter(
            $corpus,
            static fn (array $row): bool => $row['id'] > 0
                && $row['chunk_text'] !== ''
                && $row['source_doc'] !== ''
                && $row['page_or_section'] !== '',
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadGuidelineRows(): array
    {
        if ($this->guidelineRows !== null) {
            return $this->guidelineRows;
        }

        $rows = QueryUtils::fetchRecords(
            'SELECT id, chunk_text, source_doc, page_or_section FROM copilot_guideline_chunks',
            [],
        );
        if ($rows === []) {
            $this->logger->warning(
                'ClinicalCoPilot W2: guideline corpus is empty; W2 retrieval will return no chunks.'
            );
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        return $rows;
    }

    private static function envString(string $name): string
    {
        $value = getenv($name);
        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_scalar($value) ? (string) $value : '';
    }

    private function clock(): ClockInterface
    {
        return $this->clock ?? new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        };
    }
}
