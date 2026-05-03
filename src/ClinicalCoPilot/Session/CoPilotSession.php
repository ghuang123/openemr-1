<?php

/**
 * CoPilotSession — short-lived, pid-bound co-pilot interaction credential.
 *
 * OpenEMR validates the user session server-side and issues this token.
 * Subsequent co-pilot requests present the token; the adapter revalidates it
 * before any chart read. The raw OpenEMR session cookie is never forwarded
 * to the model-facing backend.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Session;

/**
 * Immutable short-lived credential bound to a single (userId, pid) pair.
 *
 * TTL is enforced by the issuer. The token itself is an opaque string.
 */
final readonly class CoPilotSession
{
    public function __construct(
        public string $token,
        public int $userId,
        public int $pid,
        public \DateTimeImmutable $expiresAt,
    ) {}

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    /**
     * Validates that the presented (userId, pid) pair still matches the token.
     * Returns false if either value has drifted (patient-switch safety check).
     */
    public function matchesContext(int $userId, int $pid): bool
    {
        return $this->userId === $userId && $this->pid === $pid;
    }
}
