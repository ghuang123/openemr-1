<?php

/**
 * BriefingCacheFreshnessProbe — narrow read-only view of BriefingCache used
 * by BriefingPrewarmer. Lets isolated tests inject an in-memory fake without
 * touching the DB-backed BriefingCache.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

interface BriefingCacheFreshnessProbe
{
    public function hasFreshEntryForPid(int $pid): bool;
}
