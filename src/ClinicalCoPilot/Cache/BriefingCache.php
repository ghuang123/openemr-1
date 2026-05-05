<?php

/**
 * BriefingCache — database-backed cache for LLM-generated briefings.
 *
 * Keyed by (pid, evidence_hash, prompt_version). A cache hit returns the
 * stored BriefingResponse payload without calling the LLM again. Stale
 * entries are pruned lazily on each write.
 *
 * The evidence hash is computed from clinically stable fields; it changes
 * whenever medications, allergies, problems, vitals, reminders, or encounters
 * change, ensuring cache invalidation without polling.
 *
 * TTL defaults:
 *  - Normal briefing: 60 minutes
 *  - Thin-evidence / CannotAnswer result: 15 minutes (short because chart
 *    can be updated quickly before the appointment)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class BriefingCache implements BriefingCacheFreshnessProbe
{
    private const TABLE = 'copilot_briefing_cache';
    private const EXTRACTED_FACTS_TABLE = 'copilot_extracted_facts';
    private const DEFAULT_TTL_SECONDS = 3600;
    private const THIN_EVIDENCE_TTL_SECONDS = 900;

    private static bool $tableReady = false;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Augments an EvidenceBundle-derived hash with a digest of the patient's
     * `copilot_extracted_facts` rows. The W2 ingestion pipeline persists one
     * row per uploaded document, keyed by SHA-256 of the bytes; mixing those
     * hashes into the cache key guarantees that adding a new document
     * invalidates the W1 briefing cache automatically — even when call sites
     * compute the bundle hash before the extracted-facts adapter has wrapped
     * it (defensive contract).
     *
     * The augmented hash is `sha256(baseEvidenceHash || sha256(GROUP_CONCAT(pdf_hash)))`.
     * On DB read failure or no extracted rows, the base hash is returned
     * unchanged — extracted-facts mixing must NEVER block briefing reads.
     */
    public function augmentEvidenceHashWithExtractedFacts(int $pid, string $baseEvidenceHash): string
    {
        $extractedDigest = $this->extractedFactsDigest($pid);
        if ($extractedDigest === '') {
            return $baseEvidenceHash;
        }
        return hash('sha256', $baseEvidenceHash . '|' . $extractedDigest);
    }

    /**
     * Returns a sha256 over the `pdf_hash` values for this patient's
     * extracted-facts rows (newest-first), or '' on miss/error.
     */
    private function extractedFactsDigest(int $pid): string
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT pdf_hash FROM ' . self::EXTRACTED_FACTS_TABLE
                . ' WHERE pid = ?'
                . ' ORDER BY extracted_at DESC, id DESC',
                [$pid],
                noLog: true,
            );
        } catch (\RuntimeException $e) {
            $this->logger->warning(
                'ClinicalCoPilot: extracted-facts cache-key augmentation skipped',
                ['exception' => $e],
            );
            return '';
        }

        if ($rows === []) {
            return '';
        }

        $hashes = [];
        foreach ($rows as $row) {
            $hash = $row['pdf_hash'] ?? null;
            if (is_string($hash) && $hash !== '') {
                $hashes[] = $hash;
            }
        }
        if ($hashes === []) {
            return '';
        }
        return hash('sha256', implode(',', $hashes));
    }

    /**
     * Returns the cached briefing payload, or null on cache miss / error.
     *
     * @return array<string, mixed>|null Deserialized BriefingResponse::toArray() payload.
     */
    public function get(int $pid, string $evidenceHash, string $promptVersion): ?array
    {
        if (!$this->ensureTable()) {
            return null;
        }

        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT briefing_json FROM ' . self::TABLE
                . ' WHERE pid = ? AND evidence_hash = ? AND prompt_version = ?'
                . ' AND expires_at > UTC_TIMESTAMP()',
                [$pid, $evidenceHash, $promptVersion],
                noLog: true,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ClinicalCoPilot: cache read failed', ['exception' => $e]);
            return null;
        }

        if (count($rows) === 0) {
            return null;
        }

        $json = $rows[0]['briefing_json'] ?? '';
        if (!is_string($json) || $json === '') {
            return null;
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($json, true);
        return is_array($payload) ? $payload : null;
    }

    /**
     * Cheap existence check used by the pre-warmer: returns true when at
     * least one unexpired cache row exists for the given pid, regardless
     * of evidence hash or prompt version. Skips the prewarm when the
     * doctor's first panel-open would already hit cache.
     *
     * Soft signal only — a stale-by-evidence-hash hit will still cache-miss
     * inside CoPilotService and incur the full LLM cost. The prewarmer
     * still runs the full path on a true cache-by-hash miss; this method
     * just avoids burning an LLM call when we already have something fresh.
     */
    public function hasFreshEntryForPid(int $pid): bool
    {
        if (!$this->ensureTable()) {
            return false;
        }

        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT 1 FROM ' . self::TABLE
                . ' WHERE pid = ? AND expires_at > UTC_TIMESTAMP() LIMIT 1',
                [$pid],
                noLog: true,
            );
        } catch (\RuntimeException $e) {
            // QueryUtils throws SqlQueryException (extends \RuntimeException)
            // on every DB-side failure; narrowing the catch satisfies the
            // ForbiddenCatchTypeRule without expanding the baseline.
            $this->logger->warning('ClinicalCoPilot: cache freshness probe failed', ['exception' => $e]);
            return false;
        }

        return count($rows) > 0;
    }

    /**
     * Stores a briefing payload for the given key.
     *
     * @param array<string, mixed> $payload BriefingResponse::toArray() result.
     */
    public function put(
        int $pid,
        string $evidenceHash,
        string $promptVersion,
        array $payload,
        bool $isThinEvidence = false,
    ): void {
        if (!$this->ensureTable()) {
            return;
        }

        $json = json_encode($payload);
        if ($json === false) {
            return;
        }

        $ttl = $isThinEvidence ? self::THIN_EVIDENCE_TTL_SECONDS : self::DEFAULT_TTL_SECONDS;

        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO ' . self::TABLE
                . ' (pid, evidence_hash, prompt_version, briefing_json, expires_at)'
                . ' VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))'
                . ' ON DUPLICATE KEY UPDATE'
                . '   briefing_json = VALUES(briefing_json),'
                . '   expires_at    = VALUES(expires_at)',
                [$pid, $evidenceHash, $promptVersion, $json, $ttl],
            );
            // Prune expired rows lazily (low-cost: one delete on write).
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM ' . self::TABLE . ' WHERE expires_at <= UTC_TIMESTAMP()',
                [],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ClinicalCoPilot: cache write failed', ['exception' => $e]);
        }
    }

    /**
     * Creates the cache table if it does not yet exist.
     * Returns false (and disables cache) if table creation fails.
     */
    private function ensureTable(): bool
    {
        if (self::$tableReady) {
            return true;
        }

        try {
            QueryUtils::sqlStatementThrowException(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
                . '  pid            BIGINT       NOT NULL,'
                . '  evidence_hash  VARCHAR(64)  NOT NULL,'
                . '  prompt_version VARCHAR(20)  NOT NULL,'
                . '  briefing_json  MEDIUMTEXT   NOT NULL,'
                . '  expires_at     DATETIME     NOT NULL,'
                . '  PRIMARY KEY (pid, evidence_hash, prompt_version),'
                . '  INDEX idx_expires (expires_at)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
                [],
            );
            self::$tableReady = true;
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('ClinicalCoPilot: cache table init failed', ['exception' => $e]);
            return false;
        }
    }
}
