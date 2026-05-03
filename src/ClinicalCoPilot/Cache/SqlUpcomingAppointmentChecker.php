<?php

/**
 * SqlUpcomingAppointmentChecker — production implementation backed by the
 * `openemr_postcalendar_events` table. Returns true when the patient has at
 * least one appointment whose start (`pc_eventDate` + `pc_startTime`) falls
 * between now and now + $hours, and whose status is not cancelled / no-show.
 *
 * Excluded statuses follow the same convention used elsewhere in OpenEMR:
 *   - '*' — cancelled
 *   - '?' — no-show
 *   - '<' — left without being seen
 *   - 'x' — cancelled-billed (defensive; rarely set)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final class SqlUpcomingAppointmentChecker implements UpcomingAppointmentChecker
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function hasUpcomingAppointment(int $pid, int $hours): bool
    {
        if ($pid <= 0 || $hours <= 0) {
            return false;
        }

        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT 1 FROM openemr_postcalendar_events'
                . ' WHERE pc_pid = ?'
                . " AND COALESCE(pc_apptstatus, '') NOT IN ('*', '?', '<', 'x')"
                . ' AND TIMESTAMP(pc_eventDate, COALESCE(pc_startTime, "00:00:00")) BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL ? HOUR)'
                . ' LIMIT 1',
                [$pid, $hours],
                noLog: true,
            );
        } catch (\RuntimeException $e) {
            // QueryUtils raises SqlQueryException (extends \RuntimeException)
            // on driver/connection failure; narrowing avoids the baseline.
            $this->logger->warning('ClinicalCoPilot: prewarm appointment lookup failed', [
                'exception' => $e,
                'pid'       => $pid,
            ]);
            return false;
        }

        return count($rows) > 0;
    }
}
