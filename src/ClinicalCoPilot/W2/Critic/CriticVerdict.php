<?php

/**
 * CriticVerdict — immutable result DTO returned by the W2 critic node.
 *
 * Carries only metadata-safe fields so the supervisor can branch on the
 * critic outcome and emit a `w2.critic` Langfuse span without ever placing
 * raw synthesized text or patient values into span attributes (D12 PHI
 * discipline).
 *
 * When `$passed` is false the supervisor SHOULD substitute
 * `$deterministicFallbackText` (if non-null) as the patient-facing output.
 * A null fallback means the validator determined that no safe deterministic
 * rendering was possible for the request shape; callers should surface a
 * generic error message to the user in that case. `$trustStatus` is optional
 * metadata for response renderers that need to downgrade the trust rail.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Critic;

/**
 * Immutable verdict DTO produced by {@see CriticPort::inspect()}.
 *
 * All properties are public readonly; the object is fully constructed by its
 * constructor and thereafter immutable. No setters, no wither methods.
 */
final readonly class CriticVerdict
{
    /**
     * @param bool              $passed                  True iff the synthesis output
     *                                                   satisfied all post-generation
     *                                                   safety rules.
     * @param list<string>      $violationCodes          Ordered list of rule codes that
     *                                                   triggered a failure (empty when
     *                                                   $passed is true). Values match
     *                                                   ValidationViolation::$rule.
     * @param string|null       $deterministicFallbackText Pre-rendered safe text produced
     *                                                   by PostGenerationValidator::buildSafeFallback*()
     *                                                   when $passed is false, or null if
     *                                                   no safe rendering is available.
     * @param string|null       $trustStatus             Optional trust-rail status override.
     */
    public function __construct(
        public bool $passed,
        public array $violationCodes,
        public ?string $deterministicFallbackText,
        public ?string $trustStatus = null,
    ) {
    }
}
