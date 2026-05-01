<?php

/**
 * ContextAdapter — validates OpenEMR session and binds request to a CoPilotContext.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Context;

use OpenEMR\ClinicalCoPilot\Error\ContextException;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Services\PatientService;

class ContextAdapter implements ContextAdapterInterface
{
    public function __construct(private readonly PatientService $patientService)
    {
    }

    public function establish(HttpRestRequest $request, int $pid): CoPilotContext
    {
        if ($pid <= 0) {
            throw new ContextException('Patient ID is required and must be a positive integer.');
        }

        $userId = $request->getSession()->get('authUser') ?? '';
        if ($userId === '') {
            throw new ContextException('No authenticated user found in session.');
        }

        // Confirm patient exists and is visible to this user via the service layer.
        // PatientService::findByPid honours existing access controls.
        $patient = $this->patientService->findByPid($pid);
        if (empty($patient)) {
            throw new ContextException("Patient with pid {$pid} not found or not accessible.");
        }

        return new CoPilotContext(pid: $pid, userId: (string) $userId);
    }
}
