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
 * These match the default development-easy seeded admin account.
 */
final class LoginTestData
{
    /** Default admin username for the development-easy Docker environment. */
    public const string username = 'admin';

    /** Default admin password for the development-easy Docker environment. */
    public const string password = 'pass';
}
