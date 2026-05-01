<?php

/**
 * SmartRateLimitException — the upstream EHR returned a second 429 after the
 * SMART client honored the first Retry-After. The caller must back off; v1
 * does not queue or retry further.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

final class SmartRateLimitException extends SmartClientException
{
    public function __construct(
        public readonly ?int $retryAfterSeconds = null,
        string $message = 'SMART upstream rate limited',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
