<?php

/**
 * VerificationStatus — outcome of applying verification rules to an evidence bundle.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

/**
 * Overall confidence level for the assembled evidence.
 * Used by the LLM prompt and post-generation validator.
 */
enum VerificationStatus: string
{
    /** All required fields present and temporally valid. */
    case Supported = 'supported';

    /** Core fields present but some temporal qualifications required. */
    case SupportedWithUncertainty = 'supported_with_uncertainty';

    /** Significant gaps that weaken confidence in key claims. */
    case Partial = 'partial';

    /** Evidence too thin to produce a safe briefing or answer. */
    case CannotAnswer = 'cannot_answer';
}
