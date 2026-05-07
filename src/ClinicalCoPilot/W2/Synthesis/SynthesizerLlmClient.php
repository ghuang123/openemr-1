<?php

/**
 * SynthesizerLlmClient - testable message-completion seam for W2 synthesis.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;

interface SynthesizerLlmClient
{
    /**
     * @param list<array{role: string, content: string}> $messages
     */
    public function complete(array $messages): LlmResponse;
}
