<?php

/**
 * SttServiceInterface — speech-to-text contract for the Clinical Co-Pilot
 * voice-scribe feature.
 *
 * Implementations MUST never persist raw audio bytes — audio is PHI and
 * must be discarded as soon as the transcript is produced. Logging audio
 * sample data (e.g. base64 payloads) is forbidden.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

interface SttServiceInterface
{
    /**
     * Transcribes a single audio chunk and returns the recognised text.
     *
     * @param string $audioBytes  Raw audio payload (e.g. WebM/Opus, M4A, WAV).
     *                            The implementation MUST discard this buffer
     *                            after the network call returns.
     * @param string $mimeType    MIME type for the audio container, e.g.
     *                            'audio/webm', 'audio/mp4', 'audio/wav'.
     *                            The implementation may use this to choose a
     *                            file extension when posting to a multipart
     *                            endpoint.
     * @param string $language     BCP-47 language tag (default 'en').
     * @param string $vocabPrompt  Optional Whisper prompt: static patient vocabulary
     *                             (meds, problems, allergies) + rolling transcript tail
     *                             from the previous chunk for context continuity.
     *                             Empty string means no prompt is sent.
     *
     * @throws SttException on network/API failure or invalid input.
     */
    public function transcribe(string $audioBytes, string $mimeType, string $language = 'en', string $vocabPrompt = ''): SttResult;
}
