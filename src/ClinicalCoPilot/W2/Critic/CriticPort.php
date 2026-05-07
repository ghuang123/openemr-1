<?php

/**
 * CriticPort — port interface for the W2 critic node.
 *
 * The critic wraps the existing {@see PostGenerationValidator} and surfaces
 * its verdict as a typed {@see CriticVerdict} so the supervisor can branch
 * on the outcome without coupling to the validator's internal types.
 *
 * This node is dispatched after synthesis and is intended to emit a
 * `w2.critic` child span on the parent `w2.supervisor` trace. Span
 * attributes MUST follow the PHI discipline established in D12: only
 * violation codes (string enum labels), pass/fail booleans, and the
 * fallback-text length in characters — never raw synthesized text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Critic;

use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;

/**
 * Port interface for the W2 critic node.
 *
 * Implementations inspect a {@see SynthesisResult} against the request
 * context and return a {@see CriticVerdict} describing whether the
 * synthesized text satisfies all post-generation safety rules.
 */
interface CriticPort
{
    /**
     * Inspect the synthesized output and return a verdict.
     *
     * @param SynthesisResult  $synthesis The output produced by the synthesis worker.
     * @param SupervisorContext $context   The supervisor context for the current run,
     *                                     used to supply the VerifiedBundle the
     *                                     PostGenerationValidator requires.
     * @param list<string>      $retrievedCitationIds Citation IDs from retrieval
     *                                     results available to the synthesizer.
     *
     * @return CriticVerdict Pass/fail verdict with violation codes and optional
     *                        deterministic fallback text.
     */
    public function inspect(
        SynthesisResult $synthesis,
        SupervisorContext $context,
        array $retrievedCitationIds = [],
    ): CriticVerdict;
}
