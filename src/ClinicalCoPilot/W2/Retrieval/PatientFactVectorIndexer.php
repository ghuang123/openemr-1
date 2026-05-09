<?php

/**
 * PatientFactVectorIndexer — live Pinecone upsert for approved PDF facts.
 *
 * The SQL extraction cache remains the source of truth. This indexer is a
 * best-effort acceleration layer for W2 dense retrieval: after a document has
 * passed the patient-identity approval gate, each extracted fact is embedded as
 * a passage and upserted into that patient's `pid-{n}` namespace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class PatientFactVectorIndexer
{
    public function __construct(
        private readonly PineconeClient $pinecone,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function fromEnvironment(
        LoggerInterface $logger,
        ?ObservabilityServiceInterface $observability = null,
    ): ?self {
        $apiKey = trim((string) getenv('PINECONE_API_KEY'));
        $indexHost = trim((string) getenv('PINECONE_INDEX_HOST'));
        if ($apiKey === '' || $indexHost === '') {
            return null;
        }

        return new self(
            new PineconeClient(
                apiKey: $apiKey,
                indexHost: $indexHost,
                logger: $logger,
                clock: new class implements ClockInterface {
                    public function now(): \DateTimeImmutable
                    {
                        return new \DateTimeImmutable();
                    }
                },
                observability: $observability ?? new NullObservabilityService(),
            ),
            $logger,
        );
    }

    /**
     * @return int Number of fact vectors upserted.
     */
    public function upsertApprovedFacts(ExtractedFacts $facts, int $pid): int
    {
        if ($pid <= 0 || $facts->documentId <= 0) {
            return 0;
        }

        $factRows = $this->factsFromExtraction($facts, $pid);
        if ($factRows === []) {
            return 0;
        }

        $vectors = [];
        foreach ($factRows as $fact) {
            $vectors[] = [
                'id'       => $fact['id'],
                'values'   => $this->pinecone->embed($fact['text'], 'passage'),
                'metadata' => $fact['metadata'],
            ];
        }

        $namespace = 'pid-' . $pid;
        $this->pinecone->upsert($namespace, $vectors);

        $this->logger->info('W2: patient facts indexed for retrieval', [
            'pid_hash' => substr(hash('sha256', (string) $pid), 0, 12),
            'doc_id'   => $facts->documentId,
            'doc_type' => $facts->docType,
            'count'    => count($vectors),
        ]);

        return count($vectors);
    }

    /**
     * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
     */
    private function factsFromExtraction(ExtractedFacts $facts, int $pid): array
    {
        $observedAt = $this->observedAt($facts);
        if ($facts->docType === ExtractedFacts::DOC_TYPE_LAB_PDF) {
            return $this->labFacts($facts, $pid, $observedAt);
        }
        if ($facts->docType === ExtractedFacts::DOC_TYPE_INTAKE_FORM) {
            return $this->intakeFacts($facts, $pid, $observedAt);
        }
        return [];
    }

    /**
     * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
     */
    private function labFacts(ExtractedFacts $facts, int $pid, string $observedAt): array
    {
        $rows = [];
        foreach ($facts->labTests() as $index => $test) {
            $name = self::scalar($test['test_name'] ?? '');
            $value = self::scalar($test['value'] ?? '');
            if ($name === '' && $value === '') {
                continue;
            }
            $unit = self::scalar($test['unit'] ?? '');
            $flag = strtoupper(self::scalar($test['abnormal_flag'] ?? ''));
            $text = trim(sprintf(
                'Lab %s value %s %s observed %s reference %s abnormal_flag %s document %d',
                $name,
                $value,
                $unit,
                $observedAt,
                self::scalar($test['reference_range'] ?? ''),
                $flag,
                $facts->documentId,
            ));
            $rows[] = $this->fact(
                $pid,
                $facts,
                'test-' . ((int) $index + 1),
                self::scalar($test['loinc_code'] ?? ''),
                $value,
                $unit,
                $observedAt,
                $flag !== '' && $flag !== 'N',
                $text,
            );
        }
        return $rows;
    }

    /**
     * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
     */
    private function intakeFacts(ExtractedFacts $facts, int $pid, string $observedAt): array
    {
        $rows = [];
        $payload = $facts->payload;

        $chiefConcern = '';
        if (is_array($payload['chief_concern'] ?? null)) {
            $chiefConcern = self::scalar($payload['chief_concern']['text'] ?? '');
        }
        if ($chiefConcern !== '') {
            $rows[] = $this->fact($pid, $facts, 'chief-concern', '', $chiefConcern, '', $observedAt, false, 'Chief concern: ' . $chiefConcern);
        }

        foreach (self::listRows($payload['current_medications'] ?? null) as $index => $med) {
            $name = self::scalar($med['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $value = trim($name . ' ' . self::scalar($med['dose'] ?? '') . ' ' . self::scalar($med['route_frequency'] ?? ''));
            $rows[] = $this->fact($pid, $facts, 'med-' . ($index + 1), self::scalar($med['rxnorm_code'] ?? ''), $value, '', $observedAt, false, 'Medication: ' . $value);
        }

        foreach (self::listRows($payload['allergies'] ?? null) as $index => $allergy) {
            $substance = self::scalar($allergy['substance'] ?? '');
            if ($substance === '') {
                continue;
            }
            $value = trim($substance . ' ' . self::scalar($allergy['reaction'] ?? '') . ' severity ' . self::scalar($allergy['severity'] ?? ''));
            $rows[] = $this->fact($pid, $facts, 'allergy-' . ($index + 1), '', $value, '', $observedAt, true, 'Allergy: ' . $value);
        }

        foreach (self::listRows($payload['active_problems'] ?? null) as $index => $problem) {
            $condition = self::scalar($problem['condition'] ?? '');
            if ($condition === '') {
                continue;
            }
            $value = trim($condition . ' ' . self::scalar($problem['status'] ?? ''));
            $rows[] = $this->fact($pid, $facts, 'problem-' . ($index + 1), self::scalar($problem['icd10_code'] ?? ''), $value, '', $observedAt, false, 'Problem: ' . $value);
        }

        foreach (self::listRows($payload['family_history'] ?? null) as $index => $history) {
            $condition = self::scalar($history['condition'] ?? '');
            if ($condition === '') {
                continue;
            }
            $value = trim(self::scalar($history['relation'] ?? '') . ' ' . $condition . ' ' . self::scalar($history['status'] ?? ''));
            $rows[] = $this->fact($pid, $facts, 'family-history-' . ($index + 1), '', $value, '', $observedAt, false, 'Family history: ' . $value);
        }

        return $rows;
    }

    /**
     * @return array{id:string,text:string,metadata:array<string,mixed>}
     */
    private function fact(
        int $pid,
        ExtractedFacts $facts,
        string $factSuffix,
        string $code,
        string $value,
        string $unit,
        string $observedAt,
        bool $abnormal,
        string $text,
    ): array {
        $factId = $facts->documentId . '-' . $factSuffix;
        return [
            'id'       => 'pf-' . $pid . '-' . $factId,
            'text'     => $text,
            'metadata' => [
                'pid'         => $pid,
                'doc_id'      => $facts->documentId,
                'doc_type'    => $facts->docType,
                'fact_id'     => $factId,
                'code'        => $code,
                'value'       => $value,
                'unit'        => $unit,
                'observed_at' => $observedAt,
                'abnormal'    => $abnormal,
                'text'        => $text,
            ],
        ];
    }

    private function observedAt(ExtractedFacts $facts): string
    {
        $payload = $facts->payload;
        if (is_array($payload['specimen'] ?? null) && is_string($payload['specimen']['collected_date'] ?? null)) {
            return $payload['specimen']['collected_date'];
        }
        if (is_array($payload['extraction_metadata'] ?? null) && is_string($payload['extraction_metadata']['extracted_at'] ?? null)) {
            return $payload['extraction_metadata']['extracted_at'];
        }
        return $facts->extractedAt->format(\DateTimeInterface::ATOM);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listRows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        return '';
    }
}
