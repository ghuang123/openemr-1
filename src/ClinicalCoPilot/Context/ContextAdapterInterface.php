<?php

/**
 * ContextAdapterInterface
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Context;

use OpenEMR\ClinicalCoPilot\Error\ContextException;
use OpenEMR\Common\Http\HttpRestRequest;

interface ContextAdapterInterface
{
    /**
     * Validate the OpenEMR session, confirm the user has access to the given pid,
     * and return a bound CoPilotContext.
     *
     * @throws ContextException if session is invalid, pid is missing, or access is denied.
     */
    public function establish(HttpRestRequest $request, int $pid): CoPilotContext;
}
