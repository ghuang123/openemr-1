<?php

/**
 * SliceRegistryTest — locks the registry's tier shape and share invariants.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\SliceCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\SliceRegistry;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\SliceTier;
use PHPUnit\Framework\TestCase;

final class SliceRegistryTest extends TestCase
{
    public function testDefaultSharesSumToOne(): void
    {
        $sum = 0.0;
        foreach (SliceRegistry::slices() as $allocation) {
            $sum += $allocation->defaultShare;
        }
        $this->assertEqualsWithDelta(1.0, $sum, 0.001);
    }

    public function testMaxShareNeverBelowDefaultShare(): void
    {
        foreach (SliceRegistry::slices() as $allocation) {
            $this->assertGreaterThanOrEqual(
                $allocation->defaultShare,
                $allocation->maxShare,
                $allocation->sliceName . ' has maxShare < defaultShare',
            );
        }
    }

    public function testCompressorClassesImplementInterface(): void
    {
        foreach (SliceRegistry::slices() as $allocation) {
            $instance = new ($allocation->compressorClass)();
            $this->assertInstanceOf(SliceCompressor::class, $instance);
        }
    }

    public function testRegistryContainsExpectedSlices(): void
    {
        $names = array_map(
            static fn ($a) => $a->sliceName,
            SliceRegistry::slices(),
        );
        $this->assertSame(
            [
                'allergies', 'medications', 'problems',
                'vitals', 'labs', 'reminders', 'social_history',
                'encounters', 'notes', 'immunizations', 'family_history', 'procedures',
            ],
            $names,
        );
    }

    public function testCriticalSlicesAreAllergiesMedicationsProblems(): void
    {
        $critical = [];
        foreach (SliceRegistry::slices() as $allocation) {
            if ($allocation->tier === SliceTier::Critical) {
                $critical[] = $allocation->sliceName;
            }
        }
        sort($critical);
        $this->assertSame(['allergies', 'medications', 'problems'], $critical);
    }

    public function testFindReturnsAllocationOrNull(): void
    {
        $this->assertNotNull(SliceRegistry::find('allergies'));
        $this->assertNull(SliceRegistry::find('nonexistent_slice'));
    }
}
