<?php

/**
 * ExtractionCache — D14 cache for IntakeExtractor (lab PDF + intake form).
 *
 * Backed by the `copilot_extracted_facts` table; keyed by
 * `(pdf_hash, prompt_version, doc_type)`.
 *
 * Cost impact:
 *  - First extraction (cache miss): ~$0.025 Anthropic call
 *  - Every subsequent same-PDF call: $0
 *  - 50-case eval CI run after first green: ~$0
 *
 * Bumping {@see IntakeExtractor::PROMPT_VERSION} cleanly invalidates all entries.
 *
 * Cache miss latency: a single SQL lookup (target <50ms).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Cache;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class ExtractionCache implements ExtractionCacheInterface
{
    private const TABLE = 'copilot_extracted_facts';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns the cached ExtractedFacts, or null on cache miss / read error.
     *
     * On error this method logs and returns null so the caller falls through
     * to a live extraction — caching must never block the happy path.
     */
    public function get(string $pdfHash, string $promptVersion, string $docType): ?ExtractedFacts
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT extracted_json, model_id, document_id, fact_count, has_ambiguity, extracted_at'
                . ' FROM ' . self::TABLE
                . ' WHERE pdf_hash = ? AND prompt_version = ? AND doc_type = ?'
                . ' LIMIT 1',
                [$pdfHash, $promptVersion, $docType],
                noLog: true,
            );
        } catch (\RuntimeException $e) {
            // QueryUtils throws SqlQueryException (extends \RuntimeException) on every
            // DB-side failure; matches the BriefingCache narrowing pattern.
            $this->logger->warning('W2: extraction cache read failed', ['exception' => $e]);
            return null;
        }

        if (count($rows) === 0) {
            return null;
        }

        $row  = $rows[0];
        $json = is_string($row['extracted_json'] ?? null) ? (string) $row['extracted_json'] : '';
        if ($json === '') {
            return null;
        }

        /** @var mixed $payload */
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }
        /** @var array<string, mixed> $payload */

        $modelId       = is_string($row['model_id'] ?? null) ? (string) $row['model_id'] : 'unknown';
        $documentId    = is_numeric($row['document_id'] ?? null) ? (int) $row['document_id'] : 0;
        $factCount     = is_numeric($row['fact_count'] ?? null) ? (int) $row['fact_count'] : 0;
        $hasAmbiguity  = (bool) ($row['has_ambiguity'] ?? false);
        $extractedAtRaw = is_string($row['extracted_at'] ?? null) ? (string) $row['extracted_at'] : 'now';

        try {
            $extractedAt = new \DateTimeImmutable($extractedAtRaw, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            // \DateTimeImmutable throws \DateMalformedStringException (PHP 8.3+) which
            // extends \Exception. Catching \Exception narrows away \Error subclasses.
            $extractedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        return new ExtractedFacts(
            docType:       $docType,
            sourceDocHash: $pdfHash,
            documentId:    $documentId,
            payload:       $payload,
            promptVersion: $promptVersion,
            modelId:       $modelId,
            extractedAt:   $extractedAt,
            cacheHit:      true,
            inputTokens:   0,
            outputTokens:  0,
            latencyMs:     0.0,
            costUsd:       0.0,
            factCount:     $factCount,
            hasAmbiguity:  $hasAmbiguity,
        );
    }

    /**
     * Persists a freshly extracted payload. Idempotent: re-uploading the same PDF
     * with the same prompt version updates the existing row (ON DUPLICATE KEY).
     */
    public function put(ExtractedFacts $facts, int $pid): void
    {
        $json = json_encode($facts->payload);
        if ($json === false) {
            $this->logger->warning('W2: extraction cache write failed — payload not encodable');
            return;
        }

        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO ' . self::TABLE
                . ' (pdf_hash, prompt_version, doc_type, document_id, pid,'
                . '  extracted_json, model_id, input_tokens, output_tokens,'
                . '  cost_usd, fact_count, has_ambiguity, extracted_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
                . ' ON DUPLICATE KEY UPDATE'
                . '   document_id    = VALUES(document_id),'
                . '   pid            = VALUES(pid),'
                . '   extracted_json = VALUES(extracted_json),'
                . '   model_id       = VALUES(model_id),'
                . '   input_tokens   = VALUES(input_tokens),'
                . '   output_tokens  = VALUES(output_tokens),'
                . '   cost_usd       = VALUES(cost_usd),'
                . '   fact_count     = VALUES(fact_count),'
                . '   has_ambiguity  = VALUES(has_ambiguity),'
                . '   extracted_at   = UTC_TIMESTAMP()',
                [
                    $facts->sourceDocHash,
                    $facts->promptVersion,
                    $facts->docType,
                    $facts->documentId,
                    $pid,
                    $json,
                    $facts->modelId,
                    $facts->inputTokens,
                    $facts->outputTokens,
                    round($facts->costUsd, 6),
                    $facts->factCount,
                    $facts->hasAmbiguity ? 1 : 0,
                ],
            );
        } catch (\RuntimeException $e) {
            // QueryUtils throws SqlQueryException (extends \RuntimeException).
            $this->logger->warning('W2: extraction cache write failed', ['exception' => $e]);
        }
    }
}
