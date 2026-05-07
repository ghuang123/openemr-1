<?php

/**
 * AnswerReviewService — persists doctor helpfulness feedback for a briefing
 * or clarify answer and emits a native Langfuse score on that answer's trace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class AnswerReviewService
{
    public const OUTCOME_HELPFUL = 'helpful';
    public const OUTCOME_NOT_HELPFUL = 'not_helpful';

    public function __construct(
        private readonly ObservabilityServiceInterface $observability,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{ok: bool, id: int|null, outcome: string, idempotent: bool, reviewed_at_utc: string}
     */
    public function record(string $traceId, int $pid, int $userId, string $outcome): array
    {
        $this->assertTraceId($traceId);
        $this->assertOutcome($outcome);

        $now = gmdate('Y-m-d H:i:s');
        $existing = \sqlQuery(
            'SELECT id, outcome FROM copilot_answer_review WHERE trace_id = ? AND user_id = ? LIMIT 1',
            [$traceId, $userId],
        );

        $id = null;
        $idempotent = false;
        if (is_array($existing) && isset($existing['id'])) {
            $id = (int) $existing['id'];
            $idempotent = (string) ($existing['outcome'] ?? '') === $outcome;
            if (!$idempotent) {
                \sqlStatement(
                    'UPDATE copilot_answer_review SET outcome = ?, pid = ?, updated_at_utc = ? WHERE id = ?',
                    [$outcome, $pid, $now, $id],
                );
            }
        } else {
            $id = (int) QueryUtils::sqlInsert(
                'INSERT INTO copilot_answer_review (trace_id, pid, user_id, outcome, created_at_utc, updated_at_utc)'
                . ' VALUES (?, ?, ?, ?, ?, ?)',
                [$traceId, $pid, $userId, $outcome, $now, $now],
            );
        }

        $this->emitHelpfulnessScore($traceId, $pid, $userId, $outcome);

        return [
            'ok' => true,
            'id' => $id,
            'outcome' => $outcome,
            'idempotent' => $idempotent,
            'reviewed_at_utc' => $now,
        ];
    }

    private function assertTraceId(string $traceId): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $traceId)) {
            throw new \InvalidArgumentException('trace_id must be a 32-character lowercase hex Langfuse trace id');
        }
    }

    private function assertOutcome(string $outcome): void
    {
        if (!in_array($outcome, [self::OUTCOME_HELPFUL, self::OUTCOME_NOT_HELPFUL], true)) {
            throw new \InvalidArgumentException('outcome must be helpful or not_helpful');
        }
    }

    private function emitHelpfulnessScore(string $traceId, int $pid, int $userId, string $outcome): void
    {
        try {
            $this->observability->emitTraceScore(
                name: 'copilot_helpfulness',
                value: $outcome === self::OUTCOME_HELPFUL ? 1.0 : 0.0,
                dataType: 'NUMERIC',
                comment: sprintf('answer_review=%s | pid=%d | user=%d', $outcome, $pid, $userId),
                traceId: $traceId,
                discriminator: 'user_' . $userId,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ClinicalCoPilot answer_review score emission failed', [
                'error' => $e->getMessage(),
                'trace_id' => $traceId,
                'user_id' => $userId,
            ]);
        }
    }
}
