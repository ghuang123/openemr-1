<?php

/**
 * DoctorEditSurface — closed enum for the four UI surfaces from which a
 * doctor edit-delta can originate.
 *
 *   ClinicianAction         — items in the "Suggested clinician actions" list.
 *   ClarifyAnswer           — answers to in-session follow-up questions.
 *   BriefingBullet          — bullets in the briefing summary itself.
 *   PostVisitProposalField  — fields inside post-visit chart-write proposals.
 *
 * The closed-set value lives in the database ENUM column so adding a new
 * surface requires a coordinated schema + enum change. PHPStan exhaustive
 * matching enforces that all callers handle every case.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

enum DoctorEditSurface: string
{
    case ClinicianAction        = 'clinician_action';
    case ClarifyAnswer          = 'clarify_answer';
    case BriefingBullet         = 'briefing_bullet';
    case PostVisitProposalField = 'post_visit_proposal_field';

    public static function tryFromWire(string $value): ?self
    {
        return self::tryFrom($value);
    }
}
