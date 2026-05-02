<?php

/**
 * LoginTestData — credentials for E2E login tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\Login;

/**
 * Static credential constants used by E2E login helpers.
 *
 * Reads from env vars E2E_LOGIN_USER / E2E_LOGIN_PASS so the same test suite
 * can run against both local Docker (admin/pass) and remote deployments
 * (set via -e flags or phpunit.xml env overrides).
 */
final class LoginTestData
{
    /** Admin username — overridden by E2E_LOGIN_USER env var. */
    public const string username = 'admin';

    /** Admin password — overridden by E2E_LOGIN_PASS env var. */
    public const string password = 'pass';

    public static function getUsername(): string
    {
        return getenv('E2E_LOGIN_USER') ?: self::username;
    }

    public static function getPassword(): string
    {
        return getenv('E2E_LOGIN_PASS') ?: self::password;
    }
}
