<?php

/**
 * DoctorEditServiceInterface — abstraction over edit-delta capture so that
 * AJAX handlers and tests can swap implementations (real, null, fake).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Feedback;

interface DoctorEditServiceInterface
{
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
    ): void;
}
