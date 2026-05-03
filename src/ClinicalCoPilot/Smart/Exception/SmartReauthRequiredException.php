<?php

/**
 * SmartReauthRequiredException — the user must re-launch the SMART app from
 * the EHR. Token refresh has failed (or never existed) and silent recovery
 * is not possible.
 *
 * Track 2's FHIR adapter converts this to VerificationStatus::CannotAnswer
 * (existing fallback path). The user-facing modal that says "Reconnect to
 * <EHR>" is deferred to Track 6 / Track 5 UI work.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Smart\Exception;

final class SmartReauthRequiredException extends SmartClientException
{
}
