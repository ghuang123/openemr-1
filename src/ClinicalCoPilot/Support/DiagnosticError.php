<?php

/**
 * DiagnosticError — structured error payload helper for Co-Pilot endpoints.
 *
 * Preserves the existing top-level `error` string for backwards compatibility
 * while adding a stable `error_code` and retry hint for agent-safe handling.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Support;

final class DiagnosticError
{
    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    public static function payload(
        int $httpStatus,
        string $errorCode,
        string $message,
        bool $retryable = false,
        array $details = [],
    ): array {
        return array_merge([
            'error' => $message,
            'code' => $httpStatus,
            'error_code' => $errorCode,
            'retryable' => $retryable,
        ], $details);
    }
}
