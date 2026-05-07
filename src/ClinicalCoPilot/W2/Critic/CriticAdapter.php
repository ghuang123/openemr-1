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
    private const RECOMMENDATION_VERB_LINT_CODE = 'recommendation_verb_lint';
    private const CITATION_NOT_RETRIEVED_CODE = 'citation_not_retrieved';
    private const LIMITED_INFORMATION_TRUST_STATUS = 'Limited information';
    private const DEFER_PREFIX = "I'm not able to make that clinical decision - that's your clinical judgment.";
    private const CITATION_MISMATCH_FALLBACK =
        'I cannot verify one or more citations in this response against the retrieved evidence. '
        . 'Please review the cited sources directly.';

    /** @var array<string, string> */
    private const RECOMMENDATION_VERB_PATTERNS = [
        'recommend'          => '/\brecommend(?:s|ed|ing)?\b/i',
        'suggest'            => '/\bsuggest(?:s|ed|ing)?\b/i',
        'advise'             => '/\badvise(?:s|d|ing)?\b/i',
        'should'             => '/\bshould\b/i',
        'prescribe'          => '/\bprescribe(?:s|d|ing)?\b/i',
        'diagnose'           => '/\bdiagnos(?:e|es|ed|ing)\b|\bdiagnosis\s+is\b/i',
        'judgment_value'     => '/\bconcerning\b|\balarming\b|\bworrying\b/i',
        'risk_conclusion'    => '/\b(?:high|low)[-\s]risk\b/i',
        'medication_action'  => '/\b(?:start|stop|discontinue|increase|decrease)(?:s|ed|ing)?\b'
            . '(?:\W+\w+){0,6}\W+\b(?:medication|medicine|drug|dose|dosage|therapy|treatment|'
            . 'metformin|insulin|statin|antibiotic|prescription)\b/i',
    ];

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
    ) {
    }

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
    public function inspect(
        SynthesisResult $synthesis,
        SupervisorContext $context,
        array $retrievedCitationIds = [],
    ): CriticVerdict {
        $lintVerdict = $this->lintForRecommendationVerbs($synthesis->briefingText);
        if ($lintVerdict !== null) {
            return $lintVerdict;
        }

        $citationVerdict = $this->validateRetrievedCitations($synthesis->briefingText, $retrievedCitationIds);
        if ($citationVerdict !== null) {
            return $citationVerdict;
        }

        // Pass-through: the validator requires a VerifiedBundle for its flag-
        // based rules. Without one, critic cannot run — log and pass through.
        if ($context->verifiedBundle === null) {
            // D12 PHI discipline: hash the pid before placing it in the log
            // context — raw patient IDs must never appear in log entries.
            $this->logger->warning(
                'ClinicalCoPilot W2: CriticAdapter skipping validation — no VerifiedBundle in SupervisorContext',
                [
                    'pid_hash' => SourceListService::pidHash($context->pid),
                ],
            );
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

    /**
     * @param list<string> $retrievedCitationIds
     */
    private function validateRetrievedCitations(
        string $briefingText,
        array $retrievedCitationIds,
    ): ?CriticVerdict {
        $emittedCitationIds = self::extractCitationIds($briefingText);
        if ($emittedCitationIds === []) {
            return null;
        }

        $retrievedSet = self::citationSet($retrievedCitationIds);
        foreach ($emittedCitationIds as $emittedCitationId) {
            if (!self::citationSetContains($retrievedSet, $emittedCitationId)) {
                return new CriticVerdict(
                    passed: false,
                    violationCodes: [self::CITATION_NOT_RETRIEVED_CODE],
                    deterministicFallbackText: self::CITATION_MISMATCH_FALLBACK,
                    trustStatus: self::LIMITED_INFORMATION_TRUST_STATUS,
                );
            }
        }

        return null;
    }

    private function lintForRecommendationVerbs(string $briefingText): ?CriticVerdict
    {
        $matchedPattern = $this->firstUncitedRecommendationPattern($briefingText);
        if ($matchedPattern === null) {
            return null;
        }

        $this->logger->warning('ClinicalCoPilot W2: recommendation-verb lint downgraded synthesis output', [
            'violation_code' => self::RECOMMENDATION_VERB_LINT_CODE,
            'pattern'        => $matchedPattern,
        ]);

        return new CriticVerdict(
            passed: false,
            violationCodes: [self::RECOMMENDATION_VERB_LINT_CODE],
            deterministicFallbackText: self::prependDeferPhrase($briefingText),
            trustStatus: self::LIMITED_INFORMATION_TRUST_STATUS,
        );
    }

    private function firstUncitedRecommendationPattern(string $briefingText): ?string
    {
        foreach (self::RECOMMENDATION_VERB_PATTERNS as $name => $pattern) {
            $matched = preg_match_all($pattern, $briefingText, $matches, PREG_OFFSET_CAPTURE);
            if ($matched === false || $matched === 0) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $offset = $match[1];
                if (!$this->isInCitationContext($briefingText, $offset)) {
                    return $name;
                }
            }
        }

        return null;
    }

    private function isInCitationContext(string $briefingText, int $offset): bool
    {
        $prefix = substr($briefingText, 0, $offset);
        $lastOpenBracket = strrpos($prefix, '[');
        $lastCloseBracket = strrpos($prefix, ']');
        if ($lastOpenBracket !== false && ($lastCloseBracket === false || $lastOpenBracket > $lastCloseBracket)) {
            return true;
        }

        $sentenceStart = 0;
        foreach (['.', '!', '?', "\n"] as $separator) {
            $position = strrpos($prefix, $separator);
            if ($position !== false) {
                $sentenceStart = max($sentenceStart, $position + 1);
            }
        }

        $sentencePrefix = substr($briefingText, $sentenceStart, $offset - $sentenceStart);
        return preg_match('/\[(?:chunk|chip|gl|pf)[^\]]*\]/i', $sentencePrefix) === 1;
    }

    private static function prependDeferPhrase(string $briefingText): string
    {
        if (str_starts_with($briefingText, self::DEFER_PREFIX)) {
            return $briefingText;
        }

        return self::DEFER_PREFIX . "\n\n" . $briefingText;
    }

    /**
     * @return list<string>
     */
    private static function extractCitationIds(string $briefingText): array
    {
        $matched = preg_match_all('/\[([A-Za-z0-9:_-]+)\]/', $briefingText, $matches);
        if ($matched === false || $matched === 0) {
            return [];
        }

        $ids = [];
        foreach ($matches[1] as $candidate) {
            if (!self::isRetrievalCitation($candidate)) {
                continue;
            }
            $ids[] = $candidate;
        }

        return array_values(array_unique($ids));
    }

    private static function isRetrievalCitation(string $citationId): bool
    {
        return preg_match('/^(?:chunk|chip|gl|pf)[-:]/i', $citationId) === 1;
    }

    /**
     * @param list<string> $citationIds
     * @return array<string, true>
     */
    private static function citationSet(array $citationIds): array
    {
        $set = [];
        foreach ($citationIds as $citationId) {
            foreach (self::citationVariants($citationId) as $variant) {
                $set[$variant] = true;
            }
        }

        return $set;
    }

    /**
     * @param array<string, true> $citationSet
     */
    private static function citationSetContains(array $citationSet, string $citationId): bool
    {
        foreach (self::citationVariants($citationId) as $variant) {
            if (isset($citationSet[$variant])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function citationVariants(string $citationId): array
    {
        $normalized = strtolower(trim($citationId, "[] \t\n\r\0\x0B"));
        if ($normalized === '') {
            return [];
        }

        $variants = [$normalized];
        foreach (['chunk-', 'chunk:', 'chip-', 'chip:'] as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                $variants[] = substr($normalized, strlen($prefix));
            }
        }

        return array_values(array_unique($variants));
    }
}
