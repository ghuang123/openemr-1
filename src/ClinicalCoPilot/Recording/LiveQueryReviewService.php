<?php

/**
 * LiveQueryReviewService — persistence and retrieval for live visit query
 * feedback rows and session-level doctor notes.
 *
 * Stores one review row per `live_query` transcript event and one optional
 * feedback note per session. Free-text note fields are encrypted when a
 * CryptoInterface is wired.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class LiveQueryReviewService
{
    public const VALID_REVIEW_STATUSES = ['up', 'down'];
    public const VALID_REVIEW_REASONS = [
        'missed_chart_data',
        'not_accurate',
        'too_vague',
        'not_useful',
    ];

    private const MAX_REVIEW_NOTE_CHARS = 600;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?CryptoInterface $crypto = null,
    ) {}

    /**
     * Upserts the doctor review for a single live-query event.
     *
     * @return array{success: bool, trace_id: ?string, review_status: ?string}
     */
    public function saveReview(
        int $liveQueryEventId,
        string $sessionId,
        int $pid,
        string $reviewStatus,
        ?string $reviewReason,
        ?string $reviewNote,
        int $reviewedBy,
    ): array {
        if (!in_array($reviewStatus, self::VALID_REVIEW_STATUSES, true)) {
            return ['success' => false, 'trace_id' => null, 'review_status' => null];
        }
        if ($reviewReason !== null && $reviewReason !== '' && !in_array($reviewReason, self::VALID_REVIEW_REASONS, true)) {
            return ['success' => false, 'trace_id' => null, 'review_status' => null];
        }

        $context = $this->getLiveQueryEventContext($liveQueryEventId);
        if ($context === null || $context['session_id'] !== $sessionId || $context['pid'] !== $pid) {
            return ['success' => false, 'trace_id' => null, 'review_status' => null];
        }

        try {
            $now = gmdate('Y-m-d H:i:s');
            $storedNote = $reviewNote === null || trim($reviewNote) === ''
                ? null
                : $this->encryptForStorage($this->truncate($reviewNote, self::MAX_REVIEW_NOTE_CHARS));

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_live_query_review'
                . ' (live_query_event_id, session_id, pid, review_status, review_reason, review_note, reviewed_by, reviewed_at_utc, created_at_utc, updated_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE review_status = VALUES(review_status),'
                . ' review_reason = VALUES(review_reason),'
                . ' review_note = VALUES(review_note),'
                . ' reviewed_by = VALUES(reviewed_by),'
                . ' reviewed_at_utc = VALUES(reviewed_at_utc),'
                . ' updated_at_utc = VALUES(updated_at_utc)',
                [
                    $liveQueryEventId,
                    $sessionId,
                    $pid,
                    $reviewStatus,
                    $reviewReason !== '' ? $reviewReason : null,
                    $storedNote,
                    $reviewedBy,
                    $now,
                    $now,
                    $now,
                ],
            );

            return [
                'success' => true,
                'trace_id' => $context['trace_id'],
                'review_status' => $reviewStatus,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('LiveQueryReviewService: saveReview failed', ['exception' => $e]);
            return ['success' => false, 'trace_id' => null, 'review_status' => null];
        }
    }

    public function saveSessionFeedback(
        string $sessionId,
        int $pid,
        ?string $feedbackNote,
        int $reviewedBy,
    ): bool {
        try {
            $session = QueryUtils::querySingleRow(
                'SELECT pid FROM copilot_session WHERE id = ? LIMIT 1',
                [$sessionId],
            );
            if (!is_array($session) || (int) ($session['pid'] ?? 0) !== $pid) {
                return false;
            }

            $now = gmdate('Y-m-d H:i:s');
            $storedNote = $feedbackNote === null || trim($feedbackNote) === ''
                ? null
                : $this->encryptForStorage($this->truncate($feedbackNote, self::MAX_REVIEW_NOTE_CHARS));

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_session_feedback'
                . ' (session_id, pid, feedback_note, reviewed_by, created_at_utc, updated_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE feedback_note = VALUES(feedback_note),'
                . ' reviewed_by = VALUES(reviewed_by),'
                . ' updated_at_utc = VALUES(updated_at_utc)',
                [$sessionId, $pid, $storedNote, $reviewedBy, $now, $now],
            );
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('LiveQueryReviewService: saveSessionFeedback failed', ['exception' => $e]);
            return false;
        }
    }

    /**
     * @return list<array{
     *     live_query_event_id: int,
     *     session_id: string,
     *     question: string,
     *     answer: string,
     *     confidence: float,
     *     model_id: string,
     *     latency_ms: float,
     *     source_domains: list<string>,
     *     used_fallback: bool,
     *     cost_usd: ?float,
     *     trace_id: ?string,
     *     created_at_utc: string,
     *     review_status: ?string,
     *     review_reason: ?string,
     *     review_note: ?string,
     *     reviewed_at_utc: ?string
     * }>
     */
    public function getSessionLiveQueries(string $sessionId): array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT e.id AS live_query_event_id, e.session_id, e.content, e.created_at_utc,'
                . ' r.review_status, r.review_reason, r.review_note, r.reviewed_at_utc'
                . ' FROM copilot_transcript_event e'
                . ' LEFT JOIN copilot_live_query_review r ON r.live_query_event_id = e.id'
                . ' WHERE e.session_id = ? AND e.event_type = ?'
                . ' ORDER BY e.id ASC',
                [$sessionId, 'live_query'],
            );
            if (!is_array($rows)) {
                return [];
            }

            $out = [];
            foreach ($rows as $row) {
                $payload = json_decode((string) ($row['content'] ?? ''), true);
                if (!is_array($payload)) {
                    continue;
                }

                $storedAnswer = is_string($payload['answer'] ?? null) ? $payload['answer'] : '';
                $reviewNote = is_string($row['review_note'] ?? null) && $row['review_note'] !== ''
                    ? $this->decryptFromStorage($row['review_note'])
                    : null;

                $sourceDomains = [];
                if (is_array($payload['source_domains'] ?? null)) {
                    foreach ($payload['source_domains'] as $domain) {
                        if (is_string($domain) && $domain !== '') {
                            $sourceDomains[] = $domain;
                        }
                    }
                }

                $out[] = [
                    'live_query_event_id' => (int) ($row['live_query_event_id'] ?? 0),
                    'session_id' => is_string($row['session_id'] ?? null) ? $row['session_id'] : '',
                    'question' => is_string($payload['question'] ?? null) ? $payload['question'] : '',
                    'answer' => $storedAnswer === '' ? '' : $this->decryptFromStorage($storedAnswer),
                    'confidence' => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : 0.0,
                    'model_id' => is_string($payload['model_id'] ?? null) ? $payload['model_id'] : '',
                    'latency_ms' => is_numeric($payload['latency_ms'] ?? null) ? (float) $payload['latency_ms'] : 0.0,
                    'source_domains' => $sourceDomains,
                    'used_fallback' => (bool) ($payload['used_fallback'] ?? false),
                    'cost_usd' => is_numeric($payload['cost_usd'] ?? null) ? (float) $payload['cost_usd'] : null,
                    'trace_id' => is_string($payload['trace_id'] ?? null) ? $payload['trace_id'] : null,
                    'created_at_utc' => is_string($row['created_at_utc'] ?? null) ? $row['created_at_utc'] : '',
                    'review_status' => is_string($row['review_status'] ?? null) ? $row['review_status'] : null,
                    'review_reason' => is_string($row['review_reason'] ?? null) ? $row['review_reason'] : null,
                    'review_note' => $reviewNote,
                    'reviewed_at_utc' => is_string($row['reviewed_at_utc'] ?? null) ? $row['reviewed_at_utc'] : null,
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            $this->logger->error('LiveQueryReviewService: getSessionLiveQueries failed', ['exception' => $e]);
            return [];
        }
    }

    public function getSessionFeedbackNote(string $sessionId): ?string
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT feedback_note FROM copilot_session_feedback WHERE session_id = ? LIMIT 1',
                [$sessionId],
            );
            $raw = is_array($row) && is_string($row['feedback_note'] ?? null) ? $row['feedback_note'] : '';
            if ($raw === '') {
                return null;
            }
            return $this->decryptFromStorage($raw);
        } catch (\Throwable $e) {
            $this->logger->error('LiveQueryReviewService: getSessionFeedbackNote failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * @return array{session_id: string, pid: int, trace_id: ?string}|null
     */
    private function getLiveQueryEventContext(int $liveQueryEventId): ?array
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT e.session_id, s.pid, e.content'
                . ' FROM copilot_transcript_event e'
                . ' JOIN copilot_session s ON s.id = e.session_id'
                . ' WHERE e.id = ? AND e.event_type = ? LIMIT 1',
                [$liveQueryEventId, 'live_query'],
            );
            if (!is_array($row)) {
                return null;
            }
            $payload = json_decode((string) ($row['content'] ?? ''), true);
            return [
                'session_id' => is_string($row['session_id'] ?? null) ? $row['session_id'] : '',
                'pid' => is_numeric($row['pid'] ?? null) ? (int) $row['pid'] : 0,
                'trace_id' => is_array($payload) && is_string($payload['trace_id'] ?? null) ? $payload['trace_id'] : null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('LiveQueryReviewService: getLiveQueryEventContext failed', ['exception' => $e]);
            return null;
        }
    }

    private function truncate(string $value, int $maxChars): string
    {
        if (mb_strlen($value) <= $maxChars) {
            return $value;
        }
        return mb_substr($value, 0, $maxChars);
    }

    private function encryptForStorage(string $value): string
    {
        if ($this->crypto === null) {
            return $value;
        }
        try {
            return $this->crypto->encryptForDatabase($value);
        } catch (\Throwable $e) {
            $this->logger->warning('LiveQueryReviewService: encryption failed; storing plaintext', ['exception' => $e]);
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
            $this->logger->warning('LiveQueryReviewService: decryption failed; returning raw', ['exception' => $e]);
            return $value;
        }
    }
}
