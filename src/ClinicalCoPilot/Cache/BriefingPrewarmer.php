<?php

/**
 * BriefingPrewarmer — pre-populates the briefing cache so the doctor's first
 * panel-open is a cache hit (~50–150 ms) instead of a cold generation
 * (~4–8 s). Triggered after a nurse saves vitals on a patient with an
 * active appointment in the next 24 hours.
 *
 * Eligibility (in order, all must pass):
 *   1. Feature flag `COPILOT_PREWARM_ON_VITALS_SAVE=1`
 *   2. The patient has a non-cancelled appointment within
 *      `COPILOT_PREWARM_HORIZON_HOURS` (default 24)
 *   3. The briefing cache does not already have a fresh row for this pid
 *   4. No prior prewarm attempt for this pid in the last
 *      `COPILOT_PREWARM_RATE_LIMIT_SECONDS` (default 300 = 5 min)
 *
 * On success, the prewarmer invokes the supplied "briefing invoker" callable
 * which is expected to call `CoPilotService::getBriefing(...)` with an empty
 * token (synthetic session — already permitted by `CoPilotSessionManager` for
 * server-to-server flows). Any exception from the invoker is swallowed and
 * logged: a failed prewarm must never break the vitals-save response.
 *
 * Telemetry emitted (always, regardless of triggered/skipped):
 *   span attribute: openemr.copilot.prewarm.triggered  (bool)
 *   span attribute: openemr.copilot.prewarm.duration_ms (int)
 *   span attribute: openemr.copilot.prewarm.success    (bool)
 *   event:          clinical_copilot.briefing_prewarmed
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Log\LoggerInterface;

final class BriefingPrewarmer
{
    public const FLAG_ENV                = 'COPILOT_PREWARM_ON_VITALS_SAVE';
    public const HORIZON_HOURS_ENV       = 'COPILOT_PREWARM_HORIZON_HOURS';
    public const RATE_LIMIT_SECONDS_ENV  = 'COPILOT_PREWARM_RATE_LIMIT_SECONDS';

    public const DEFAULT_HORIZON_HOURS      = 24;
    public const DEFAULT_RATE_LIMIT_SECONDS = 300;

    public const SKIP_FLAG_DISABLED        = 'flag_disabled';
    public const SKIP_NO_UPCOMING_APPT     = 'no_upcoming_appointment';
    public const SKIP_CACHE_FRESH          = 'cache_fresh';
    public const SKIP_RATE_LIMITED         = 'rate_limited';
    public const SKIP_INVALID_PID          = 'invalid_pid';
    public const SKIP_INVOKER_FAILED       = 'invoker_failed';
    public const SKIP_NONE                 = 'invoked';

    /**
     * @param callable(int, int):void $briefingInvoker  Receives (userId, pid)
     *   and is expected to call CoPilotService::getBriefing() with an empty
     *   token. Closures are preferred over a bound CoPilotService instance
     *   so isolated tests can pass a no-op stand-in. The invoker MUST NOT
     *   throw; if it does, the prewarmer logs and reports success=false.
     */
    public function __construct(
        private readonly BriefingCacheFreshnessProbe $cache,
        private readonly UpcomingAppointmentChecker  $appointmentChecker,
        private readonly PrewarmRateLimiter          $rateLimiter,
        private readonly ObservabilityServiceInterface $observability,
        private readonly LoggerInterface             $logger,
        private readonly mixed                       $briefingInvoker,
    ) {
        if (!is_callable($this->briefingInvoker)) {
            throw new \InvalidArgumentException(
                'BriefingPrewarmer requires a callable briefingInvoker',
            );
        }
    }

    /**
     * Runs the eligibility chain and, when all gates pass, invokes the
     * briefing-generation closure. Returns the outcome reason (one of the
     * SKIP_* constants, or SKIP_NONE when invocation succeeded).
     *
     * Never throws — all internal failures are logged and converted to a
     * skip reason. The vitals-save flow must continue regardless.
     */
    public function prewarm(int $userId, int $pid): string
    {
        if ($pid <= 0 || $userId <= 0) {
            $this->emit($pid, false, 0, false, self::SKIP_INVALID_PID);
            return self::SKIP_INVALID_PID;
        }

        if (!self::flagEnabled()) {
            $this->emit($pid, false, 0, false, self::SKIP_FLAG_DISABLED);
            return self::SKIP_FLAG_DISABLED;
        }

        $horizonHours = self::horizonHours();
        if (!$this->appointmentChecker->hasUpcomingAppointment($pid, $horizonHours)) {
            $this->emit($pid, false, 0, false, self::SKIP_NO_UPCOMING_APPT);
            return self::SKIP_NO_UPCOMING_APPT;
        }

        if ($this->cache->hasFreshEntryForPid($pid)) {
            $this->emit($pid, false, 0, false, self::SKIP_CACHE_FRESH);
            return self::SKIP_CACHE_FRESH;
        }

        $rateLimitSeconds = self::rateLimitSeconds();
        if (!$this->rateLimiter->tryAcquire($pid, $rateLimitSeconds)) {
            $this->emit($pid, false, 0, false, self::SKIP_RATE_LIMITED);
            return self::SKIP_RATE_LIMITED;
        }

        // All gates passed — run the actual briefing generation. Use an
        // empty token: CoPilotSessionManager::validate('', userId, pid)
        // returns a synthetic in-memory session for server-to-server use.
        $startNs = hrtime(true);
        $invoker = $this->briefingInvoker;
        $success = true;
        try {
            /** @var callable(int, int):void $invoker */
            $invoker($userId, $pid);
        } catch (\RuntimeException $e) {
            // CoPilotException, InvalidSessionException, VerificationBlocked
            // all extend \RuntimeException; Anthropic API and DB failures land
            // here too. Narrowing satisfies ForbiddenCatchTypeRule —
            // \Error / \LogicException correctly propagate.
            $success = false;
            $this->logger->warning('ClinicalCoPilot: prewarm invoker failed', [
                'exception' => $e,
                'pid'       => $pid,
            ]);
        }
        $durationMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        $reason = $success ? self::SKIP_NONE : self::SKIP_INVOKER_FAILED;
        $this->emit($pid, true, $durationMs, $success, $reason);
        return $reason;
    }

    private function emit(int $pid, bool $triggered, int $durationMs, bool $success, string $reason): void
    {
        $attrs = [
            'openemr.copilot.prewarm.triggered'   => $triggered,
            'openemr.copilot.prewarm.duration_ms' => $durationMs,
            'openemr.copilot.prewarm.success'     => $success,
            'openemr.copilot.prewarm.reason'      => $reason,
        ];

        try {
            $this->observability->setCurrentSpanAttributes($attrs);
            $this->observability->addEvent('clinical_copilot.briefing_prewarmed', $attrs);
        } catch (\RuntimeException $e) {
            // Telemetry failures are NEVER allowed to surface — the only
            // visible side-effect of a prewarm is the populated cache.
            // The OpenTelemetry SDK throws \RuntimeException on transport
            // problems; narrower than \Throwable to satisfy the
            // ForbiddenCatchTypeRule.
            $this->logger->warning('ClinicalCoPilot: prewarm telemetry emit failed', [
                'exception' => $e,
                'pid'       => $pid,
            ]);
        }

        $this->logger->info('ClinicalCoPilot: briefing prewarm decision', [
            'pid'         => $pid,
            'triggered'   => $triggered,
            'success'     => $success,
            'duration_ms' => $durationMs,
            'reason'      => $reason,
        ]);
    }

    public static function flagEnabled(): bool
    {
        $raw = getenv(self::FLAG_ENV);
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function horizonHours(): int
    {
        $raw = getenv(self::HORIZON_HOURS_ENV);
        if (is_string($raw) && $raw !== '' && ctype_digit(trim($raw))) {
            $value = (int) trim($raw);
            if ($value > 0 && $value <= 168) {
                return $value;
            }
        }
        return self::DEFAULT_HORIZON_HOURS;
    }

    public static function rateLimitSeconds(): int
    {
        $raw = getenv(self::RATE_LIMIT_SECONDS_ENV);
        if (is_string($raw) && $raw !== '' && ctype_digit(trim($raw))) {
            $value = (int) trim($raw);
            if ($value > 0 && $value <= 86400) {
                return $value;
            }
        }
        return self::DEFAULT_RATE_LIMIT_SECONDS;
    }
}
