<?php

/**
 * FakeSupervisor — builds a CoPilotW2Supervisor wired with deterministic fakes
 * for use in AttachAndExtractServiceTest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeBriefingSynthesizer;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeCritic;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeEvidenceRetriever;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FakeIntakeExtractor;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\FrozenClock;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor\SpyObservabilityService;
use Psr\Log\NullLogger;

/**
 * Factory helper that builds a real CoPilotW2Supervisor with deterministic fakes
 * so AttachAndExtractServiceTest can drive supervisor-path behaviour without mocks.
 */
final class FakeSupervisor
{
    /**
     * Build a real CoPilotW2Supervisor wired with deterministic fakes.
     *
     * @param list<ExtractedFacts> $extractedFacts Facts the fake extractor returns per call.
     * @param bool                  $criticPasses   Whether the fake critic returns passed=true.
     */
    public static function build(
        array $extractedFacts = [],
        bool $criticPasses = true,
    ): CoPilotW2Supervisor {
        return new CoPilotW2Supervisor(
            extractor:     new FakeIntakeExtractor($extractedFacts),
            retriever:     new FakeEvidenceRetriever(),
            synthesizer:   new FakeBriefingSynthesizer(),
            observability: new SpyObservabilityService(),
            logger:        new NullLogger(),
            clock:         new FrozenClock(),
            critic:        new FakeCritic(passed: $criticPasses),
        );
    }
}
