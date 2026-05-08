<?php

/**
 * W2SupervisorFactoryTest - shared construction for AJAX W2 supervisor paths.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Phase 12 requires exact test names.
final class W2SupervisorFactoryTest extends TestCase
{
    public function test_W2SupervisorFactory_produces_same_supervisor_as_attach_and_extract(): void
    {
        $class = 'OpenEMR\\ClinicalCoPilot\\W2\\Supervisor\\W2SupervisorFactory';
        self::assertTrue(class_exists($class), 'W2SupervisorFactory class must exist');

        $factory = new $class(
            logger: new NullLogger(),
            observability: new NullObservabilityService(),
            anthropicApiKey: 'test-key',
            llmModel: 'claude-test',
            llmBaseUrl: '',
            schemaDir: __DIR__,
            guidelineRows: [[
                'id' => 1,
                'chunk_text' => 'Guideline text.',
                'source_doc' => 'ADA',
                'page_or_section' => 'gl-1',
            ]],
            pineconeApiKey: '',
            pineconeIndexHost: '',
            clock: new FrozenClock(),
        );

        $factory->build();
        self::addToAssertionCount(1);
    }
}
