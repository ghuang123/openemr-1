<?php

/**
 * KnownLossyFieldsTest — locks the v1 seed entries for the lossy-fields registry.
 *
 * The dual-adapter parity test gates on this registry. Drift in the entries
 * needs to be a deliberate, reviewed decision — not a quiet edit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Lossy;

use OpenEMR\ClinicalCoPilot\Evidence\Lossy\KnownLossyFields;
use PHPUnit\Framework\TestCase;

final class KnownLossyFieldsTest extends TestCase
{
    public function testEntriesIncludesAllFiveSeedFieldPaths(): void
    {
        $paths = KnownLossyFields::fieldPaths();

        // Track 1 spec §6.4 enumerates exactly these five seed entries.
        self::assertContains('allergies[*].severity', $paths);
        self::assertContains('reminders[*]', $paths);
        self::assertContains('encounters[*].provider_id', $paths);
        self::assertContains('notes[*].body', $paths);
        self::assertContains('vitals.BMI', $paths);
    }

    public function testEntriesAreNotEmpty(): void
    {
        self::assertNotEmpty(KnownLossyFields::entries());
    }

    public function testEveryEntryDocumentsBothShapesReasonAndMitigation(): void
    {
        foreach (KnownLossyFields::entries() as $entry) {
            self::assertNotSame('', $entry->fieldPath, 'fieldPath cannot be empty');
            self::assertNotSame('', $entry->openEmrShape, 'openEmrShape cannot be empty');
            self::assertNotSame('', $entry->fhirShape, 'fhirShape cannot be empty');
            self::assertNotSame('', $entry->reasonLossy, 'reasonLossy cannot be empty');
            self::assertNotSame('', $entry->mitigationRef, 'mitigationRef cannot be empty');
        }
    }

    public function testIsRegisteredReturnsTrueForKnownPath(): void
    {
        self::assertTrue(KnownLossyFields::isRegistered('allergies[*].severity'));
    }

    public function testIsRegisteredReturnsFalseForUnknownPath(): void
    {
        self::assertFalse(KnownLossyFields::isRegistered('medications[*].dosage'));
    }

    public function testFieldPathsAreUnique(): void
    {
        $paths = KnownLossyFields::fieldPaths();
        self::assertCount(
            count(array_unique($paths)),
            $paths,
            'Duplicate fieldPath entries in KnownLossyFields registry.',
        );
    }

    public function testRemindersEntryReferencesTrack5(): void
    {
        $remindersEntry = null;
        foreach (KnownLossyFields::entries() as $entry) {
            if ($entry->fieldPath === 'reminders[*]') {
                $remindersEntry = $entry;
                break;
            }
        }

        self::assertNotNull($remindersEntry, 'reminders[*] entry must be registered.');
        self::assertStringContainsString(
            'Track 5',
            $remindersEntry->mitigationRef,
            'Reminders entry must reference Track 5 hybrid orchestrator as the mitigation.',
        );
    }

    public function testAllergySeverityEntryDocumentsCollapse(): void
    {
        $allergyEntry = null;
        foreach (KnownLossyFields::entries() as $entry) {
            if ($entry->fieldPath === 'allergies[*].severity') {
                $allergyEntry = $entry;
                break;
            }
        }

        self::assertNotNull($allergyEntry);
        self::assertStringContainsString('low|high|unable-to-assess', $allergyEntry->fhirShape);
    }
}
