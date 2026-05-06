<?php

/**
 * PHPUnit bootstrap for ClinicalCoPilot isolated tests.
 *
 * Composer's standard vendor/autoload.php is already loaded by PHPUnit before
 * this file runs. This bootstrap adds the worktree's own src/ and tests/
 * directories to the PSR-4 autoloader so that when tests run from the main-repo
 * phpunit binary (which only knows about the main repo's src/ and tests/),
 * the worktree-local classes are still resolvable.
 */

declare(strict_types=1);

// Prepend the worktree's src/ and tests/ as PSR-4 roots so they take
// precedence over any identically-namespaced classes in the main repo.
// This lets isolated tests import production classes from the WORKTREE'S
// src/ rather than the main repo's, and test-helper classes (FakeCritic etc.)
// from the WORKTREE'S tests/.
$worktreeRoot = dirname(__DIR__);
spl_autoload_register(
    static function (string $class) use ($worktreeRoot): void {
        if (!str_starts_with($class, 'OpenEMR\\')) {
            return;
        }
        $rel = substr($class, strlen('OpenEMR\\'));
        $relPath = str_replace('\\', '/', $rel) . '.php';

        // Test-helper classes: OpenEMR\Tests\Isolated\... lives in tests/Tests/Isolated/...
        // The PSR-4 root for the test namespace is tests/ → OpenEMR\
        // so the file path is tests/<rel-without-leading-OpenEMR>.php
        $testFile = $worktreeRoot . '/tests/' . $relPath;
        if (is_file($testFile)) {
            require_once $testFile;
            return;
        }

        // Production classes: OpenEMR\ClinicalCoPilot\... lives in src/ClinicalCoPilot/...
        $srcFile = $worktreeRoot . '/src/' . $relPath;
        if (is_file($srcFile)) {
            require_once $srcFile;
        }
    },
    prepend: true,
);

// Load Railway-specific env overrides (e.g. E2E_LOGIN_PASS) when present.
// The .env.railway file is gitignored; this is a no-op in CI and local Docker.
if (class_exists(\Dotenv\Dotenv::class) && is_file($worktreeRoot . '/.env.railway')) {
    \Dotenv\Dotenv::createImmutable($worktreeRoot, '.env.railway')->safeLoad();
}
