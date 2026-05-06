<?php

/**
 * VoiceScribeService — orchestrates the voice-scribe persistence layer.
 *
 * Sits next to TranscriptPersistenceService (which owns copilot_session +
 * copilot_transcript_event) and adds:
 *
 *   - Audio-chunk transcription writes (uses the same transcript_event
 *     table; event_type='audio_chunk_transcribed').
 *   - Insight rows (event_type='insight_generated' in transcript_event)
 *     paired with copilot_insight_review rows.
 *   - Insight review writes (Accept/Edit/Dismiss) with edit-distance
 *     computation for the closed-loop training signal.
 *
 * Encryption: copilot_insight_review.edited_text is encrypted via
 * CryptoInterface when one is injected (production path). Tests run with
 * crypto=null and exercise the plaintext path.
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

final class VoiceScribeService
{
    public const VALID_REVIEW_STATUSES = ['pending', 'accepted', 'edited', 'dismissed'];

    /**
     * Whole-text phrases Whisper emits on silent / near-silent audio chunks.
     * Stored pre-normalised (lowercase, trimmed, single-spaced) so the
     * matcher only normalises the input side.
     *
     * Substring matches are NOT filtered — a clinical sentence that
     * happens to contain "thanks" must pass. Only an exact match against
     * the entire trimmed-lowercased-collapsed chunk text is dropped.
     *
     * Source: empirical observation of Whisper transcribing silent webm
     * frames against its YouTube training corpus, plus widely reported
     * outros from openai/whisper#928.
     */
    public const WHISPER_HALLUCINATION_PHRASES = [
        'thank you for watching',
        'thank you for watching!',
        'thank you for watching.',
        'thanks for watching',
        'thanks for watching!',
        'thanks for watching.',
        'thank you for watching this video',
        'thank you for watching this video.',
        'please subscribe',
        'please subscribe.',
        'subscribe to my channel',
        'subscribe to my channel.',
        'like and subscribe',
        'like and subscribe.',
        'see you next time',
        'see you next time.',
        'see you in the next video',
        'see you in the next video.',
        'thank you',
        'thank you.',
        'thank you!',
        'thanks',
        'thanks.',
        'thanks!',
        'bye',
        'bye.',
        'bye!',
        'you',
        '.',
    ];

    /**
     * Audio-byte threshold below which a sub-three-word chunk is treated
     * as silent and dropped. Calibrated for 5-second webm/opus uploads
     * (CP._VOICE_CHUNK_MS in panel.html.twig); a real spoken word in
     * that container weighs in at >10 KB, while a silent chunk is
     * typically 3–6 KB of header + framing.
     *
     * Tunable: surface a real silent chunk's byte size in the langfuse
     * trace (chunk_seq + audio_bytes attributes) and adjust if needed.
     */
    public const SILENT_CHUNK_AUDIO_BYTES_THRESHOLD = 8000;

    private const MAX_EDITED_TEXT_CHARS = 2000;
    private const MAX_TRANSCRIPT_CHARS  = 5000;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?CryptoInterface $crypto = null,
    ) {}

    /**
     * Returns true when the trimmed, lowercased, internal-whitespace-collapsed
     * text exactly matches one of the canonical Whisper hallucination
     * phrases. Substring matches are deliberately NOT flagged — see the
     * WHISPER_HALLUCINATION_PHRASES docblock.
     */
    public static function isWhisperHallucination(string $text): bool
    {
        $normalised = self::normaliseForMatch($text);
        if ($normalised === '') {
            return false;
        }
        return in_array($normalised, self::WHISPER_HALLUCINATION_PHRASES, true);
    }

    /**
     * Returns true when the chunk is most likely Whisper output for a
     * silent audio frame: fewer than 3 words AND the original audio
     * payload was below the calibrated byte threshold. Both conditions
     * must hold — a long sentence on a quiet chunk still passes (we
     * trust Whisper to refuse to invent that much) and a short reply on
     * a loud chunk still passes (legitimate "Yes." answers).
     */
    public static function isLikelySilentChunk(string $text, int $audioByteSize): bool
    {
        if ($audioByteSize >= self::SILENT_CHUNK_AUDIO_BYTES_THRESHOLD) {
            return false;
        }
        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }
        $words = preg_split('/\s+/', $trimmed);
        if ($words === false) {
            return false;
        }
        return count($words) < 3;
    }

    /**
     * Lowercase + trim + collapse runs of internal whitespace down to
     * a single space. Used by isWhisperHallucination to canonicalise
     * the input before comparing against WHISPER_HALLUCINATION_PHRASES.
     */
    private static function normaliseForMatch(string $text): string
    {
        $lower = strtolower($text);
        $collapsed = preg_replace('/\s+/', ' ', $lower);
        if (!is_string($collapsed)) {
            return '';
        }
        return trim($collapsed);
    }

    /**
     * Persists a transcribed audio chunk as a copilot_transcript_event row.
     * Returns the event id, or null on failure.
     */
    public function recordTranscribedChunk(
        string $sessionId,
        string $text,
        string $sourceTimestampUtc,
        int $chunkSeq,
    ): ?int {
        try {
            $safeText = $this->truncate($text, self::MAX_TRANSCRIPT_CHARS);
            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_event'
                . ' (session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$sessionId, 'audio_chunk_transcribed', $safeText, $sourceTimestampUtc, $chunkSeq, $now],
            );
            // Use QueryUtils::getLastInsertId() — NOT a separate
            // 'SELECT LAST_INSERT_ID()' query. The OpenEMR audit engine
            // INSERTs into the `log` table after every statement, which
            // clobbers MySQL's session-level LAST_INSERT_ID() before a
            // follow-up SELECT can read it. getLastInsertId() reads the
            // pre-audit value captured by adodb in the OEGlobalsBag
            // 'lastidado' field.
            $lastId = QueryUtils::getLastInsertId();
            return $lastId > 0 ? $lastId : null;
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: recordTranscribedChunk failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Persists one insight: a copilot_transcript_event row (event_type=
     * 'insight_generated', content=JSON of the insight) plus a paired
     * copilot_insight_review row in 'pending' status.
     *
     * @param array{kind: string, text: string, quote: string, confidence: float, chart_target?: array<string, mixed>} $insight
     */
    public function recordInsight(string $sessionId, array $insight, string $sourceTimestampUtc): ?int
    {
        try {
            $payloadData = [
                'kind'       => $insight['kind'],
                'text'       => $insight['text'],
                'quote'      => $insight['quote'],
                'confidence' => $insight['confidence'],
            ];
            // Include chart_target when present so getInsightPayload can extract it later.
            if (isset($insight['chart_target']) && is_array($insight['chart_target'])) {
                $payloadData['chart_target'] = $insight['chart_target'];
            }
            $payload = json_encode($payloadData, JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                $this->logger->warning('VoiceScribeService: insight encode failed');
                return null;
            }
            $payload = $this->truncate($payload, self::MAX_TRANSCRIPT_CHARS);

            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_event'
                . ' (session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$sessionId, 'insight_generated', $payload, $sourceTimestampUtc, 0, $now],
            );
            // Use QueryUtils::getLastInsertId() — NOT a separate
            // 'SELECT LAST_INSERT_ID()' query. The OpenEMR audit engine
            // INSERTs into the `log` table after every statement, which
            // clobbers MySQL's session-level LAST_INSERT_ID() before a
            // follow-up SELECT can read it. getLastInsertId() reads the
            // pre-audit value captured by adodb in the OEGlobalsBag
            // 'lastidado' field.
            $lastId = QueryUtils::getLastInsertId();
            if ($lastId <= 0) {
                return null;
            }
            $eventId = $lastId;

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_insight_review (insight_event_id, session_id, review_status)'
                . ' VALUES (?, ?, ?)',
                [$eventId, $sessionId, 'pending'],
            );
            return $eventId;
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: recordInsight failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Persists a live query Q&A exchange as a copilot_transcript_event row
     * with event_type='live_query'. The answer is encrypted via CryptoInterface
     * before storage since it contains chart-derived clinical content.
     * Returns the event id, or null on failure.
     */
    public function recordLiveQuery(
        string $sessionId,
        string $question,
        string $answer,
        float $confidence,
        string $modelId,
        float $latencyMs,
        array $sourceDomains = [],
        bool $usedFallback = false,
        ?float $costUsd = null,
        ?string $traceId = null,
    ): ?int {
        try {
            $cleanSourceDomains = [];
            foreach ($sourceDomains as $domain) {
                if (is_string($domain) && $domain !== '') {
                    $cleanSourceDomains[] = $domain;
                }
            }
            $payloadJson = json_encode([
                'question'   => $question,
                'answer'     => $this->encryptForStorage($answer),
                'confidence' => $confidence,
                'model_id'   => $modelId,
                'latency_ms' => round($latencyMs, 1),
                'source_domains' => $cleanSourceDomains,
                'used_fallback' => $usedFallback,
                'cost_usd' => $costUsd,
                'trace_id' => $traceId,
            ], JSON_UNESCAPED_SLASHES);
            if (!is_string($payloadJson)) {
                $this->logger->warning('VoiceScribeService: live query encode failed');
                return null;
            }
            $payloadJson = $this->truncate($payloadJson, self::MAX_TRANSCRIPT_CHARS);

            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO copilot_transcript_event'
                . ' (session_id, event_type, content, source_timestamp_utc, chunk_seq, created_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$sessionId, 'live_query', $payloadJson, $now, 0, $now],
            );
            // Use QueryUtils::getLastInsertId() — NOT a separate
            // 'SELECT LAST_INSERT_ID()' query. The OpenEMR audit engine
            // INSERTs into the `log` table after every statement, which
            // clobbers MySQL's session-level LAST_INSERT_ID() before a
            // follow-up SELECT can read it. getLastInsertId() reads the
            // pre-audit value captured by adodb in the OEGlobalsBag
            // 'lastidado' field.
            $lastId = QueryUtils::getLastInsertId();
            return $lastId > 0 ? $lastId : null;
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: recordLiveQuery failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Reviews an insight (Accept / Edit / Dismiss). Returns the per-row
     * edit distance when review_status='edited' (computed against the
     * original insight text), or null otherwise.
     */
    public function reviewInsight(
        int $insightEventId,
        string $reviewStatus,
        ?string $editedText,
        int $reviewedBy,
    ): VoiceScribeReviewResult {
        if (!in_array($reviewStatus, self::VALID_REVIEW_STATUSES, true) || $reviewStatus === 'pending') {
            return new VoiceScribeReviewResult(success: false, editDistance: null, originalText: '');
        }
        if ($reviewStatus === 'edited' && ($editedText === null || trim($editedText) === '')) {
            return new VoiceScribeReviewResult(success: false, editDistance: null, originalText: '');
        }

        try {
            $original     = $this->getInsightText($insightEventId);
            $editDistance = null;
            if ($reviewStatus === 'edited' && is_string($editedText) && $original !== null) {
                // levenshtein() is byte-based and capped at 255 chars per arg.
                $a = mb_substr($original, 0, 255);
                $b = mb_substr($editedText, 0, 255);
                $editDistance = levenshtein($a, $b);
            }

            // R6 evidence-quote guard: when accepting (or editing) an insight,
            // its evidence_quote must be a literal substring of the persisted
            // final-transcript text for the same session. This prevents the
            // pipeline from persisting a quote the patient never said. Only
            // applied when the insight carries a non-empty quote (forward
            // compat: insights without quotes are no-ops).
            if ($reviewStatus !== 'dismissed') {
                $insight = $this->getInsightPayload($insightEventId);
                $quote     = $insight !== null ? trim($insight['quote']) : '';
                $sessionId = $insight !== null ? $insight['session_id'] : '';
                if ($quote !== '' && $sessionId !== '') {
                    $transcript = $this->getConcatenatedTranscript($sessionId);
                    if (!self::quoteIsSubstringOfTranscript($quote, $transcript)) {
                        $this->logger->warning(
                            'VoiceScribeService: rejecting review — evidence_quote not in transcript',
                            ['insight_event_id' => $insightEventId],
                        );
                        return new VoiceScribeReviewResult(
                            success: false,
                            editDistance: null,
                            originalText: $original ?? '',
                            errorCode: VoiceScribeReviewResult::ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT,
                        );
                    }
                }
            }

            $storedEdit = $editedText === null
                ? null
                : $this->encryptForStorage($this->truncate($editedText, self::MAX_EDITED_TEXT_CHARS));

            $now = gmdate('Y-m-d H:i:s');
            QueryUtils::sqlStatementThrowException(
                'UPDATE copilot_insight_review'
                . ' SET review_status = ?, reviewed_by = ?, reviewed_at_utc = ?, edited_text = ?, updated_at_utc = ?'
                . ' WHERE insight_event_id = ?',
                [$reviewStatus, $reviewedBy, $now, $storedEdit, $now, $insightEventId],
            );

            return new VoiceScribeReviewResult(
                success: true,
                editDistance: $editDistance,
                originalText: $original ?? '',
            );
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: reviewInsight failed', ['exception' => $e]);
            return new VoiceScribeReviewResult(success: false, editDistance: null, originalText: '');
        }
    }

    /**
     * Returns true when `$quote` is a literal substring of `$transcript`
     * after light whitespace normalization (collapse internal runs of
     * whitespace, trim ends). Comparison is case-sensitive — the model
     * is instructed to copy the patient's wording verbatim, and a
     * case-insensitive match would let "Yes" through when the transcript
     * has "yes" but the model fabricated capitalization. Empty quote is
     * treated as a no-op and returns true so the caller's "guard only
     * fires when there is a quote" semantics live in one place.
     *
     * R6 finding: this is the substring check for evidence_quote
     * enforcement. Pure function (no DB) so unit tests can exercise it
     * without booting a session.
     */
    public static function quoteIsSubstringOfTranscript(string $quote, string $transcript): bool
    {
        $normalizedQuote = trim((string) preg_replace('/\s+/', ' ', $quote));
        if ($normalizedQuote === '') {
            return true;
        }
        $normalizedTranscript = trim((string) preg_replace('/\s+/', ' ', $transcript));
        if ($normalizedTranscript === '') {
            return false;
        }
        return str_contains($normalizedTranscript, $normalizedQuote);
    }

    /**
     * Returns insights + their review state for a session.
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
     *     created_at_utc: string,
     *     chart_target_category: ?string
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
                $rawJson = is_string($row['content'] ?? null) ? $row['content'] : '';
                $payload = json_decode($rawJson, true);
                if (!is_array($payload)) {
                    continue;
                }

                $editedRaw = is_string($row['edited_text'] ?? null) && $row['edited_text'] !== ''
                    ? $row['edited_text']
                    : null;
                $editedText = $editedRaw === null ? null : $this->decryptFromStorage($editedRaw);

                // Extract chart_target_category (PHI-safe: just the category label).
                $rawTarget = $payload['chart_target'] ?? null;
                $chartTargetCategory = null;
                if (is_array($rawTarget) && is_string($rawTarget['category'] ?? null)) {
                    $chartTargetCategory = $rawTarget['category'];
                }

                $out[] = [
                    'insight_event_id'      => (int) ($row['insight_event_id'] ?? 0),
                    'kind'                  => is_string($payload['kind'] ?? null) ? $payload['kind'] : 'chart_update',
                    'text'                  => is_string($payload['text'] ?? null) ? $payload['text'] : '',
                    'quote'                 => is_string($payload['quote'] ?? null) ? $payload['quote'] : '',
                    'confidence'            => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : 0.5,
                    'review_status'         => is_string($row['review_status'] ?? null) ? $row['review_status'] : 'pending',
                    'edited_text'           => $editedText,
                    'reviewed_at_utc'       => is_string($row['reviewed_at_utc'] ?? null) ? $row['reviewed_at_utc'] : null,
                    'created_at_utc'        => is_string($row['created_at_utc'] ?? null) ? $row['created_at_utc'] : '',
                    'chart_target_category' => $chartTargetCategory,
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: getSessionInsights failed', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Returns the persisted transcript text for a session, concatenated in
     * the order the events were recorded. Used to feed InsightGenerator.
     *
     * If the doctor saved a `transcript_correction` event via the ✏ Edit
     * textarea, the latest one supersedes the audio-chunk stream. The
     * textarea pre-fills with the current _sessionText, so saving means
     * "this is the corrected full transcript" — not a delta. Concatenating
     * with chunk content would double-count.
     *
     * Mirrors PostVisitSummaryAgent's transcript-source rules so in-visit
     * insights and post-visit summaries see the same text. Also unblocks
     * the "paste a script via Edit → Stop → insights" test flow.
     */
    public function getConcatenatedTranscript(string $sessionId): string
    {
        try {
            // Latest transcript_correction wins, if any.
            $correction = QueryUtils::fetchSingleValue(
                'SELECT content FROM copilot_transcript_event'
                . " WHERE session_id = ? AND event_type = 'transcript_correction'"
                . ' ORDER BY id DESC LIMIT 1',
                'content',
                [$sessionId],
            );
            if (is_string($correction) && trim($correction) !== '') {
                return $correction;
            }

            // No correction — concatenate the chunk stream as before.
            $rows = QueryUtils::fetchRecords(
                'SELECT content FROM copilot_transcript_event'
                . ' WHERE session_id = ?'
                . "  AND event_type IN ('final', 'injected_test', 'audio_chunk_transcribed')"
                . ' ORDER BY chunk_seq ASC, id ASC',
                [$sessionId],
            );
            if (!is_array($rows)) {
                return '';
            }
            $parts = [];
            foreach ($rows as $row) {
                $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
                if ($content !== '') {
                    $parts[] = $content;
                }
            }
            return implode("\n", $parts);
        } catch (\Throwable $e) {
            $this->logger->error('VoiceScribeService: getConcatenatedTranscript failed', ['exception' => $e]);
            return '';
        }
    }

    /**
     * Returns the trailing transcript window for live-query context.
     */
    public function getRecentTranscriptWindow(string $sessionId, int $maxChars = 1600): string
    {
        $transcript = trim($this->getConcatenatedTranscript($sessionId));
        if ($transcript === '') {
            return '';
        }
        if (mb_strlen($transcript) <= $maxChars) {
            return $transcript;
        }

        $slice = mb_substr($transcript, -1 * $maxChars);
        $newlinePos = mb_strpos($slice, "\n");
        if ($newlinePos !== false && $newlinePos < ($maxChars / 2)) {
            $slice = mb_substr($slice, $newlinePos + 1);
        }

        return trim($slice);
    }

    /**
     * Returns the session header. Used by AJAX handlers to confirm session ↔ pid.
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
            $this->logger->error('VoiceScribeService: getSession failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Computes review-rate counters for a session. Used by the close
     * endpoint to emit PHI-clean telemetry.
     *
     * @return array{generated: int, accepted: int, edited: int, dismissed: int, pending: int}
     */
    public function reviewCounts(string $sessionId): array
    {
        $insights = $this->getSessionInsights($sessionId);
        $counts = ['generated' => count($insights), 'accepted' => 0, 'edited' => 0, 'dismissed' => 0, 'pending' => 0];
        foreach ($insights as $row) {
            $rs = $row['review_status'];
            if (isset($counts[$rs])) {
                $counts[$rs]++;
            }
        }
        return $counts;
    }

    // ── Private helpers ───────────────────────────────────────────────────

    private function getInsightText(int $insightEventId): ?string
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT content FROM copilot_transcript_event'
                . ' WHERE id = ? AND event_type = ?',
                [$insightEventId, 'insight_generated'],
            );
            if (!is_array($rows) || $rows === []) {
                return null;
            }
            $raw = is_string($rows[0]['content'] ?? null) ? $rows[0]['content'] : '';
            $payload = json_decode($raw, true);
            if (!is_array($payload) || !is_string($payload['text'] ?? null)) {
                return null;
            }
            return $payload['text'];
        } catch (\Throwable $e) {
            $this->logger->warning('VoiceScribeService: getInsightText failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Returns the decoded insight payload plus the owning session id and pid,
     * or null if the row is missing or unparseable. Used both by the
     * evidence-quote substring guard at review time and by the AJAX handler
     * to obtain the chart_target for live chart writes.
     *
     * @return array{kind: string, text: string, quote: string, confidence: float, session_id: string, chart_target: array<string, mixed>|null, pid: int}|null
     */
    public function getInsightPayload(int $insightEventId): ?array
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT e.content, e.session_id FROM copilot_transcript_event e'
                . ' WHERE e.id = ? AND e.event_type = ?',
                [$insightEventId, 'insight_generated'],
            );
            if (!is_array($rows) || $rows === []) {
                return null;
            }
            $raw = is_string($rows[0]['content'] ?? null) ? $rows[0]['content'] : '';
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                return null;
            }
            $sessionId = is_string($rows[0]['session_id'] ?? null) ? $rows[0]['session_id'] : '';

            // Resolve the pid via a two-step lookup to avoid a complex join on
            // the UUID session_id. The lookup is cheap (PK-indexed).
            $pid = $this->getSessionPidByInsightId($sessionId);

            // Extract chart_target if present and well-formed.
            $rawTarget = $payload['chart_target'] ?? null;
            $chartTarget = null;
            if (is_array($rawTarget) && is_string($rawTarget['category'] ?? null)) {
                $chartTarget = $rawTarget;
            }

            return [
                'kind'         => is_string($payload['kind'] ?? null) ? $payload['kind'] : '',
                'text'         => is_string($payload['text'] ?? null) ? $payload['text'] : '',
                'quote'        => is_string($payload['quote'] ?? null) ? $payload['quote'] : '',
                'confidence'   => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : 0.0,
                'session_id'   => $sessionId,
                'chart_target' => $chartTarget,
                'pid'          => $pid,
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('VoiceScribeService: getInsightPayload failed', ['exception' => $e]);
            return null;
        }
    }

    /**
     * Resolves the patient pid for a session. Returns 0 when the session
     * does not exist or the pid cannot be determined.
     */
    private function getSessionPidByInsightId(string $sessionId): int
    {
        if ($sessionId === '') {
            return 0;
        }
        try {
            $sessionRow = QueryUtils::querySingleRow(
                'SELECT pid FROM copilot_session WHERE id = ? LIMIT 1',
                [$sessionId],
            );
            if (is_array($sessionRow) && isset($sessionRow['pid']) && is_numeric($sessionRow['pid'])) {
                return (int) $sessionRow['pid'];
            }
        } catch (\Throwable $e) {
            $this->logger->warning('VoiceScribeService: getSessionPidByInsightId failed', ['exception' => $e]);
        }
        return 0;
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
            $this->logger->warning('VoiceScribeService: encryption failed; storing plaintext', [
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
            $this->logger->warning('VoiceScribeService: decryption failed; returning raw', [
                'exception' => $e,
            ]);
            return $value;
        }
    }
}
