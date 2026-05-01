<?php

/**
 * SmartToken — readonly value object representing a stored SMART-on-FHIR
 * access/refresh/id-token triple plus its associated metadata.
 *
 * The token strings here are PLAINTEXT. The store handles encryption at
 * persist/fetch boundaries. This object never crosses a process boundary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

final readonly class SmartToken
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public int $userId,
        public string $fhirIss,
        public ?string $patientFhirId,
        public string $accessToken,
        public ?string $refreshToken,
        public ?string $idToken,
        public \DateTimeImmutable $expiresAt,
        public array $scopes,
        public ?\DateTimeImmutable $lastRefreshAt = null,
        public bool $refreshFailed = false,
    ) {
    }

    /**
     * Has the token's lifetime expired?
     */
    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    /**
     * Will the token expire within `$leadSeconds` from `$now`? Used by
     * SmartFhirClient::ensureFreshToken() for proactive refresh.
     */
    public function expiresWithin(\DateTimeImmutable $now, int $leadSeconds): bool
    {
        $threshold = $now->modify('+' . $leadSeconds . ' seconds');
        return $this->expiresAt <= $threshold;
    }

    /**
     * Redacted debug output — never log raw tokens.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'userId'        => $this->userId,
            'fhirIss'       => $this->fhirIss,
            'patientFhirId' => $this->patientFhirId,
            'accessToken'   => '*** REDACTED ***',
            'refreshToken'  => $this->refreshToken === null ? null : '*** REDACTED ***',
            'idToken'       => $this->idToken === null ? null : '*** REDACTED ***',
            'expiresAt'     => $this->expiresAt->format(DATE_ATOM),
            'scopes'        => $this->scopes,
            'lastRefreshAt' => $this->lastRefreshAt?->format(DATE_ATOM),
            'refreshFailed' => $this->refreshFailed,
        ];
    }
}
