<?php

/**
 * SqlPrewarmRateLimiter — DB-backed implementation that allows at most one
 * pre-warm per pid per `$ttlSeconds`. Stored as a tiny `(pid, attempted_at)`
 * row in `copilot_prewarm_log`; entries older than the window are GC'd lazily
 * on each tryAcquire call.
 *
 * The mechanism is best-effort, not strict mutual exclusion: two concurrent
 * vitals saves for the same pid could both observe "no recent attempt" and
 * both proceed. That is acceptable here — both calls would then race on the
 * BriefingCache `INSERT … ON DUPLICATE KEY UPDATE` which is idempotent.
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

final class SqlPrewarmRateLimiter implements PrewarmRateLimiter
{
    private const TABLE = 'copilot_prewarm_log';

    private static bool $tableReady = false;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function tryAcquire(int $pid, int $ttlSeconds): bool
    {
        if ($pid <= 0 || $ttlSeconds <= 0) {
            return false;
        }
        if (!$this->ensureTable()) {
            // Fail-open in dev environments that cannot create the table:
            // returning false would silently disable prewarm everywhere.
            // Returning true lets the caller proceed; rate-limit semantics
            // are best-effort by design.
            return true;
        }

        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT 1 FROM ' . self::TABLE
                . ' WHERE pid = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND) LIMIT 1',
                [$pid, $ttlSeconds],
                noLog: true,
            );
            if (count($rows) > 0) {
                return false;
            }

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO ' . self::TABLE . ' (pid, attempted_at) VALUES (?, UTC_TIMESTAMP())'
                . ' ON DUPLICATE KEY UPDATE attempted_at = UTC_TIMESTAMP()',
                [$pid],
            );
            // Lazy GC: keep the table tiny — only rows newer than 24h are
            // ever consulted, and even those are bounded by active panel.
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM ' . self::TABLE . ' WHERE attempted_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)',
                [],
            );
        } catch (\RuntimeException $e) {
            // QueryUtils raises SqlQueryException (extends \RuntimeException)
            // on driver/connection failure; narrowing avoids the baseline.
            $this->logger->warning('ClinicalCoPilot: prewarm rate limiter failed', ['exception' => $e]);
            return false;
        }

        return true;
    }

    private function ensureTable(): bool
    {
        if (self::$tableReady) {
            return true;
        }

        try {
            QueryUtils::sqlStatementThrowException(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
                . '  pid          BIGINT   NOT NULL,'
                . '  attempted_at DATETIME NOT NULL,'
                . '  PRIMARY KEY (pid),'
                . '  INDEX idx_attempted_at (attempted_at)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
                [],
            );
            self::$tableReady = true;
            return true;
        } catch (\RuntimeException $e) {
            $this->logger->warning('ClinicalCoPilot: prewarm log table init failed', ['exception' => $e]);
            return false;
        }
    }
}
