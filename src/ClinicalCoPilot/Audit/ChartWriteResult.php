<?php

/**
 * ChartWriteResult — immutable value object returned by
 * ChartWriteAuditServiceInterface::recordWrite().
 *
 * Callers inspect $outcome to decide whether the chart write succeeded.
 * On failure, $failureReason contains the exception message; on success,
 * $chartRowId contains the new row id from the target chart table and
 * $auditEventId contains the id of the audit row that was recorded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Audit;

/**
 * Result of a ChartWriteAuditService::recordWrite() call.
 */
final class ChartWriteResult
{
    public function __construct(
        /** 'success' or 'failure'. */
        public readonly string $outcome,

        /** Id of the copilot_chart_audit row that was inserted. Null when the audit insert itself failed. */
        public readonly ?int $auditEventId,

        /** Id of the row written to the target chart table (e.g. lists.id). Null on failure. */
        public readonly ?int $chartRowId,

        /** Exception message when $outcome is 'failure'. Null on success. */
        public readonly ?string $failureReason,
    ) {
    }
}
