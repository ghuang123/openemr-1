<?php

/**
 * EncounterRecord — immutable DTO for a single encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

final readonly class EncounterRecord
{
    public function __construct(
        public int $eid,
        public string $date,
        public ?string $reason,
    ) {
    }
}
