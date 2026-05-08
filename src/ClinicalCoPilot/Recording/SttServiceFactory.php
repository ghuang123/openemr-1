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
 * Uses FakeSttService only when the provider is explicitly set to 'fake'.
 * Missing cloud credentials must fail loudly so demo/prod never shows a
 * hardcoded transcript as if it came from the patient's visit.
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

        if ($provider === 'fake') {
            return new FakeSttService();
        }

        if ($provider !== 'openai') {
            throw new SttException('Unsupported STT provider: ' . $provider);
        }

        if ($apiKey === '') {
            $this->logger->warning('Copilot STT: COPILOT_STT_API_KEY missing; STT disabled');
            throw new SttException('STT API key is not configured');
        }

        return new OpenAIWhisperSttService(
            apiKey: $apiKey,
            logger: $this->logger,
            model: $model,
        );
    }
}
