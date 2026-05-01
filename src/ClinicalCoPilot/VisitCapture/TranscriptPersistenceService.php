<?php

/**
 * TranscriptPersistenceService — persists copilot session recordings and
 * transcript events to the copilot_session / copilot_transcript_event tables.
 *
 * All public methods catch Throwable internally and log; callers receive null
 * or empty-array on failure so the recording UX is never disrupted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\VisitCapture;

use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class TranscriptPersistenceService
{
    private const MAX_CONTENT_CHARS = 5000;

    private const VALID_EVENT_TYPES = ['interim', 'final', 'injected_test'];
    private const VALID_STATUSES    = ['active', 'completed', 'abandoned'];
    private const VALID_MODES       = ['transient', 'persisted'];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Creates a new copilot_session row and returns the new UUID.
     * Returns null on error.
     */
    public function startSession(
        int $pid,
        int $userId,
        string $workflowSessionId,
        string $mode,
    ): ?string {
        if (!$this->isValidMode($mode)) {
            $this->logger->warning('TranscriptPersistenceService: invalid mode', ['mode' => $mode]);
            return null;
        }

        try {
            $id  = $this->generateUuid();
            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_session'
                . ' (id, pid, user_id, workflow_session_id, started_at_utc, mode, status)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $pid, $userId, $workflowSessionId, $now, $mode, 'active'],
            );
            return $id;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: startSession failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Appends one transcript event to an existing session.
     */
    public function recordEvent(
        string $sessionId,
        string $eventType,
        string $content,
        string $sourceTimestamp,
        int $chunkSeq,
    ): void {
        if (!$this->isValidEventType($eventType)) {
            $this->logger->warning('TranscriptPersistenceService: invalid event_type', ['event_type' => $eventType]);
            return;
        }

        try {
            $safeContent = $this->truncateContent($content);
            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_event'
                . ' (session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$sessionId, $eventType, $safeContent, $sourceTimestamp, $chunkSeq, $now],
            );
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: recordEvent failed', ['exception' => $e]);
        }
    }

    /**
     * Marks a session as completed or abandoned, sets ended_at_utc.
     */
    public function closeSession(string $sessionId, string $status): void
    {
        if (!$this->isValidStatus($status)) {
            $this->logger->warning('TranscriptPersistenceService: invalid status', ['status' => $status]);
            return;
        }

        try {
            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'UPDATE copilot_session SET status = ?, ended_at_utc = ?, updated_at_utc = ? WHERE id = ?',
                [$status, $now, $now, $sessionId],
            );
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: closeSession failed', ['exception' => $e]);
        }
    }

    /**
     * Returns all transcript events for a session, ordered by chunk_seq.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSessionTranscript(string $sessionId): array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT id, session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc'
                . ' FROM copilot_transcript_event'
                . ' WHERE session_id = ?'
                . ' ORDER BY chunk_seq ASC, id ASC',
                [$sessionId],
            );
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: getSessionTranscript failed', ['exception' => $e]);
            return [];
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────

    private function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function truncateContent(string $content): string
    {
        if (mb_strlen($content) <= self::MAX_CONTENT_CHARS) {
            return $content;
        }
        return mb_substr($content, 0, self::MAX_CONTENT_CHARS);
    }

    private function isValidEventType(string $type): bool
    {
        return in_array($type, self::VALID_EVENT_TYPES, true);
    }

    private function isValidStatus(string $status): bool
    {
        return in_array($status, self::VALID_STATUSES, true);
    }

    private function isValidMode(string $mode): bool
    {
        return in_array($mode, self::VALID_MODES, true);
    }
}
