<?php

/**
 * ClaimFlagDomain — evidence domain associated with a verification flag.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

/** Domain that owns the flagged evidence item. */
enum ClaimFlagDomain: string
{
    case Medication = 'medication';
    case Allergy = 'allergy';
    case Encounter = 'encounter';
    case Note = 'note';
    case Session = 'session';
    case Vitals = 'vitals';
    case Reminder = 'reminder';
    case Lab = 'lab';
}
