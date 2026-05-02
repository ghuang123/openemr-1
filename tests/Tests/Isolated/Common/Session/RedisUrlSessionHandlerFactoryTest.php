<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Session;

use OpenEMR\Common\Session\Predis\RedisUrlSessionHandlerFactory;
use PHPUnit\Framework\TestCase;

class RedisUrlSessionHandlerFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('REDIS_URL');
    }

    public function testThrowsWhenNoRedisUrl(): void
    {
        putenv('REDIS_URL=');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('REDIS_URL');
        (new RedisUrlSessionHandlerFactory())->parseUrl();
    }

    /**
     * @return array<string, array{string, string, int, string|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function urlProvider(): array
    {
        return [
            'no-password'       => ['redis://localhost:6379', 'localhost', 6379, null],
            'with-password'     => ['redis://default:secret@host.redis.svc:6380', 'host.redis.svc', 6380, 'secret'],
            'railway-url-style' => ['redis://default:abc123@roundhouse.proxy.rlwy.net:12345', 'roundhouse.proxy.rlwy.net', 12345, 'abc123'],
            'empty-password'    => ['redis://default:@hostname:6379', 'hostname', 6379, null],
        ];
    }

    /**
     * @dataProvider urlProvider
     */
    public function testParseUrl(string $url, string $expectedHost, int $expectedPort, ?string $expectedPassword): void
    {
        putenv("REDIS_URL=$url");
        $factory = new RedisUrlSessionHandlerFactory();
        [$host, $port, $password] = $factory->parseUrl();
        self::assertSame($expectedHost, $host);
        self::assertSame($expectedPort, $port);
        self::assertSame($expectedPassword, $password);
    }
}
