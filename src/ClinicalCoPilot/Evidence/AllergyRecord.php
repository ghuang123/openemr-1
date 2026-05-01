<?php

/**
 * AllergyRecord — immutable DTO for a single allergy from the lists table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

final readonly class AllergyRecord
{
    public function __construct(
        public string $title,
        public ?string $reaction,
        public ?string $comments,
    ) {
    }

    public function hasReactionDocumented(): bool
    {
        return !empty($this->reaction);
    }
}
