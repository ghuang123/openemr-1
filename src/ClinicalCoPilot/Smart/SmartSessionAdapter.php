<?php

/**
 * SmartSessionAdapter — production SmartLaunchSession backed by `$_SESSION`.
 *
 * Confines superglobal access to a single class so the rest of the SMART
 * client can be tested with an in-memory double. CLAUDE.md flags
 * superglobal-touching code as boundary-only — this adapter IS the boundary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart;

final class SmartSessionAdapter implements SmartLaunchSession
{
    private const SESSION_KEY = 'copilot_smart_launch';
    private const USER_ID_KEY = 'authUserID';

    public function setLaunchContext(array $context): void
    {
        $_SESSION[self::SESSION_KEY] = $context;
    }

    public function getLaunchContext(): ?array
    {
        $value = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($value)) {
            return null;
        }
        /** @var array<string, scalar|null> $value */
        return $value;
    }

    public function clearLaunchContext(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    public function userId(): ?int
    {
        $value = $_SESSION[self::USER_ID_KEY] ?? null;
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $cast = (int) $value;
            return $cast > 0 ? $cast : null;
        }
        return null;
    }
}
