<?php

/**
 * CriticAdapterTest — scaffolding-phase isolated test for CriticAdapter.
 *
 * Phase-1 coverage: verifies that CriticAdapter can be instantiated with a
 * stub PostGenerationValidator. Logic-phase tests (actual verdict validation,
 * violation-code mapping, fallback text assembly) are deferred to the next
 * implementation phase.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Critic;

use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticAdapter;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticPort;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CriticAdapterTest extends TestCase
{
    /**
     * Verifies that CriticAdapter can be constructed with a
     * PostGenerationValidator stub and satisfies the CriticPort interface.
     * No logic is exercised here — this is a scaffolding-phase constructability
     * guard that will catch namespace/autoload regressions immediately.
     */
    public function testConstructable(): void
    {
        $validator = new PostGenerationValidator(new NullLogger());
        $adapter   = new CriticAdapter($validator);

        self::assertInstanceOf(CriticPort::class, $adapter);
        self::assertInstanceOf(CriticAdapter::class, $adapter);
    }
}
