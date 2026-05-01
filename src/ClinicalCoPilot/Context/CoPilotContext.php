<?php

/**
 * CoPilotContext — validated session context binding user and patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Context;

final readonly class CoPilotContext
{
    public function __construct(
        public int $pid,
        public string $userId,
    ) {
    }
}
