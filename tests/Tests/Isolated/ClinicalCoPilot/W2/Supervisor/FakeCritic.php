<?php

/**
 * FakeCritic — deterministic stand-in for CriticPort in supervisor tests.
 *
 * Always returns a passing verdict so existing routing tests are unaffected
 * by the presence of the critic constructor parameter. Tests that need to
 * exercise failing critic behaviour will configure a custom instance via the
 * constructor's `$passed` argument.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\W2\Critic\CriticPort;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticVerdict;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;

/**
 * Fake implementation of {@see CriticPort} for isolated supervisor tests.
 *
 * Defaults to a passing verdict. Passing `$passed = false` and a list of
 * `$violationCodes` simulates the critic detecting a safety violation so
 * future tests can assert the supervisor's branching behaviour.
 */
final class FakeCritic implements CriticPort
{
    private int $callCount = 0;

    /** @var list<string> */
    private array $observedRetrievedCitationIds = [];

    /**
     * @param bool         $passed         Whether inspect() returns a pass verdict.
     * @param list<string> $violationCodes Codes returned when $passed is false.
     * @param string|null  $fallbackText   Fallback text returned when $passed is false.
     */
    public function __construct(
        private readonly bool $passed = true,
        private readonly array $violationCodes = [],
        private readonly ?string $fallbackText = null,
    ) {
    }

    public function inspect(
        SynthesisResult $synthesis,
        SupervisorContext $context,
        array $retrievedCitationIds = [],
    ): CriticVerdict {
        $this->callCount++;
        $this->observedRetrievedCitationIds = $retrievedCitationIds;

        return new CriticVerdict(
            passed: $this->passed,
            violationCodes: $this->violationCodes,
            deterministicFallbackText: $this->passed ? null : $this->fallbackText,
        );
    }

    public function getCallCount(): int
    {
        return $this->callCount;
    }

    /**
     * @return list<string>
     */
    public function observedRetrievedCitationIds(): array
    {
        return $this->observedRetrievedCitationIds;
    }
}
