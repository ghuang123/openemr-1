<?php

/**
 * NullDoctorEditService — a no-op implementation used when the
 * COPILOT_EDIT_DELTA_ENABLED feature flag is off.
 *
 * Wired so that callers can always invoke recordEdit() without a feature-flag
 * branch at every call-site; the flag is checked once at construction time.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

final class NullDoctorEditService implements DoctorEditServiceInterface
{
    #[\Override]
    public function recordEdit(
        string $traceId,
        DoctorEditSurface $surface,
        string $fieldPath,
        string $draftId,
        string $aiDraft,
        ?string $doctorFinal,
        DoctorEditOutcome $outcome,
        int $userId,
        int $pid,
        ?string $workflowSession = null,
        ?string $promptVersion = null,
        ?string $modelId = null,
    ): void {
        // Intentionally empty — feature flag is off.
    }
}
