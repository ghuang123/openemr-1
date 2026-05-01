<?php

/**
 * MedicationRecord — immutable DTO for a single medication from the lists table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

final readonly class MedicationRecord
{
    public function __construct(
        public string $title,
        public ?string $begdate,
        public ?string $enddate,
        public ?string $status,
    ) {
    }

    public function hasTemporalData(): bool
    {
        return $this->begdate !== null || $this->enddate !== null;
    }
}
