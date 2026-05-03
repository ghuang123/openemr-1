<?php

/**
 * SessionResponse — response DTO for co-pilot session token issuance.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Dto;

final readonly class SessionResponse
{
    public function __construct(
        public string $token,
        public int $pid,
        public string $expiresAt,
    ) {}

    /** @return array{token: string, pid: int, expires_at: string} */
    public function toArray(): array
    {
        return [
            'token'      => $this->token,
            'pid'        => $this->pid,
            'expires_at' => $this->expiresAt,
        ];
    }
}
