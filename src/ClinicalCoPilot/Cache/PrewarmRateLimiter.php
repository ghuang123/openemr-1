<?php

/**
 * PrewarmRateLimiter — narrow interface for the BriefingPrewarmer's
 * "no more than once per pid per N seconds" guard.
 *
 * Implementations may persist to APCu, MySQL, Redis, etc. The interface
 * lets isolated tests substitute an in-memory fake without DB access.
 *
 * Contract:
 *   - tryAcquire(pid, ttlSeconds) returns true the FIRST time it is called
 *     for a given pid within a $ttlSeconds window; false on subsequent
 *     calls within that same window. The successful caller is responsible
 *     for the work being rate-limited.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

interface PrewarmRateLimiter
{
    public function tryAcquire(int $pid, int $ttlSeconds): bool;
}
