<?php

/**
 * DirectObservabilityServiceTest — covers trace-level Langfuse fields that
 * make production sessions searchable in the Langfuse UI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Observability;

use OpenEMR\ClinicalCoPilot\Observability\DirectObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseIngestionEmitter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;

final class DirectObservabilityServiceTest extends TestCase
{
    public function testTraceCreateUsesLangfuseSessionAndUserAttributes(): void
    {
        $emitter = new LangfuseIngestionEmitter(
            'http://example.invalid/api/public/ingestion',
            'pk-test',
            'sk-test',
            1.0,
            new NullLogger(),
        );
        $service = new DirectObservabilityService($emitter, null, ['service.name' => 'test-service']);

        $service->trace(
            'clinical_copilot.voice_scribe.insight',
            static fn (): string => 'ok',
            [
                'langfuse.session.id' => 'workflow-session-1',
                'langfuse.user.id'    => '7',
            ],
        );

        $batch = $this->queuedBatch($emitter);
        self::assertSame('trace-create', $batch[0]['type']);
        $body = $batch[0]['body'] ?? null;
        self::assertIsArray($body);
        $metadata = $body['metadata'] ?? null;
        self::assertIsArray($metadata);
        self::assertSame('workflow-session-1', $body['sessionId']);
        self::assertSame('7', $body['userId']);
        self::assertSame('test-service', $metadata['service.name']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queuedBatch(LangfuseIngestionEmitter $emitter): array
    {
        $prop = new ReflectionProperty(LangfuseIngestionEmitter::class, 'batch');
        $value = $prop->getValue($emitter);
        self::assertIsArray($value);

        /** @var list<array<string, mixed>> $batch */
        $batch = array_values($value);
        return $batch;
    }
}
