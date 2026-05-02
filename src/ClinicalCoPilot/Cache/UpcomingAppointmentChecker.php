<?php

/**
 * UpcomingAppointmentChecker — narrow interface used by BriefingPrewarmer.
 *
 * Returns true when the patient has at least one active (non-cancelled,
 * non-no-show) appointment scheduled within the next $hours. Implementations
 * are expected to read from `openemr_postcalendar_events`; the interface
 * exists purely so isolated tests can inject an in-memory fake without
 * pulling in the full DB layer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

interface UpcomingAppointmentChecker
{
    public function hasUpcomingAppointment(int $pid, int $hours): bool;
}
