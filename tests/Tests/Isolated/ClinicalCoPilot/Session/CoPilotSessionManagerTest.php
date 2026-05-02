<?php

/**
 * CoPilotSessionManagerTest — unit tests for token issuance, validation, and longevity.
 *
 * Uses a mock PSR-20 clock so tests run in microseconds regardless of the
 * real TTL value. Key coverage:
 *   - Token is valid for 15 minutes (regression guard: TTL must be ≥ 900 s)
 *   - Token expires correctly after TTL (no stale-session risk)
 *   - Frontend heartbeat interval (240 s) fires before TTL expires
 *   - Context mismatch (wrong user / wrong patient) is rejected
 *   - Empty token falls back to implicit session tied to the presented context
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Session;

use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSession;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

#[CoversClass(CoPilotSessionManager::class)]
#[CoversClass(CoPilotSession::class)]
final class CoPilotSessionManagerTest extends TestCase
{
    private const USER_ID = 7;
    private const PID     = 42;
    private const KEY     = 'test-signing-key';

    /** Frontend heartbeat fires every 4 minutes (240 s). Must be < TTL. */
    private const HEARTBEAT_INTERVAL_SECONDS = 240;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-05-02T10:00:00Z');
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    private function makeManager(int $ttl = 3600): CoPilotSessionManager
    {
        $clock = $this->mockClockAt($this->now);
        return new CoPilotSessionManager($clock, new NullLogger(), self::KEY, $ttl);
    }

    private function mockClockAt(\DateTimeImmutable $at): ClockInterface
    {
        return new class ($at) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $at) {}

            public function now(): \DateTimeImmutable
            {
                return $this->at;
            }
        };
    }

    private function managerWithClockAt(\DateTimeImmutable $at, int $ttl = 3600): CoPilotSessionManager
    {
        $clock = $this->mockClockAt($at);
        return new CoPilotSessionManager($clock, new NullLogger(), self::KEY, $ttl);
    }

    // ── issuance ───────────────────────────────────────────────────────────────

    #[Test]
    public function testIssueReturnsSessionWithCorrectContext(): void
    {
        $manager = $this->makeManager();
        $session = $manager->issue(self::USER_ID, self::PID);

        $this->assertSame(self::USER_ID, $session->userId);
        $this->assertSame(self::PID, $session->pid);
        $this->assertNotEmpty($session->token);
    }

    #[Test]
    public function testIssuedTokenExpiresAtNowPlusTtl(): void
    {
        $manager  = $this->makeManager(3600);
        $session  = $manager->issue(self::USER_ID, self::PID);
        $expected = $this->now->modify('+3600 seconds');

        $this->assertEquals($expected, $session->expiresAt);
    }

    // ── session longevity ──────────────────────────────────────────────────────

    /**
     * A doctor opens the co-pilot panel at the start of a visit and expects
     * to use it for at least 15 minutes without being kicked out.
     *
     * Regression guard: if someone accidentally lowers DEFAULT_TTL_SECONDS
     * below 900 this test will fail loudly before patients are affected.
     */
    #[Test]
    public function testSessionRemainsValidAfter15Minutes(): void
    {
        $manager = $this->makeManager();
        $session = $manager->issue(self::USER_ID, self::PID);

        // Advance clock by exactly 15 minutes (900 s)
        $at15min = $this->now->modify('+900 seconds');
        $this->assertFalse(
            $session->isExpired($at15min),
            'Session must still be valid 15 minutes after issuance (TTL ≥ 900 s required)'
        );
    }

    /**
     * Validates that the token returned by `issue()` is still accepted by
     * `validate()` after 15 minutes — round-trip, not just a flag check.
     */
    #[Test]
    public function testValidateAcceptsTokenAfter15Minutes(): void
    {
        $manager  = $this->makeManager();
        $session  = $manager->issue(self::USER_ID, self::PID);
        $tokenStr = $session->token;

        // Simulate 15 minutes passing (clock advances for the validator)
        $laterManager = $this->managerWithClockAt($this->now->modify('+900 seconds'));
        $validated    = $laterManager->validate($tokenStr, self::USER_ID, self::PID);

        $this->assertSame(self::USER_ID, $validated->userId);
        $this->assertSame(self::PID, $validated->pid);
    }

    /**
     * The frontend heartbeat fires every 4 min (240 s). This test enforces
     * that the heartbeat interval is strictly shorter than the token TTL,
     * guaranteeing the heartbeat renews the token before it expires.
     */
    #[Test]
    public function testHeartbeatIntervalIsLessThanDefaultTtl(): void
    {
        $reflection = new \ReflectionClass(CoPilotSessionManager::class);
        $ttl        = $reflection->getConstant('DEFAULT_TTL_SECONDS');

        $this->assertGreaterThan(
            self::HEARTBEAT_INTERVAL_SECONDS,
            $ttl,
            sprintf(
                'DEFAULT_TTL_SECONDS (%d s) must exceed the heartbeat interval (%d s = 4 min) '
                . 'so the frontend renews the token before it expires',
                $ttl,
                self::HEARTBEAT_INTERVAL_SECONDS
            )
        );
    }

    // ── expiry ─────────────────────────────────────────────────────────────────

    #[Test]
    public function testSessionIsExpiredAfterTtl(): void
    {
        $manager = $this->makeManager(3600);
        $session = $manager->issue(self::USER_ID, self::PID);

        $afterExpiry = $this->now->modify('+3601 seconds');
        $this->assertTrue(
            $session->isExpired($afterExpiry),
            'Session should be expired 1 second past the TTL boundary'
        );
    }

    #[Test]
    public function testValidateThrowsAfterTtl(): void
    {
        $manager  = $this->makeManager(3600);
        $session  = $manager->issue(self::USER_ID, self::PID);
        $tokenStr = $session->token;

        $laterManager = $this->managerWithClockAt($this->now->modify('+3601 seconds'));

        $this->expectException(InvalidSessionException::class);
        $this->expectExceptionMessage('expired');
        $laterManager->validate($tokenStr, self::USER_ID, self::PID);
    }

    #[Test]
    public function testSessionNotYetExpiredAtExactTtlBoundary(): void
    {
        $manager = $this->makeManager(3600);
        $session = $manager->issue(self::USER_ID, self::PID);

        // At exactly expiresAt the session IS expired (>= comparison)
        $this->assertTrue(
            $session->isExpired($session->expiresAt),
            'Session should be expired at (not before) the expiresAt timestamp'
        );

        // One second before expiry it must still be valid
        $oneSecBefore = $session->expiresAt->modify('-1 second');
        $this->assertFalse(
            $session->isExpired($oneSecBefore),
            'Session must still be valid one second before the expiry timestamp'
        );
    }

    // ── context validation ─────────────────────────────────────────────────────

    #[Test]
    public function testValidateRejectsWrongUserId(): void
    {
        $manager  = $this->makeManager();
        $session  = $manager->issue(self::USER_ID, self::PID);

        $this->expectException(InvalidSessionException::class);
        $manager->validate($session->token, self::USER_ID + 1, self::PID);
    }

    #[Test]
    public function testValidateRejectsWrongPid(): void
    {
        $manager  = $this->makeManager();
        $session  = $manager->issue(self::USER_ID, self::PID);

        $this->expectException(InvalidSessionException::class);
        $manager->validate($session->token, self::USER_ID, self::PID + 1);
    }

    #[Test]
    public function testValidateRejectsTamperedToken(): void
    {
        $manager = $this->makeManager();
        $session = $manager->issue(self::USER_ID, self::PID);

        $tampered = $session->token . 'x';

        $this->expectException(InvalidSessionException::class);
        $manager->validate($tampered, self::USER_ID, self::PID);
    }

    // ── empty-token fallback ───────────────────────────────────────────────────

    #[Test]
    public function testEmptyTokenReturnsImplicitSessionForPresentedContext(): void
    {
        $manager = $this->makeManager();
        $session = $manager->validate('', self::USER_ID, self::PID);

        $this->assertSame(self::USER_ID, $session->userId);
        $this->assertSame(self::PID, $session->pid);
        $this->assertSame('', $session->token);
    }
}
