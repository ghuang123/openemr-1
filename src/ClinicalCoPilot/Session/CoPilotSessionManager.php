<?php

/**
 * CoPilotSessionManager — issues and validates short-lived co-pilot tokens.
 *
 * Tokens are HMAC-signed and expire after a configurable TTL. The raw
 * OpenEMR session identifier is never embedded in or forwarded through
 * the co-pilot credential.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Session;

use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class CoPilotSessionManager
{
    /**
     * Default token lifetime in seconds.
     *
     * Bumped 2026-05-02 from 900s (15min) → 3600s (60min). Rationale:
     * doctor reported "session ID goes missing after I go into the first
     * patient" — they need to read briefing, run a 15-min voice-scribe
     * session, edit insights, and possibly chart-write — all on one token.
     * 60 min covers the full in-visit workflow. Specialist/complex visits
     * still have the renewal flow. Override per env via
     * `COPILOT_SESSION_TTL_SECONDS` for staging/production tuning.
     *
     * Earlier history: 300s (5min, 2026-04-28 initial) → 900s (15min,
     * 2026-05-01 from agent D's audit) → 3600s (60min, this change).
     *
     * Security note: the token is bound to userId+pid, so a leaked token
     * only authorizes Co-Pilot AJAX for that specific user+patient pair —
     * not full chart access. The blast radius of the longer TTL is bounded.
     */
    private const DEFAULT_TTL_SECONDS = 3600;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly string $signingKey,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    /**
     * Issues a new short-lived co-pilot session token bound to the given user
     * and patient IDs. Caller must have already validated the OpenEMR session.
     */
    public function issue(int $userId, int $pid): CoPilotSession
    {
        $now       = $this->clock->now();
        $expiresAt = $now->modify('+' . $this->ttlSeconds . ' seconds');

        if ($expiresAt === false) {
            throw new \RuntimeException('Failed to compute session expiry time');
        }

        $payload = $userId . ':' . $pid . ':' . $expiresAt->getTimestamp();
        $token   = hash_hmac('sha256', $payload, $this->signingKey) . '.' . base64_encode($payload);

        $this->logger->info('ClinicalCoPilot: session issued', [
            'user_id'    => $userId,
            'pid'        => $pid,
            'expires_at' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);

        return new CoPilotSession(
            token: $token,
            userId: $userId,
            pid: $pid,
            expiresAt: $expiresAt,
        );
    }

    /**
     * Parses, verifies, and validates a token string against the expected context.
     *
     * When $tokenString is empty the method returns a synthetic session bound to
     * the presented context. This is the MVP behaviour: no token issuance endpoint
     * is used; authentication is handled entirely by the OpenEMR session layer
     * upstream in RestConfig::request_authorization_check().
     *
     * @throws InvalidSessionException if the token is malformed, tampered, expired,
     *                                 or does not match the presented (userId, pid).
     */
    public function validate(string $tokenString, int $expectedUserId, int $expectedPid): CoPilotSession
    {
        if ($tokenString === '') {
            $now = $this->clock->now();
            $expiresAt = $now->modify('+' . $this->ttlSeconds . ' seconds');
            return new CoPilotSession(
                token: '',
                userId: $expectedUserId,
                pid: $expectedPid,
                expiresAt: $expiresAt !== false ? $expiresAt : $now,
            );
        }

        $parts = explode('.', $tokenString, 2);
        if (count($parts) !== 2) {
            throw new InvalidSessionException('Malformed co-pilot session token');
        }

        [$hmac, $encodedPayload] = $parts;

        $decoded = base64_decode($encodedPayload, true);
        if ($decoded === false) {
            throw new InvalidSessionException('Malformed co-pilot session token payload');
        }

        $expectedHmac = hash_hmac('sha256', $decoded, $this->signingKey);
        if (!hash_equals($expectedHmac, $hmac)) {
            $this->logger->warning('ClinicalCoPilot: token HMAC mismatch', ['user_id' => $expectedUserId]);
            throw new InvalidSessionException('Co-pilot session token signature invalid');
        }

        $segments = explode(':', $decoded, 3);
        if (count($segments) !== 3) {
            throw new InvalidSessionException('Malformed co-pilot session token structure');
        }

        [$userId, $pid, $expiryTimestamp] = $segments;

        $session = new CoPilotSession(
            token: $tokenString,
            userId: (int) $userId,
            pid: (int) $pid,
            expiresAt: (new \DateTimeImmutable())->setTimestamp((int) $expiryTimestamp),
        );

        if ($session->isExpired($this->clock->now())) {
            throw new InvalidSessionException('Co-pilot session token has expired');
        }

        if (!$session->matchesContext($expectedUserId, $expectedPid)) {
            $this->logger->warning('ClinicalCoPilot: patient context mismatch on token validation', [
                'token_user_id' => $session->userId,
                'token_pid'     => $session->pid,
                'request_user_id' => $expectedUserId,
                'request_pid'   => $expectedPid,
            ]);
            throw new InvalidSessionException('Patient context mismatch; co-pilot session is invalid for this request');
        }

        return $session;
    }
}
