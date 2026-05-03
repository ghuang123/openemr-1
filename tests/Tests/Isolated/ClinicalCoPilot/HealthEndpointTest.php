<?php

/**
 * HealthEndpointTest — covers the env-disabled branch of the langfuse_health probe.
 *
 * The enabled-Langfuse path requires real credentials and an outbound HTTPS
 * call to hipaa.cloud.langfuse.com, so it is exercised manually (see commit
 * message for curl recipe). This file locks the disabled branch behaviour so
 * a future refactor cannot regress the "tracing disabled by env" response
 * shape without breaking CI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HealthEndpointTest extends TestCase
{
    private array $envBackup = [];

    protected function setUp(): void
    {
        // Capture and clear the four env vars the factory reads.
        foreach (['COPILOT_LANGFUSE_ENABLED', 'LANGFUSE_PUBLIC_KEY', 'LANGFUSE_SECRET_KEY', 'LANGFUSE_HOST'] as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    public function testHealthProbeReturnsDisabledShapeWhenEnvFlagOff(): void
    {
        putenv('COPILOT_LANGFUSE_ENABLED=0');

        $result = (new LangfuseObservabilityFactory())->healthProbe(new NullLogger());

        $this->assertSame(
            ['ok' => true, 'enabled' => false, 'reason' => 'tracing disabled by env'],
            $result,
        );
    }

    public function testHealthProbeReturnsDisabledShapeWhenEnvFlagUnset(): void
    {
        // Env vars cleared in setUp; this is the "missing entirely" case.

        $result = (new LangfuseObservabilityFactory())->healthProbe(new NullLogger());

        $this->assertSame(
            ['ok' => true, 'enabled' => false, 'reason' => 'tracing disabled by env'],
            $result,
        );
    }

    public function testHealthProbeReportsConfigInvalidWhenEnabledButCredentialsMissing(): void
    {
        putenv('COPILOT_LANGFUSE_ENABLED=1');
        // No LANGFUSE_PUBLIC_KEY or LANGFUSE_SECRET_KEY -> factory returns Null service.

        $result = (new LangfuseObservabilityFactory())->healthProbe(new NullLogger());

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['enabled']);
        $this->assertArrayHasKey('reason', $result);
        $this->assertNotEmpty($result['reason']);
    }

    public function testForceFlushReturnsFalseWithoutAnEnabledProvider(): void
    {
        // Env disabled => factory holds no provider => flush is a no-op false.
        putenv('COPILOT_LANGFUSE_ENABLED=0');

        $factory = new LangfuseObservabilityFactory();
        $service = $factory->build(new NullLogger());

        $this->assertInstanceOf(NullObservabilityService::class, $service);
        $this->assertFalse($factory->forceFlush(3000));
    }

    public function testStaticFactoryStillReturnsNullServiceWhenDisabled(): void
    {
        // Backwards-compatibility: existing call site at clinical_copilot_ajax.php:142
        // uses LangfuseObservabilityFactory::createFromEnvironment(). This must keep
        // returning a NullObservabilityService when the env flag is off.
        putenv('COPILOT_LANGFUSE_ENABLED=0');

        $service = LangfuseObservabilityFactory::createFromEnvironment(new NullLogger());

        $this->assertInstanceOf(NullObservabilityService::class, $service);
    }
}
