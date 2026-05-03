<?php

/**
 * SmartLaunchSession — read/write contract for the in-flight SMART launch
 * state held in the user's PHP session.
 *
 * The default production implementation reads/writes `$_SESSION`. Tests
 * substitute an array-backed double — the SMART code never references
 * `$_SESSION` directly.
 *
 * Session shape (single-tenant v1, single in-flight launch):
 *   $_SESSION['copilot_smart_launch'] = [
 *     'iss'           => string,
 *     'launch'        => string|null,
 *     'state'         => string,       // CSRF token
 *     'code_verifier' => string,       // PKCE
 *     'created_at'    => int,          // unix ts (for sanity checks)
 *   ];
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

interface SmartLaunchSession
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function setLaunchContext(array $context): void;

    /**
     * @return array<string, scalar|null>|null
     */
    public function getLaunchContext(): ?array;

    public function clearLaunchContext(): void;

    /**
     * Returns the active OpenEMR user id, or null when no user is logged in.
     */
    public function userId(): ?int;
}
