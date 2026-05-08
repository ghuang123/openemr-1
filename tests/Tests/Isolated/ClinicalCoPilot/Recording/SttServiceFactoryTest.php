<?php

/**
 * SttServiceFactoryTest — verifies the env-var based provider routing.
 * Restores environment between cases so we never leak provider state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Recording\FakeSttService;
use OpenEMR\ClinicalCoPilot\Recording\OpenAIWhisperSttService;
use OpenEMR\ClinicalCoPilot\Recording\SttServiceFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SttServiceFactoryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (['COPILOT_STT_PROVIDER', 'COPILOT_STT_API_KEY', 'COPILOT_STT_MODEL'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $val) {
            if ($val === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $val);
            }
        }
    }

    public function testProviderFakeReturnsFakeService(): void
    {
        putenv('COPILOT_STT_PROVIDER=fake');
        $factory = new SttServiceFactory(new NullLogger());
        self::assertInstanceOf(FakeSttService::class, $factory->create());
    }

    public function testOpenaiWithoutKeyFailsInsteadOfUsingFakeTranscript(): void
    {
        putenv('COPILOT_STT_PROVIDER=openai');
        $factory = new SttServiceFactory(new NullLogger());

        $this->expectException(\OpenEMR\ClinicalCoPilot\Recording\SttException::class);
        $this->expectExceptionMessage('STT API key is not configured');

        $factory->create();
    }

    public function testOpenaiWithKeyReturnsCloudClient(): void
    {
        putenv('COPILOT_STT_PROVIDER=openai');
        putenv('COPILOT_STT_API_KEY=sk-test-only-not-real');
        $factory = new SttServiceFactory(new NullLogger());
        self::assertInstanceOf(OpenAIWhisperSttService::class, $factory->create());
    }

    public function testDefaultsToOpenaiWhenProviderUnset(): void
    {
        putenv('COPILOT_STT_API_KEY=sk-test');
        $factory = new SttServiceFactory(new NullLogger());
        self::assertInstanceOf(OpenAIWhisperSttService::class, $factory->create());
    }

    public function testUnknownProviderFailsClosed(): void
    {
        putenv('COPILOT_STT_PROVIDER=unknown');
        $factory = new SttServiceFactory(new NullLogger());

        $this->expectException(\OpenEMR\ClinicalCoPilot\Recording\SttException::class);
        $this->expectExceptionMessage('Unsupported STT provider: unknown');

        $factory->create();
    }
}
