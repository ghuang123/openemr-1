<?php

/**
 * In-memory SmartLaunchSession test double — never touches `$_SESSION`.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Smart;

use OpenEMR\ClinicalCoPilot\Smart\SmartLaunchSession;

final class InMemorySmartLaunchSession implements SmartLaunchSession
{
    /** @var array<string, scalar|null>|null */
    private ?array $context = null;

    private ?int $userId;

    public function __construct(?int $userId = 7)
    {
        $this->userId = $userId;
    }

    public function setLaunchContext(array $context): void
    {
        $this->context = $context;
    }

    public function getLaunchContext(): ?array
    {
        return $this->context;
    }

    public function clearLaunchContext(): void
    {
        $this->context = null;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }
}
