<?php

/**
 * DoctorEditService — captures the closed-loop signal: ai_draft (what the
 * AI proposed) vs doctor_final (what the doctor actually accepted, edited,
 * or discarded). Persists to copilot_doctor_edits and emits two Langfuse
 * scores so the system learns from corrections, not just thumbs-up/down.
 *
 * Encryption-at-rest pattern is cloned from ChartWriteAuditService:
 *   - Both ai_draft and doctor_final are AES-256-CBC encrypted JSON blobs.
 *   - The actual SQL call is isolated in a protected method so test doubles
 *     can override it without a real database connection.
 *
 * Levenshtein computation:
 *   - PHP's native levenshtein() is O(n*m). For inputs above 32 KB we skip
 *     the metric and store NULL in the column. The Langfuse "distance"
 *     score is also skipped in that case (a warning is logged via PSR-3).
 *   - When either side is empty we use strlen() of the non-empty side as a
 *     cheap proxy — the byte count is itself the edit distance.
 *
 * Langfuse scores emitted (one row each, discriminated by draft_id so a
 * single trace can carry many independent edits):
 *   - copilot_doctor_edit_outcome  — CATEGORICAL: accepted_unedited / accepted_edited / discarded
 *   - copilot_doctor_edit_distance — NUMERIC, normalized 0..1 by max length
 *
 * Plaintext NEVER hits logs, span attributes, or Langfuse. Only the
 * outcome enum value and the integer distance leave the process boundary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

use OpenEMR\ClinicalCoPilot\Observability\LangfuseScoreEmitterInterface;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class DoctorEditService implements DoctorEditServiceInterface
{
    /**
     * Maximum byte length we will run levenshtein() against. Beyond this we
     * fall back to a NULL metric to avoid the O(n*m) cost spike. 32 KiB is
     * generous for clinician_action items (typically <300 chars) and small
     * enough to keep worst-case CPU under ~1s on production hardware.
     */
    public const LEVENSHTEIN_MAX_BYTES = 32 * 1024;

    /**
     * Hard cap on accepted input. Anything larger is rejected at the AJAX
     * boundary (400 ERR_INPUT_TOO_LARGE) so we never persist multi-megabyte
     * blobs to the audit table.
     */
    public const INPUT_HARD_CAP_BYTES = 16 * 1024;

    public function __construct(
        private readonly CryptoInterface $crypto,
        private readonly LangfuseScoreEmitterInterface $scoreEmitter,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Persist an edit-delta and emit Langfuse scores.
     *
     * @param string                 $traceId         32-char hex Langfuse trace ID from the briefing.
     * @param DoctorEditSurface      $surface         Which UI surface the edit came from.
     * @param string                 $fieldPath       Stable selector, e.g. 'actions[2]'.
     * @param string                 $draftId         UUIDv4 per action item — used as the score discriminator.
     * @param string                 $aiDraft         The original AI-proposed text (encrypted at rest).
     * @param ?string                $doctorFinal     The doctor's final text — null when outcome=Discarded.
     * @param DoctorEditOutcome      $outcome         accepted_unedited | accepted_edited | discarded.
     * @param int                    $userId          Reviewing physician's user_id.
     * @param int                    $pid             Patient id.
     * @param ?string                $workflowSession Optional 32-char hex workflow session id.
     * @param ?string                $promptVersion   Optional prompt registry version.
     * @param ?string                $modelId         Optional model id used for the briefing.
     */
    #[\Override]
    public function recordEdit(
        string $traceId,
        DoctorEditSurface $surface,
        string $fieldPath,
        string $draftId,
        string $aiDraft,
        ?string $doctorFinal,
        DoctorEditOutcome $outcome,
        int $userId,
        int $pid,
        ?string $workflowSession = null,
        ?string $promptVersion = null,
        ?string $modelId = null,
    ): void {
        // Discarded outcome MUST have a null doctor_final; the inverse must not.
        // Normalize here so callers cannot smuggle plaintext into a discard row.
        if ($outcome === DoctorEditOutcome::Discarded) {
            $doctorFinal = null;
        }

        $distance = $this->computeLevenshtein($aiDraft, $doctorFinal, $outcome);

        $row = [
            'draft_id'         => $draftId,
            'trace_id'         => $traceId,
            'workflow_session' => $workflowSession,
            'surface'          => $surface->value,
            'field_path'       => $fieldPath,
            'ai_draft'         => $this->encryptValue($aiDraft),
            'doctor_final'     => $this->encryptValue($doctorFinal),
            'outcome'          => $outcome->value,
            'levenshtein'      => $distance,
            'prompt_version'   => $promptVersion,
            'model_id'         => $modelId,
            'user_id'          => $userId,
            'pid'              => $pid,
            'created_at'       => $this->clock->now()->format('Y-m-d H:i:s.v'),
        ];

        $this->insertEditRow($row);

        $this->emitScores($traceId, $draftId, $outcome, $distance, $aiDraft, $doctorFinal);
    }

    // -----------------------------------------------------------------------
    // Protected helpers — overridable by test doubles
    // -----------------------------------------------------------------------

    /**
     * Encrypt a single field value. Returns null when $value is null.
     * Mirrors ChartWriteAuditService::encryptValue().
     */
    protected function encryptValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $encoded = json_encode(['v' => $value]);
        if ($encoded === false) {
            // Defensive: a string-typed value should always encode, but if
            // it does not (e.g. invalid UTF-8 sequences) we degrade to an
            // empty wrapper rather than persist plaintext.
            $encoded = '{"v":""}';
        }
        return $this->crypto->encryptStandard($encoded);
    }

    /**
     * Insert one row into copilot_doctor_edits. Uses the modern
     * QueryUtils::sqlInsert() helper (the legacy global sqlInsert() is
     * deprecated by PHPStan rule openemr.deprecatedSqlFunction).
     *
     * @param array<string, mixed> $row
     */
    protected function insertEditRow(array $row): int
    {
        $fields       = array_keys($row);
        $placeholders = array_fill(0, count($fields), '?');
        $params       = array_values($row);

        $sql = sprintf(
            'INSERT INTO copilot_doctor_edits (%s) VALUES (%s)',
            implode(', ', $fields),
            implode(', ', $placeholders)
        );

        return (int) QueryUtils::sqlInsert($sql, $params);
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * Compute Levenshtein distance with a hard size cap.
     *
     * Behaviour:
     *   - Discarded outcome → distance is the length of the AI draft (the
     *     entire proposal was effectively deleted).
     *   - Either side > LEVENSHTEIN_MAX_BYTES → return null and warn. The
     *     row still records the outcome; only the metric is dropped.
     *   - Otherwise return the actual edit distance in characters.
     *
     * Uses byte length (strlen) for the cap check because levenshtein() works
     * on bytes too — a UTF-8 multibyte cluster shows up as multiple "edits"
     * but the cap is about CPU cost, not semantics.
     */
    private function computeLevenshtein(
        string $aiDraft,
        ?string $doctorFinal,
        DoctorEditOutcome $outcome,
    ): ?int {
        if ($outcome === DoctorEditOutcome::Discarded) {
            return strlen($aiDraft);
        }

        if ($doctorFinal === null) {
            // Defensive: non-discard outcome with null final — count as full delete.
            return strlen($aiDraft);
        }

        if (
            strlen($aiDraft) > self::LEVENSHTEIN_MAX_BYTES
            || strlen($doctorFinal) > self::LEVENSHTEIN_MAX_BYTES
        ) {
            $this->logger->warning('ClinicalCoPilot: doctor edit metric skipped (input too large)', [
                'ai_draft_bytes'     => strlen($aiDraft),
                'doctor_final_bytes' => strlen($doctorFinal),
                'max_bytes'          => self::LEVENSHTEIN_MAX_BYTES,
            ]);
            return null;
        }

        return levenshtein($aiDraft, $doctorFinal);
    }

    /**
     * Emit the two Langfuse scores. Plaintext is NEVER included — only the
     * outcome enum value and the integer distance leave this method.
     */
    private function emitScores(
        string $traceId,
        string $draftId,
        DoctorEditOutcome $outcome,
        ?int $distance,
        string $aiDraft,
        ?string $doctorFinal,
    ): void {
        // Outcome score: CATEGORICAL — one row per (trace, name, draft_id).
        $this->scoreEmitter->emitTraceScore(
            traceId: $traceId,
            name: 'copilot_doctor_edit_outcome',
            value: $outcome->value,
            dataType: 'CATEGORICAL',
            comment: null,
            discriminator: $draftId,
        );

        if ($distance === null) {
            // Skipped distance — the warning was already logged in computeLevenshtein().
            return;
        }

        // Normalize distance to 0..1 by the larger of the two byte lengths.
        // A complete deletion → 1.0; a tiny tweak on a long draft → near 0.
        $maxLen = max(
            strlen($aiDraft),
            $doctorFinal !== null ? strlen($doctorFinal) : 0,
        );
        $normalized = $maxLen > 0 ? min(1.0, $distance / $maxLen) : 0.0;

        $this->scoreEmitter->emitTraceScore(
            traceId: $traceId,
            name: 'copilot_doctor_edit_distance',
            value: $normalized,
            dataType: 'NUMERIC',
            comment: null,
            discriminator: $draftId,
        );
    }
}
