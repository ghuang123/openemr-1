<?php

/**
 * TranscriptPersistenceService — persists copilot session recordings,
 * transcript events, and in-visit insights to:
 *   - copilot_session
 *   - copilot_transcript_event
 *   - copilot_insight_review
 *
 * When a CryptoInterface is injected, transcript content (`content`) and
 * insight edits (`edited_text`) are encrypted at rest. Transcript text is
 * PHI; tests run with crypto=null so they exercise the plaintext path.
 *
 * All public methods catch Throwable internally and log; callers receive
 * null or empty values on failure so the recording UX is never disrupted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\VisitCapture;

use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class TranscriptPersistenceService
{
    private const MAX_CONTENT_CHARS = 5000;

    private const VALID_EVENT_TYPES = [
        'interim',
        'final',
        'injected_test',
        'insight_generated',
        'audio_chunk_transcribed',
        'transcript_correction',
    ];

    private const VALID_REVIEW_STATUSES = ['pending', 'accepted', 'edited', 'dismissed'];
    private const VALID_STATUSES        = ['active', 'completed', 'abandoned'];
    private const VALID_MODES           = ['transient', 'persisted'];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?CryptoInterface $crypto = null,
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
     *
     * Returns the inserted event id, or null on failure. The id is needed
     * by callers that pair the event with a copilot_insight_review row
     * (insight events) or with audit telemetry.
     */
    public function recordEvent(
        string $sessionId,
        string $eventType,
        string $content,
        string $sourceTimestamp,
        int $chunkSeq,
    ): ?int {
        if (!$this->isValidEventType($eventType)) {
            $this->logger->warning('TranscriptPersistenceService: invalid event_type', ['event_type' => $eventType]);
            return null;
        }

        try {
            $safeContent = $this->encryptForStorage($this->truncateContent($content));
            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_event'
                . ' (session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$sessionId, $eventType, $safeContent, $sourceTimestamp, $chunkSeq, $now],
            );
            $lastId = QueryUtils::fetchSingleValue('SELECT LAST_INSERT_ID() AS id', 'id', []);
            return is_numeric($lastId) ? (int) $lastId : null;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: recordEvent failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Records an in-visit insight: writes a copilot_transcript_event row
     * (event_type='insight_generated', content = JSON-encoded insight) and
     * a paired copilot_insight_review row in 'pending' status.
     *
     * @param array{kind: string, text: string, quote: string, confidence: float} $insight
     */
    public function recordInsight(string $sessionId, array $insight, string $sourceTimestamp): ?int
    {
        try {
            $payload = json_encode([
                'kind'       => $insight['kind'],
                'text'       => $insight['text'],
                'quote'      => $insight['quote'],
                'confidence' => $insight['confidence'],
            ], JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                $this->logger->warning('TranscriptPersistenceService: insight encode failed');
                return null;
            }

            $eventId = $this->recordEvent(
                sessionId: $sessionId,
                eventType: 'insight_generated',
                content: $payload,
                sourceTimestamp: $sourceTimestamp,
                chunkSeq: 0,
            );
            if ($eventId === null) {
                return null;
            }

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_insight_review (insight_event_id, session_id, review_status)'
                . ' VALUES (?, ?, ?)',
                [$eventId, $sessionId, 'pending'],
            );
            return $eventId;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: recordInsight failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Updates an insight review row. Returns true if the update touched a row.
     */
    public function reviewInsight(
        int $insightEventId,
        string $reviewStatus,
        ?string $editedText,
        int $reviewedBy,
    ): bool {
        if (!$this->isValidReviewStatus($reviewStatus)) {
            $this->logger->warning('TranscriptPersistenceService: invalid review_status', ['review_status' => $reviewStatus]);
            return false;
        }

        try {
            $encryptedEdit = $editedText === null ? null : $this->encryptForStorage($this->truncateContent($editedText));
            $now = gmdate('Y-m-d H:i:s');
            $stmt = QueryUtils::sqlStatementThrowException(
                'UPDATE copilot_insight_review'
                . ' SET review_status = ?, reviewed_by = ?, reviewed_at_utc = ?, edited_text = ?, updated_at_utc = ?'
                . ' WHERE insight_event_id = ?',
                [$reviewStatus, $reviewedBy, $now, $encryptedEdit, $now, $insightEventId],
            );
            return $stmt !== false;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: reviewInsight failed', ['exception' => $e]);
            return false;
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
     * Decrypts `content` when crypto is wired.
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
            if (!is_array($rows)) {
                return [];
            }
            foreach ($rows as $idx => $row) {
                if (is_string($row['content'] ?? null)) {
                    $rows[$idx]['content'] = $this->decryptFromStorage($row['content']);
                }
            }
            return $rows;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: getSessionTranscript failed', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Returns all insights for a session with their review state.
     *
     * @return list<array{
     *     insight_event_id: int,
     *     kind: string,
     *     text: string,
     *     quote: string,
     *     confidence: float,
     *     review_status: string,
     *     edited_text: ?string,
     *     reviewed_at_utc: ?string,
     *     created_at_utc: string
     * }>
     */
    public function getSessionInsights(string $sessionId): array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT e.id AS insight_event_id, e.content, e.created_at_utc,'
                . ' r.review_status, r.edited_text, r.reviewed_at_utc'
                . ' FROM copilot_transcript_event e'
                . ' LEFT JOIN copilot_insight_review r ON r.insight_event_id = e.id'
                . ' WHERE e.session_id = ? AND e.event_type = ?'
                . ' ORDER BY e.id ASC',
                [$sessionId, 'insight_generated'],
            );
            if (!is_array($rows)) {
                return [];
            }
            $out = [];
            foreach ($rows as $row) {
                $rawJson = is_string($row['content'] ?? null)
                    ? $this->decryptFromStorage($row['content'])
                    : '';
                $payload = json_decode($rawJson, true);
                if (!is_array($payload)) {
                    continue;
                }

                $editedText = is_string($row['edited_text'] ?? null) && $row['edited_text'] !== ''
                    ? $this->decryptFromStorage($row['edited_text'])
                    : null;

                $out[] = [
                    'insight_event_id' => (int) ($row['insight_event_id'] ?? 0),
                    'kind'             => is_string($payload['kind'] ?? null) ? $payload['kind'] : 'follow_up_question',
                    'text'             => is_string($payload['text'] ?? null) ? $payload['text'] : '',
                    'quote'            => is_string($payload['quote'] ?? null) ? $payload['quote'] : '',
                    'confidence'       => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : 0.5,
                    'review_status'    => is_string($row['review_status'] ?? null) ? $row['review_status'] : 'pending',
                    'edited_text'      => $editedText,
                    'reviewed_at_utc'  => is_string($row['reviewed_at_utc'] ?? null) ? $row['reviewed_at_utc'] : null,
                    'created_at_utc'   => is_string($row['created_at_utc'] ?? null) ? $row['created_at_utc'] : '',
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: getSessionInsights failed', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Returns the decoded insight payload for a single insight event id, or
     * null when not found / not parseable. Useful for edit-delta computation
     * where the caller only knows the insight_event_id (not the session id).
     *
     * @return array{insight_event_id: int, kind: string, text: string, quote: string, confidence: float, session_id: string}|null
     */
    public function getInsightById(int $insightEventId): ?array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT id, session_id, content FROM copilot_transcript_event'
                . ' WHERE id = ? AND event_type = ?',
                [$insightEventId, 'insight_generated'],
            );
            if (!is_array($rows) || $rows === []) {
                return null;
            }
            $row = $rows[0];
            $raw = is_string($row['content'] ?? null) ? $this->decryptFromStorage($row['content']) : '';
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                return null;
            }
            return [
                'insight_event_id' => (int) ($row['id'] ?? 0),
                'session_id'       => is_string($row['session_id'] ?? null) ? $row['session_id'] : '',
                'kind'             => is_string($payload['kind'] ?? null) ? $payload['kind'] : 'follow_up_question',
                'text'             => is_string($payload['text'] ?? null) ? $payload['text'] : '',
                'quote'            => is_string($payload['quote'] ?? null) ? $payload['quote'] : '',
                'confidence'       => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : 0.5,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: getInsightById failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Returns the session header (pid, user_id, status, mode, timestamps).
     *
     * @return array<string, mixed>|null
     */
    public function getSession(string $sessionId): ?array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT id, pid, user_id, workflow_session_id, started_at_utc, ended_at_utc, mode, status'
                . ' FROM copilot_session WHERE id = ?',
                [$sessionId],
            );
            if (is_array($rows) && isset($rows[0]) && is_array($rows[0])) {
                return $rows[0];
            }
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('TranscriptPersistenceService: getSession failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Returns the authoritative transcript for a session.
     *
     * If the doctor saved a transcript correction, the most recent
     * `transcript_correction` event is returned as-is (it's a full
     * replacement, not a delta). Otherwise the STT chunks are concatenated.
     */
    public function getConcatenatedTranscript(string $sessionId): string
    {
        $rows = $this->getSessionTranscript($sessionId);

        // A transcript_correction event replaces all prior STT output.
        $lastCorrection = null;
        foreach ($rows as $row) {
            if (($row['event_type'] ?? '') === 'transcript_correction') {
                $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
                if ($content !== '') {
                    $lastCorrection = $content;
                }
            }
        }
        if ($lastCorrection !== null) {
            return $lastCorrection;
        }

        $parts = [];
        foreach ($rows as $row) {
            $type = is_string($row['event_type'] ?? null) ? $row['event_type'] : '';
            if (!in_array($type, ['final', 'injected_test', 'audio_chunk_transcribed'], true)) {
                continue;
            }
            $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
            if ($content !== '') {
                $parts[] = $content;
            }
        }
        return implode("\n", $parts);
    }

    /**
     * Returns the concatenated raw STT output for a session (event_type IN
     * 'final', 'audio_chunk_transcribed'), ordered by id ASC. Excludes any
     * transcript_correction events so callers can compare the original machine
     * output to a doctor correction.
     *
     * Returns empty string on error or when no STT events exist.
     */
    public function getOriginalSttTranscript(string $sessionId): string
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT content, event_type FROM copilot_transcript_event'
                . ' WHERE session_id = ? AND event_type IN (?, ?)'
                . ' ORDER BY id ASC',
                [$sessionId, 'final', 'audio_chunk_transcribed'],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TranscriptPersistenceService: getOriginalSttTranscript failed', ['exception' => $e]);
            return '';
        }

        if (!is_array($rows)) {
            return '';
        }

        $parts = [];
        foreach ($rows as $row) {
            $content = is_string($row['content'] ?? null)
                ? $this->decryptFromStorage(trim($row['content']))
                : '';
            if ($content !== '') {
                $parts[] = $content;
            }
        }
        return implode("\n", $parts);
    }

    /**
     * Computes the PHP similar_text() similarity between the original STT
     * output and the corrected transcript, then persists a row in
     * copilot_transcript_quality. No-ops when both strings are empty.
     *
     * The ON DUPLICATE KEY UPDATE guard makes the call idempotent: a second
     * call with the same correction_event_id simply refreshes the score.
     */
    public function recordTranscriptQuality(
        string $sessionId,
        int $correctionEventId,
        string $original,
        string $corrected,
    ): void {
        $origLen = mb_strlen($original);
        $corrLen = mb_strlen($corrected);

        if ($origLen === 0 && $corrLen === 0) {
            return;
        }

        $percent = 0.0;
        similar_text($original, $corrected, $percent);
        $score = round($percent / 100.0, 4);

        try {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_quality'
                . ' (session_id, correction_event_id, original_length, corrected_length, similarity_score)'
                . ' VALUES (?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE similarity_score = VALUES(similarity_score)'
                . ', original_length = VALUES(original_length), corrected_length = VALUES(corrected_length)',
                [$sessionId, $correctionEventId, $origLen, $corrLen, $score],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TranscriptPersistenceService: failed to record quality', ['exception' => $e]);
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

    private function encryptForStorage(string $value): string
    {
        if ($this->crypto === null) {
            return $value;
        }
        try {
            return $this->crypto->encryptForDatabase($value);
        } catch (\Throwable $e) {
            $this->logger->warning('TranscriptPersistenceService: encryption failed; storing plaintext', [
                'exception' => $e,
            ]);
            return $value;
        }
    }

    private function decryptFromStorage(string $value): string
    {
        if ($this->crypto === null || $value === '') {
            return $value;
        }
        try {
            return $this->crypto->decryptFromDatabase($value);
        } catch (\Throwable $e) {
            $this->logger->warning('TranscriptPersistenceService: decryption failed; returning raw', [
                'exception' => $e,
            ]);
            return $value;
        }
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

    private function isValidReviewStatus(string $status): bool
    {
        return in_array($status, self::VALID_REVIEW_STATUSES, true);
    }
}
