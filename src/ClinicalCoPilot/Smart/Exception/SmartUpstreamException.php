<?php

/**
 * SmartUpstreamException — the upstream EHR returned a 5xx (or repeated 5xx
 * after a single retry with jitter), or a timeout occurred on a GET that
 * exhausted its retry budget.
 *
 * Track 2 maps this to VerificationStatus::CannotAnswer. We never embed the
 * upstream message in user-facing output (per CLAUDE.md error-handling rule).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

final class SmartUpstreamException extends SmartClientException
{
    public function __construct(
        public readonly ?int $httpStatus = null,
        string $message = 'SMART upstream call failed',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
