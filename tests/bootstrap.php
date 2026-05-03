<?php

/**
 * PHPUnit bootstrap for ClinicalCoPilot isolated tests.
 *
 * Composer's standard vendor/autoload.php is already loaded by PHPUnit before
 * this file runs. This bootstrap is intentionally minimal — it exists only so
 * phpunit.xml has a stable bootstrap path to point at.
 */

declare(strict_types=1);

// Load Railway-specific env overrides (e.g. E2E_LOGIN_PASS) when present.
// The .env.railway file is gitignored; this is a no-op in CI and local Docker.
if (class_exists(\Dotenv\Dotenv::class) && is_file(dirname(__DIR__) . '/.env.railway')) {
    \Dotenv\Dotenv::createImmutable(dirname(__DIR__), '.env.railway')->safeLoad();
}
