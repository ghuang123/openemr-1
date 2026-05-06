<?php

/**
 * CriticAdapter — production adapter that implements CriticPort by delegating
 * to the existing PostGenerationValidator.
 *
 * This adapter is the single wiring point between the W2 supervisor's critic
 * node and the W1-era PostGenerationValidator (13-rule post-LLM safety layer).
 * It translates the validator's `list<ValidationViolation>` return into a
 * typed {@see CriticVerdict}, mapping violation codes for the supervisor to
 * branch on and assembling the deterministic fallback text when needed.
 *
 * **PHI discipline (D12):** the `inspect()` method MUST NOT place raw
 * synthesized text, extracted values, or patient identifiers into Langfuse
 * span attributes. Callers are responsible for emitting spans whose attribute
 * payloads contain only metadata drawn from the returned {@see CriticVerdict}
 * (violation codes, $passed boolean, fallback-text character count).
 *
 * **Not implemented yet.** All method bodies raise
 * {@see \LogicException} until the logic implementation phase.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Critic;

use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;

/**
 * Production implementation of {@see CriticPort} backed by
 * {@see PostGenerationValidator}.
 */
final readonly class CriticAdapter implements CriticPort
{
    /**
     * @param PostGenerationValidator $validator The existing W1-era post-generation
     *                                            safety validator. Requires only a
     *                                            LoggerInterface in its own constructor,
     *                                            so composition here stays cheap.
     */
    public function __construct(
        private PostGenerationValidator $validator,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @throws \LogicException Always — not implemented yet (scaffolding only).
     */
    public function inspect(SynthesisResult $synthesis, SupervisorContext $context): CriticVerdict
    {
        throw new \LogicException('not implemented yet — scaffolding only');
    }
}
