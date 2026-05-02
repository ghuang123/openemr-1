<?php

/**
 * BriefingPrewarmerTest — isolated unit tests for the post-vitals briefing
 * pre-warm gating logic.
 *
 * Covers all five eligibility branches plus the happy path:
 *   - testSkipsWhenFlagDisabled
 *   - testSkipsWhenNoUpcomingAppointment
 *   - testSkipsWhenCacheStillFresh
 *   - testRateLimitsToOncePer5Min
 *   - testInvokesGetBriefingWhenAllConditionsMet
 *
 * No DB dependencies — every collaborator (cache, appointment checker, rate
 * limiter, observability, briefing invoker) is replaced with an in-memory
 * fake declared in this file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Cache\BriefingCacheFreshnessProbe;
use OpenEMR\ClinicalCoPilot\Cache\BriefingPrewarmer;
use OpenEMR\ClinicalCoPilot\Cache\PrewarmRateLimiter;
use OpenEMR\ClinicalCoPilot\Cache\UpcomingAppointmentChecker;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class BriefingPrewarmerTest extends TestCase
{
    private const PID     = 7;
    private const USER_ID = 42;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        // Capture and clear all three env vars the prewarmer reads so each
        // test starts from a known baseline.
        foreach (
            [
                BriefingPrewarmer::FLAG_ENV,
                BriefingPrewarmer::HORIZON_HOURS_ENV,
                BriefingPrewarmer::RATE_LIMIT_SECONDS_ENV,
            ] as $name
        ) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    // -----------------------------------------------------------------
    // testSkipsWhenFlagDisabled
    // -----------------------------------------------------------------

    public function testSkipsWhenFlagDisabled(): void
    {
        // Default state: flag unset => disabled. No invoker call expected.
        $invoker = $this->makeRecordingInvoker();
        $prewarmer = $this->makePrewarmer(
            cacheFresh: false,
            hasAppt: true,
            rateLimiterAcquireResult: true,
            invoker: $invoker['callable'],
        );

        $reason = $prewarmer->prewarm(self::USER_ID, self::PID);

        $this->assertSame(BriefingPrewarmer::SKIP_FLAG_DISABLED, $reason);
        $this->assertSame(0, $invoker['count']->value, 'briefingInvoker must not be called when flag is disabled');
    }

    // -----------------------------------------------------------------
    // testSkipsWhenNoUpcomingAppointment
    // -----------------------------------------------------------------

    public function testSkipsWhenNoUpcomingAppointment(): void
    {
        putenv(BriefingPrewarmer::FLAG_ENV . '=1');

        $invoker = $this->makeRecordingInvoker();
        $prewarmer = $this->makePrewarmer(
            cacheFresh: false,
            hasAppt: false,
            rateLimiterAcquireResult: true,
            invoker: $invoker['callable'],
        );

        $reason = $prewarmer->prewarm(self::USER_ID, self::PID);

        $this->assertSame(BriefingPrewarmer::SKIP_NO_UPCOMING_APPT, $reason);
        $this->assertSame(0, $invoker['count']->value, 'No appointment in 24h => no LLM cost');
    }

    // -----------------------------------------------------------------
    // testSkipsWhenCacheStillFresh
    // -----------------------------------------------------------------

    public function testSkipsWhenCacheStillFresh(): void
    {
        putenv(BriefingPrewarmer::FLAG_ENV . '=1');

        $invoker = $this->makeRecordingInvoker();
        $prewarmer = $this->makePrewarmer(
            cacheFresh: true,
            hasAppt: true,
            rateLimiterAcquireResult: true,
            invoker: $invoker['callable'],
        );

        $reason = $prewarmer->prewarm(self::USER_ID, self::PID);

        $this->assertSame(BriefingPrewarmer::SKIP_CACHE_FRESH, $reason);
        $this->assertSame(0, $invoker['count']->value, 'A fresh cache row already exists => no prewarm needed');
    }

    // -----------------------------------------------------------------
    // testRateLimitsToOncePer5Min
    // -----------------------------------------------------------------

    public function testRateLimitsToOncePer5Min(): void
    {
        putenv(BriefingPrewarmer::FLAG_ENV . '=1');

        $invoker    = $this->makeRecordingInvoker();
        $rateLimit  = new InMemoryPrewarmRateLimiter();
        $prewarmer = new BriefingPrewarmer(
            cache:              new InMemoryCacheProbe(false),
            appointmentChecker: new InMemoryAppointmentChecker(true),
            rateLimiter:        $rateLimit,
            observability:      new NullObservabilityService(),
            logger:             new NullLogger(),
            briefingInvoker:    $invoker['callable'],
        );

        // First call within the window: should proceed.
        $first = $prewarmer->prewarm(self::USER_ID, self::PID);
        $this->assertSame(BriefingPrewarmer::SKIP_NONE, $first);
        $this->assertSame(1, $invoker['count']->value);

        // Second call while the prior attempt is still inside the
        // rate-limit window: must skip without re-invoking the LLM.
        $second = $prewarmer->prewarm(self::USER_ID, self::PID);
        $this->assertSame(BriefingPrewarmer::SKIP_RATE_LIMITED, $second);
        $this->assertSame(1, $invoker['count']->value, 'Second call must be rate-limited');

        // Different pid in same window: independent counter, must proceed.
        $different = $prewarmer->prewarm(self::USER_ID, self::PID + 1);
        $this->assertSame(BriefingPrewarmer::SKIP_NONE, $different);
        $this->assertSame(2, $invoker['count']->value);
    }

    // -----------------------------------------------------------------
    // testInvokesGetBriefingWhenAllConditionsMet
    // -----------------------------------------------------------------

    public function testInvokesGetBriefingWhenAllConditionsMet(): void
    {
        putenv(BriefingPrewarmer::FLAG_ENV . '=1');

        $invoker = $this->makeRecordingInvoker();
        $prewarmer = $this->makePrewarmer(
            cacheFresh: false,
            hasAppt: true,
            rateLimiterAcquireResult: true,
            invoker: $invoker['callable'],
        );

        $reason = $prewarmer->prewarm(self::USER_ID, self::PID);

        $this->assertSame(BriefingPrewarmer::SKIP_NONE, $reason);
        $this->assertSame(1, $invoker['count']->value);
        $this->assertSame(self::USER_ID, $invoker['lastUserId']->value);
        $this->assertSame(self::PID, $invoker['lastPid']->value);
    }

    // -----------------------------------------------------------------
    // Bonus: invoker exception is converted to SKIP_INVOKER_FAILED
    // -----------------------------------------------------------------

    public function testInvokerExceptionConvertsToInvokerFailed(): void
    {
        putenv(BriefingPrewarmer::FLAG_ENV . '=1');

        $invoker = static function (int $userId, int $pid): void {
            throw new \RuntimeException('LLM down');
        };
        $prewarmer = new BriefingPrewarmer(
            cache:              new InMemoryCacheProbe(false),
            appointmentChecker: new InMemoryAppointmentChecker(true),
            rateLimiter:        new InMemoryPrewarmRateLimiter(),
            observability:      new NullObservabilityService(),
            logger:             new NullLogger(),
            briefingInvoker:    $invoker,
        );

        $reason = $prewarmer->prewarm(self::USER_ID, self::PID);
        $this->assertSame(BriefingPrewarmer::SKIP_INVOKER_FAILED, $reason);
    }

    // -----------------------------------------------------------------
    // Static config helpers
    // -----------------------------------------------------------------

    public function testFlagDisabledByDefault(): void
    {
        $this->assertFalse(BriefingPrewarmer::flagEnabled());
    }

    public function testHorizonHoursDefaultsTo24(): void
    {
        $this->assertSame(24, BriefingPrewarmer::horizonHours());
    }

    public function testRateLimitSecondsDefaultsTo300(): void
    {
        $this->assertSame(300, BriefingPrewarmer::rateLimitSeconds());
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @return array{
     *   callable: callable(int, int): void,
     *   count: \stdClass,
     *   lastUserId: \stdClass,
     *   lastPid: \stdClass
     * }
     */
    private function makeRecordingInvoker(): array
    {
        $count      = new \stdClass();
        $count->value = 0;
        $lastUserId = new \stdClass();
        $lastUserId->value = -1;
        $lastPid    = new \stdClass();
        $lastPid->value = -1;

        $callable = static function (int $userId, int $pid) use ($count, $lastUserId, $lastPid): void {
            $count->value++;
            $lastUserId->value = $userId;
            $lastPid->value    = $pid;
        };

        return [
            'callable'   => $callable,
            'count'      => $count,
            'lastUserId' => $lastUserId,
            'lastPid'    => $lastPid,
        ];
    }

    /**
     * @param callable(int, int): void $invoker
     */
    private function makePrewarmer(
        bool $cacheFresh,
        bool $hasAppt,
        bool $rateLimiterAcquireResult,
        callable $invoker,
    ): BriefingPrewarmer {
        return new BriefingPrewarmer(
            cache:              new InMemoryCacheProbe($cacheFresh),
            appointmentChecker: new InMemoryAppointmentChecker($hasAppt),
            rateLimiter:        new ConstantPrewarmRateLimiter($rateLimiterAcquireResult),
            observability:      new NullObservabilityService(),
            logger:             new NullLogger(),
            briefingInvoker:    $invoker,
        );
    }
}

// ---------------------------------------------------------------------
// In-memory fakes (file-private)
// ---------------------------------------------------------------------

final class InMemoryCacheProbe implements BriefingCacheFreshnessProbe
{
    public function __construct(private readonly bool $fresh)
    {
    }

    #[\Override]
    public function hasFreshEntryForPid(int $pid): bool
    {
        return $this->fresh;
    }
}

final class InMemoryAppointmentChecker implements UpcomingAppointmentChecker
{
    public function __construct(private readonly bool $hasAppt)
    {
    }

    #[\Override]
    public function hasUpcomingAppointment(int $pid, int $hours): bool
    {
        return $this->hasAppt;
    }
}

final class ConstantPrewarmRateLimiter implements PrewarmRateLimiter
{
    public function __construct(private readonly bool $result)
    {
    }

    #[\Override]
    public function tryAcquire(int $pid, int $ttlSeconds): bool
    {
        return $this->result;
    }
}

final class InMemoryPrewarmRateLimiter implements PrewarmRateLimiter
{
    /** @var array<int, int> pid => first-acquired-unix-timestamp */
    private array $log = [];

    #[\Override]
    public function tryAcquire(int $pid, int $ttlSeconds): bool
    {
        $now = time();
        if (isset($this->log[$pid]) && ($now - $this->log[$pid]) < $ttlSeconds) {
            return false;
        }
        $this->log[$pid] = $now;
        return true;
    }
}
