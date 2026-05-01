<?php

/**
 * ChartWriteAuditServiceInterface — contract for audit-first chart-write logging.
 *
 * Implementations must record three ordered events for every AI-driven chart change:
 *   1. proposal  — when the AI surfaces a suggestion to the doctor
 *   2. approval  — when the doctor accepts / rejects / modifies the suggestion
 *   3. write     — when the chart row is committed; wraps the actual DB write in a
 *                  transaction so that audit failure rolls back the chart change
 *
 * The Null implementation is the safe default used in test contexts and when the
 * audit table is unavailable. The concrete implementation adds AES-256 encryption
 * on before/after values and enforces the audit-first transaction ordering.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Audit;

interface ChartWriteAuditServiceInterface
{
    /**
     * Record that the AI agent produced a chart-write proposal for doctor review.
     *
     * @return int The id of the inserted audit row (0 for the Null implementation).
     */
    public function recordProposal(ApprovedChartWrite $write): int;

    /**
     * Record the doctor's approval decision (approved / rejected / modified).
     *
     * @return int The id of the inserted audit row (0 for the Null implementation).
     */
    public function recordApproval(ApprovedChartWrite $write): int;

    /**
     * Wrap a chart-write callback in an audit-first transaction.
     *
     * The audit row is inserted BEFORE the callback runs so that the transaction
     * can be rolled back atomically if the callback throws. On success the
     * callback's return value (the new chart row id) is captured in the result.
     *
     * @param ApprovedChartWrite $write    Audit context for the write event.
     * @param callable           $writeCallback  Performs the actual chart DB write.
     *                                           Must return the new row id (int).
     *                                           Any throwable causes a rollback.
     * @return ChartWriteResult
     */
    public function recordWrite(ApprovedChartWrite $write, callable $writeCallback): ChartWriteResult;
}
