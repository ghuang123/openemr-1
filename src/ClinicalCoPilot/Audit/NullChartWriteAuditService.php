<?php

/**
 * NullChartWriteAuditService — no-op implementation of ChartWriteAuditServiceInterface.
 *
 * Safe default for test contexts and for environments where the copilot_chart_audit
 * table is not yet provisioned. recordProposal/recordApproval always return 0
 * (no audit row written). recordWrite still invokes the callback so that chart
 * writes continue to work even when auditing is disabled.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Audit;

final class NullChartWriteAuditService implements ChartWriteAuditServiceInterface
{
    /**
     * No-op: returns 0 without touching the database.
     */
    public function recordProposal(ApprovedChartWrite $write): int
    {
        return 0;
    }

    /**
     * No-op: returns 0 without touching the database.
     */
    public function recordApproval(ApprovedChartWrite $write): int
    {
        return 0;
    }

    /**
     * Invokes the callback and returns a success result. On exception, returns
     * a failure result — no audit row is written either way.
     */
    public function recordWrite(ApprovedChartWrite $write, callable $writeCallback): ChartWriteResult
    {
        try {
            $chartRowId = (int) $writeCallback();
            return new ChartWriteResult('success', null, $chartRowId, null);
        } catch (\Throwable $e) {
            return new ChartWriteResult('failure', null, null, $e->getMessage());
        }
    }
}
