<?php

/**
 * VerifiedBundle — evidence bundle annotated by the verification layer.
 *
 * This is the payload the LLM synthesis layer receives. It carries the original
 * evidence plus all flags raised by the deterministic verification rules.
 * The LLM may synthesize from the evidence but must not override flag decisions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;

final readonly class VerifiedBundle
{
    /**
     * @param EvidenceBundle     $evidence Original assembled evidence.
     * @param VerificationStatus $status   Overall confidence level.
     * @param list<ClaimFlag>    $flags    All flags raised by verification rules.
     * @param string             $promptVersion Semver string identifying the prompt
     *                                          registry version that produced this bundle.
     */
    public function __construct(
        public EvidenceBundle $evidence,
        public VerificationStatus $status,
        public array $flags,
        public string $promptVersion,
    ) {}

    /**
     * Returns all flags of the given kind, regardless of domain.
     *
     * @return list<ClaimFlag>
     */
    public function flagsOfKind(ClaimFlagKind $kind): array
    {
        return array_values(
            array_filter($this->flags, static fn (ClaimFlag $f): bool => $f->kind === $kind)
        );
    }

    /**
     * Returns all flags in the given domain.
     *
     * @return list<ClaimFlag>
     */
    public function flagsInDomain(ClaimFlagDomain $domain): array
    {
        return array_values(
            array_filter($this->flags, static fn (ClaimFlag $f): bool => $f->domain === $domain)
        );
    }

    /**
     * Returns all suggested patient questions collected from flags.
     *
     * @return list<string>
     */
    public function suggestedPatientQuestions(): array
    {
        $questions = [];
        foreach ($this->flags as $flag) {
            if ($flag->suggestedPatientQuestion !== null) {
                $questions[] = $flag->suggestedPatientQuestion;
            }
        }
        return $questions;
    }
}
