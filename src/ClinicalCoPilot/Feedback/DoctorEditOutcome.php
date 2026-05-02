<?php

/**
 * DoctorEditOutcome — closed enum for the three possible outcomes when a
 * clinician interacts with an AI-proposed action item.
 *
 *   AcceptedUnedited — doctor clicked "Done" without changing the AI text.
 *   AcceptedEdited   — doctor edited the AI text before clicking "Done".
 *   Discarded        — doctor explicitly rejected the action item.
 *
 * Backed by string so the value is stable on the wire and in the database
 * (the underlying ENUM column uses the same string tokens).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

enum DoctorEditOutcome: string
{
    case AcceptedUnedited = 'accepted_unedited';
    case AcceptedEdited   = 'accepted_edited';
    case Discarded        = 'discarded';

    /**
     * Parse a wire-format value into the enum. Returns null when the input is
     * not one of the three accepted tokens — callers should reject the request
     * with a 400-class error rather than fall through to a default.
     */
    public static function tryFromWire(string $value): ?self
    {
        return self::tryFrom($value);
    }
}
