<?php

/**
 * AudioBytesNeverPersistedTest — guard test that pins the contract
 * "audio bytes pass through STT and are discarded". Reads the source
 * files of OpenAIWhisperSttService and the AJAX handler and asserts
 * that no method on the audio path persists raw bytes (no fwrite,
 * no file_put_contents, no base64_encode of the audio buffer, no
 * direct database insert of the raw audio).
 *
 * If this test fails, do NOT silence it — investigate the new code
 * path immediately. The HIPAA/PHI contract for the voice-scribe
 * feature is the most important invariant.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use PHPUnit\Framework\TestCase;

final class AudioBytesNeverPersistedTest extends TestCase
{
    public function testSttServiceDoesNotWriteAudioToDisk(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../src/ClinicalCoPilot/Recording/OpenAIWhisperSttService.php');
        self::assertNotSame('', $body);

        // No on-disk audio caching. CURLStringFile keeps the buffer in memory.
        self::assertStringNotContainsString('file_put_contents(', $body);
        self::assertStringNotContainsString('fwrite(', $body);
        self::assertStringNotContainsString('move_uploaded_file(', $body);
        // No raw-bytes logging.
        self::assertStringNotContainsString('base64_encode($audioBytes)', $body);
        self::assertStringNotContainsString('logger->info($audioBytes', $body);
    }

    public function testAjaxHandlerDiscardsAudioImmediatelyAfterSttCall(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../interface/patient_file/summary/clinical_copilot_ajax.php');
        self::assertNotSame('', $body);

        // The endpoint MUST unlink the upload tmp file before returning.
        self::assertStringContainsString('@unlink($upload[\'tmp_name\'])', $body);
        // The endpoint MUST drop the buffer reference after STT completes.
        self::assertStringContainsString('unset($audioBytes)', $body);
        // The endpoint MUST NOT shove audio into a database insert.
        self::assertStringNotContainsString('audio_bytes_raw', $body);
        self::assertStringNotContainsString('INSERT INTO copilot_audio', $body);
    }

    public function testTranscriptEventInsertsTextNotAudio(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../src/ClinicalCoPilot/Recording/VoiceScribeService.php');
        self::assertNotSame('', $body);

        // The recordTranscribedChunk path stores the recognised text only.
        self::assertStringContainsString("'audio_chunk_transcribed'", $body);
        self::assertStringContainsString('$safeText', $body);
        // No mention of raw audio bytes anywhere in the persistence path.
        self::assertStringNotContainsString('audioBytes', $body);
        self::assertStringNotContainsString('raw_audio', $body);
    }
}
