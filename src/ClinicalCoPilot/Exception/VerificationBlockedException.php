<?php

/**
 * VerificationBlockedException — thrown when the verification layer determines
 * the evidence is too thin or unsafe for LLM synthesis.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Exception;

use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;

final class VerificationBlockedException extends CoPilotException
{
    public function __construct(
        public readonly VerificationStatus $status,
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
