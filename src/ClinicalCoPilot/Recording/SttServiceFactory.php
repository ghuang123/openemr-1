<?php

/**
 * SttServiceFactory — resolves the concrete SttServiceInterface
 * implementation from environment variables.
 *
 * Environment:
 *   COPILOT_STT_PROVIDER  one of {openai, fake}; defaults to 'openai'.
 *   COPILOT_STT_API_KEY   API key for the cloud STT provider.
 *   COPILOT_STT_MODEL     Optional model override (defaults to 'whisper-1').
 *
 * Falls back to a FakeSttService whenever the provider is set to 'fake'
 * or when the cloud provider is selected without an API key — this keeps
 * CI green and the demo from crashing if the operator forgets to wire
 * COPILOT_STT_API_KEY.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use Psr\Log\LoggerInterface;

final class SttServiceFactory
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function create(): SttServiceInterface
    {
        $provider = strtolower((string) (getenv('COPILOT_STT_PROVIDER') ?: 'openai'));
        $apiKey   = (string) (getenv('COPILOT_STT_API_KEY') ?: '');
        $model    = (string) (getenv('COPILOT_STT_MODEL') ?: '') ?: 'whisper-1';

        if ($provider === 'fake' || ($provider === 'openai' && $apiKey === '')) {
            if ($provider === 'openai' && $apiKey === '') {
                $this->logger->warning('Copilot STT: COPILOT_STT_API_KEY missing; using fake STT');
            }
            return new FakeSttService();
        }

        return new OpenAIWhisperSttService(
            apiKey: $apiKey,
            logger: $this->logger,
            model: $model,
        );
    }
}
