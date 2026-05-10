<?php

/**
 * ThrowingSynthesizerLlmClient - fake unavailable provider for synthesis tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesizerLlmClient;

final class ThrowingSynthesizerLlmClient implements SynthesizerLlmClient
{
    /**
     * @param list<array{role: string, content: string}> $messages
     */
    #[\Override]
    public function complete(array $messages): LlmResponse
    {
        throw new \RuntimeException('provider unavailable');
    }
}
