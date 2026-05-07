<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AnthropicClientToolReplayTest extends TestCase
{
    public function testEmptyToolUseInputReplaysAsObject(): void
    {
        $client = new AnthropicClient('mock-key', new NullLogger());
        $method = new \ReflectionMethod($client, 'normalizeToolUseContentForReplay');
        $method->setAccessible(true);

        $content = [
            [
                'type' => 'tool_use',
                'id' => 'toolu_123',
                'name' => 'get_medications',
                'input' => [],
            ],
        ];

        $normalized = $method->invoke($client, $content);
        $json = json_encode(['content' => $normalized]);

        self::assertSame(
            '{"content":[{"type":"tool_use","id":"toolu_123","name":"get_medications","input":{}}]}',
            $json
        );
    }
}
