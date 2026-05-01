<?php

/**
 * ClaimFlag — structured annotation produced by a verification rule.
 *
 * Each flag records what type of uncertainty was detected, which evidence
 * record it refers to, and an optional suggested patient question to surface
 * when the gap is clinically relevant but unresolvable from chart data alone.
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
 * A single structured annotation produced by the verification layer.
 */
final readonly class ClaimFlag
{
    public function __construct(
        public ClaimFlagKind $kind,
        public ClaimFlagDomain $domain,
        /** Internal ID of the flagged record. Null for session-level flags. */
        public ?int $recordId,
        /** Human-readable description of why this flag was raised. */
        public string $reason,
        /**
         * Optional suggested patient verification question.
         * The LLM may lightly rephrase but must not change the clinical intent.
         */
        public ?string $suggestedPatientQuestion = null,
    ) {}
}
