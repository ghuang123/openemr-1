<?php

/**
 * NoteRecord — immutable DTO for a clinical note tied to an encounter.
 * Note text is evidence data, never concatenated into system instructions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

final readonly class NoteRecord
{
    public function __construct(
        public string $date,
        public string $text,
        public ?string $noteType,
    ) {
    }
}
