<?php

/**
 * ChartWriteAuditService — encrypted, audit-first chart-write logger.
 *
 * Records three ordered audit events per AI-driven chart change:
 *   1. proposal  — the AI produced a suggestion
 *   2. approval  — the doctor accepted / rejected / modified it
 *   3. write     — the chart row was committed (wrapped in a transaction)
 *
 * Design choices:
 *   - before_value and after_value are AES-256-CBC encrypted before storage
 *     so that PHI at rest in the audit table is not cleartext.
 *   - The audit row for a 'write' event is inserted BEFORE the caller's
 *     writeCallback runs. If the callback throws, both the audit row and the
 *     chart change are rolled back atomically (audit-first-then-write).
 *   - A best-effort failure-event insert (after rollback) is wrapped in its
 *     own try/catch so it can never propagate an exception to the caller.
 *   - All actual SQL calls are isolated in protected methods so that the
 *     FakeChartWriteAuditService test double can override them without a
 *     real database connection.
 *
 * Usage:
 *   $svc = new ChartWriteAuditService(new CryptoGen($passphrase));
 *   $proposalEventId = $svc->recordProposal($approvedWrite);
 *   $approvalEventId = $svc->recordApproval($approvedWrite);
 *   $result = $svc->recordWrite($approvedWrite, fn() => $listService->insert(...));
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Audit;

use OpenEMR\Common\Crypto\CryptoInterface;

class ChartWriteAuditService implements ChartWriteAuditServiceInterface
{
    public function __construct(
        private readonly CryptoInterface $crypto,
    ) {
    }

    // -----------------------------------------------------------------------
    // Public interface
    // -----------------------------------------------------------------------

    /**
     * Record that the AI produced a chart-write proposal.
     */
    public function recordProposal(ApprovedChartWrite $write): int
    {
        return $this->insertAuditRow($this->buildRow($write, 'proposal', 'success'));
    }

    /**
     * Record the doctor's approval decision.
     */
    public function recordApproval(ApprovedChartWrite $write): int
    {
        return $this->insertAuditRow($this->buildRow($write, 'approval', 'success'));
    }

    /**
     * Wrap the chart-write callback in an audit-first transaction.
     *
     * Flow:
     *   beginTransaction()
     *   → insertAuditRow (write event, outcome=success placeholder)
     *   → $writeCallback()
     *   → commitTransaction()
     *   → return ChartWriteResult(success, auditId, chartRowId)
     *
     * On exception:
     *   → rollbackTransaction()
     *   → best-effort insertAuditRow (failure event) — never throws
     *   → return ChartWriteResult(failure, null, null, message)
     */
    public function recordWrite(ApprovedChartWrite $write, callable $writeCallback): ChartWriteResult
    {
        $this->beginTransaction();

        try {
            $row = $this->buildRow($write, 'write', 'success');
            $auditId = $this->insertAuditRow($row);

            $chartRowId = (int) $writeCallback();

            $this->commitTransaction();

            return new ChartWriteResult('success', $auditId, $chartRowId, null);
        } catch (\Throwable $e) {
            $this->rollbackTransaction();

            $exceptionMessage = $e->getMessage();

            // Best-effort: record a failure event. This runs outside the rolled-back
            // transaction, so it uses its own implicit auto-commit context.
            try {
                $failureRow = $this->buildRow($write, 'write', 'failure');
                $failureRow['failure_reason'] = substr($exceptionMessage, 0, 512);
                $this->insertAuditRow($failureRow);
            } catch (\Throwable $inner) {
                // Never propagate — just log and continue.
                error_log(
                    'ChartWriteAuditService: failure-event insert failed: ' . $inner->getMessage()
                );
            }

            return new ChartWriteResult('failure', null, null, $exceptionMessage);
        }
    }

    /**
     * Decrypt a value previously encrypted by this service.
     * Useful for tests and future audit readers.
     *
     * Upstream CryptoGen::decryptStandard returns false on failure (e.g. wrong
     * key, malformed ciphertext). Normalize to null so callers can null-check.
     */
    public function decrypt(string $encryptedValue): ?string
    {
        $result = $this->crypto->decryptStandard($encryptedValue);
        return $result === false ? null : $result;
    }

    // -----------------------------------------------------------------------
    // Protected helpers — overridable by test doubles
    // -----------------------------------------------------------------------

    /**
     * Encrypt a single field value. Returns null when $value is null
     * (caller must not pass null to encryptStandard).
     */
    protected function encryptValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return $this->crypto->encryptStandard(json_encode(['v' => $value]));
    }

    /**
     * Insert one row into copilot_chart_audit and return the new row id.
     *
     * Uses the global sqlInsert() helper from library/sql.inc.php — the same
     * function used throughout PostVisitChartWriter and the rest of CoPilot.
     *
     * @param array<string, mixed> $row
     */
    protected function insertAuditRow(array $row): int
    {
        $fields       = array_keys($row);
        $placeholders = array_fill(0, count($fields), '?');
        $params       = array_values($row);

        $sql = sprintf(
            'INSERT INTO copilot_chart_audit (%s) VALUES (%s)',
            implode(', ', $fields),
            implode(', ', $placeholders)
        );

        return (int) sqlInsert($sql, $params);
    }

    protected function beginTransaction(): void
    {
        sqlBeginTrans();
    }

    protected function commitTransaction(): void
    {
        sqlCommitTrans();
    }

    protected function rollbackTransaction(): void
    {
        sqlRollbackTrans();
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * Build the column→value array for an audit row. Null values are kept as
     * null in the DB (no encryption call for null fields).
     *
     * @return array<string, mixed>
     */
    private function buildRow(ApprovedChartWrite $write, string $eventType, string $outcome): array
    {
        return [
            'event_type'      => $eventType,
            'user_id'         => $write->userId,
            'agent_id'        => $write->agentId,
            'agent_version'   => $write->agentVersion,
            'prompt_version'  => $write->promptVersion,
            'pid'             => $write->pid,
            'section'         => $write->section,
            'field'           => $write->field,
            'before_value'    => $this->encryptValue($write->beforeValue),
            'after_value'     => $this->encryptValue($write->afterValue),
            'approval_action' => $write->approvalAction,
            'parent_event_id' => $write->parentEventId,
            'trace_id'        => $write->traceId,
            'proposal_id'     => $write->proposalId,
            'outcome'         => $outcome,
            'failure_reason'  => null,
            'created_at'      => date('Y-m-d H:i:s.') . substr(microtime(), 2, 3),
        ];
    }
}
