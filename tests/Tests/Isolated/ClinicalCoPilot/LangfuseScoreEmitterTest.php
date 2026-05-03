<?php

/**
 * LangfuseScoreEmitterTest — covers idempotency-id behaviour of the
 * native-Langfuse score POST path.
 *
 * Cases covered:
 *   - Same (traceId, name) and no discriminator → same id
 *   - Same (traceId, name) with different discriminators → different ids
 *   - id has the documented shape (32 lowercase hex chars)
 *   - The outgoing payload (the JSON we'd POST to /api/public/scores)
 *     contains the `id` field
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Observability\LangfuseScoreEmitter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class LangfuseScoreEmitterTest extends TestCase
{
    private function buildEmitter(): LangfuseScoreEmitter
    {
        return new LangfuseScoreEmitter(
            'http://example.invalid/api/public/scores',
            'pk-test',
            'sk-test',
            1.0,
            new NullLogger(),
        );
    }

    private function buildId(
        LangfuseScoreEmitter $emitter,
        string $traceId,
        string $name,
        ?string $discriminator = null,
    ): string {
        $method = new ReflectionMethod(LangfuseScoreEmitter::class, 'buildScoreId');

        return (string) $method->invoke($emitter, $traceId, $name, $discriminator);
    }

    public function testIdStableForSameTraceAndNameWithoutDiscriminator(): void
    {
        $emitter = $this->buildEmitter();

        $a = $this->buildId($emitter, 'trace-abc', 'copilot_confidence');
        $b = $this->buildId($emitter, 'trace-abc', 'copilot_confidence');

        $this->assertSame($a, $b);
    }

    public function testIdDiffersForDifferentDiscriminators(): void
    {
        $emitter = $this->buildEmitter();

        $a = $this->buildId($emitter, 'trace-abc', 'copilot_action_outcome', 'action_0');
        $b = $this->buildId($emitter, 'trace-abc', 'copilot_action_outcome', 'action_1');

        $this->assertNotSame($a, $b, 'Discriminators must produce distinct ids on the same (trace, name)');
    }

    public function testIdDiffersForDifferentNames(): void
    {
        $emitter = $this->buildEmitter();

        $a = $this->buildId($emitter, 'trace-abc', 'copilot_confidence');
        $b = $this->buildId($emitter, 'trace-abc', 'copilot_used_fallback');

        $this->assertNotSame($a, $b);
    }

    public function testIdShapeIs32LowercaseHexChars(): void
    {
        $emitter = $this->buildEmitter();

        $id = $this->buildId($emitter, 'trace-xyz', 'copilot_action_outcome', 'action_0');

        $this->assertSame(32, strlen($id));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
    }

    public function testNullAndEmptyStringDiscriminatorsCollapse(): void
    {
        // Design contract: ($discriminator ?? '') treats null and '' as the same key
        // so existing 5-arg callers stay idempotent without extra plumbing.
        $emitter = $this->buildEmitter();

        $a = $this->buildId($emitter, 'trace-1', 'copilot_confidence', null);
        $b = $this->buildId($emitter, 'trace-1', 'copilot_confidence', '');

        $this->assertSame($a, $b);
    }

    public function testOutgoingPayloadIncludesStableIdField(): void
    {
        $emitter = $this->buildEmitter();
        $method = new ReflectionMethod(LangfuseScoreEmitter::class, 'buildPayload');

        $payload = $method->invoke(
            $emitter,
            'trace-abc',
            'copilot_confidence',
            85.0,
            'NUMERIC',
            'a comment',
            null,
        );

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('id', $payload);
        $this->assertSame(32, strlen((string) $payload['id']));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $payload['id']);
        $this->assertSame('trace-abc', $payload['traceId']);
        $this->assertSame('copilot_confidence', $payload['name']);
        $this->assertSame('NUMERIC', $payload['dataType']);
        $this->assertSame('a comment', $payload['comment']);

        $expected = $this->buildId($emitter, 'trace-abc', 'copilot_confidence', null);
        $this->assertSame($expected, $payload['id']);
    }

    public function testPayloadIdReflectsDiscriminator(): void
    {
        $emitter = $this->buildEmitter();
        $method = new ReflectionMethod(LangfuseScoreEmitter::class, 'buildPayload');

        $payloadA = $method->invoke(
            $emitter,
            'trace-abc',
            'copilot_action_outcome',
            1,
            'NUMERIC',
            null,
            'action_0',
        );
        $payloadB = $method->invoke(
            $emitter,
            'trace-abc',
            'copilot_action_outcome',
            1,
            'NUMERIC',
            null,
            'action_1',
        );

        $this->assertNotSame($payloadA['id'], $payloadB['id']);
    }
}
