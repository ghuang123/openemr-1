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
 * synthesised text, extracted values, or patient identifiers into Langfuse
 * span attributes. Callers are responsible for emitting spans whose attribute
 * payloads contain only metadata drawn from the returned {@see CriticVerdict}
 * (violation codes, $passed boolean, fallback-text character count).
 *
 * **Pass-through when VerifiedBundle is absent.** If the SupervisorContext
 * has no VerifiedBundle the adapter cannot call the validator (it requires a
 * bundle). In that case a passing verdict is returned and a WARNING is logged
 * so the absence is visible in the trace without surfacing an error to the
 * clinician.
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
use OpenEMR\ClinicalCoPilot\Validation\ValidationViolation;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;
use Psr\Log\LoggerInterface;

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
     * @param LoggerInterface         $logger    PSR-3 logger for the pass-through
     *                                            warning when no VerifiedBundle is present.
     */
    public function __construct(
        private PostGenerationValidator $validator,
        private LoggerInterface $logger,
    ) {}

    /**
     * {@inheritDoc}
     *
     * Implementation notes:
     *  - When SupervisorContext carries no VerifiedBundle, returns a pass-through
     *    verdict (passed=true) and logs a WARNING — the validator cannot run
     *    without bundle state.
     *  - The synthesised briefing text is projected through the validator via
     *    PostGenerationValidator::validate(text, bundle).
     *  - An empty violation list → passed=true, no fallback text.
     *  - A non-empty violation list → passed=false, codes extracted from
     *    ValidationViolation::$kind->value, fallback text from
     *    PostGenerationValidator::buildSafeFallback(bundle).
     */
    public function inspect(SynthesisResult $synthesis, SupervisorContext $context): CriticVerdict
    {
        // Pass-through: the validator requires a VerifiedBundle for its flag-
        // based rules. Without one, critic cannot run — log and pass through.
        if ($context->verifiedBundle === null) {
            // D12 PHI discipline: hash the pid before placing it in the log
            // context — raw patient IDs must never appear in log entries.
            $this->logger->warning('ClinicalCoPilot W2: CriticAdapter skipping validation — no VerifiedBundle in SupervisorContext', [
                'pid_hash' => SourceListService::pidHash($context->pid),
            ]);
            return new CriticVerdict(
                passed: true,
                violationCodes: [],
                deterministicFallbackText: null,
            );
        }

        $violations = $this->validator->validate(
            $synthesis->briefingText,
            $context->verifiedBundle,
        );

        if ($violations === []) {
            return new CriticVerdict(
                passed: true,
                violationCodes: [],
                deterministicFallbackText: null,
            );
        }

        // Extract violation codes (string values of the ViolationKind enum)
        // for the supervisor span and the CriticVerdict metadata.
        $codes = array_map(
            static fn (ValidationViolation $v): string => $v->kind->value,
            $violations,
        );

        // Build the deterministic safe fallback from the VerifiedBundle so the
        // supervisor can substitute it when the LLM output is unsafe. This text
        // is produced purely from evidence + verifier flags — no LLM call.
        $fallbackText = $this->validator->buildSafeFallback($context->verifiedBundle);

        return new CriticVerdict(
            passed: false,
            violationCodes: $codes,
            deterministicFallbackText: $fallbackText !== '' ? $fallbackText : null,
        );
    }
}
