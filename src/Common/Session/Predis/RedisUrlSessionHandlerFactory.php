<?php

/**
 * Factory that wires a standalone Redis instance (via REDIS_URL) as the
 * PHP session handler. Used on Railway where REDIS_URL is auto-injected.
 * Not for Sentinel mode — use SentinelUtil for that.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Session\Predis;

use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;

final class RedisUrlSessionHandlerFactory
{
    /**
     * Parses $REDIS_URL and returns [host, port, password|null].
     *
     * @return array{0: string, 1: int, 2: string|null}
     * @throws \RuntimeException when REDIS_URL is not set or unparseable.
     */
    public function parseUrl(): array
    {
        $url = (string) (getenv('REDIS_URL', true) ?: '');
        if ($url === '') {
            throw new \RuntimeException('REDIS_URL environment variable is required for Redis session storage');
        }

        $parsed = parse_url($url);
        if ($parsed === false) {
            throw new \RuntimeException('REDIS_URL is not a valid URL: ' . $url);
        }

        $host     = isset($parsed['host']) ? (string) $parsed['host'] : '127.0.0.1';
        $port     = isset($parsed['port']) ? (int) $parsed['port'] : 6379;
        $rawPass  = isset($parsed['pass']) ? urldecode((string) $parsed['pass']) : null;
        $password = ($rawPass !== null && $rawPass !== '') ? $rawPass : null;

        return [$host, $port, $password];
    }

    /**
     * Creates a LockingRedisSessionHandler backed by the URL in $REDIS_URL.
     *
     * @throws \RuntimeException on connection failure or missing env var.
     */
    public function configure(int $ttl): \SessionHandlerInterface
    {
        [$host, $port, $password] = $this->parseUrl();

        $redis = new \Redis();
        $connected = $redis->connect($host, $port, 3.0);
        if (!$connected) {
            throw new \RuntimeException(sprintf(
                'Failed to connect to Redis at %s:%d (REDIS_URL)',
                $host,
                $port,
            ));
        }

        if ($password !== null) {
            $redis->auth($password);
        }

        $inner = new RedisSessionHandler($redis, ['ttl' => $ttl]);
        return new LockingRedisSessionHandler($redis, $inner);
    }
}
