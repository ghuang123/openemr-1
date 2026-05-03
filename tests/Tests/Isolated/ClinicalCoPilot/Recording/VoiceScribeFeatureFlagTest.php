<?php

/**
 * VoiceScribeFeatureFlagTest — locks in the voice-scribe feature-flag
 * contract. The flag defaults to OFF; only specific truthy strings flip
 * it on. The AJAX handler refuses to process any voice_scribe_* /
 * audio-chunk action while the flag is off.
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

final class VoiceScribeFeatureFlagTest extends TestCase
{
    public function testAjaxHandlerHasFeatureFlagHelper(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../interface/patient_file/summary/clinical_copilot_ajax.php');
        self::assertNotSame('', $body);

        // The flag helper is the gate every voice-scribe action must call.
        self::assertStringContainsString('function copilot_voice_scribe_enabled', $body);
        self::assertStringContainsString("getenv('COPILOT_VOICE_SCRIBE_ENABLED')", $body);

        // Truthy strings the helper recognises — pin them so a future
        // refactor doesn't accidentally narrow the set.
        self::assertStringContainsString("['1', 'true', 'on', 'yes']", $body);
    }

    public function testAudioChunkEndpointGuardedByFeatureFlag(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../interface/patient_file/summary/clinical_copilot_ajax.php');

        // Locate the audio-chunk case and verify the very first thing it
        // does is the feature-flag check.
        $needle = "case 'session_record_audio_chunk':";
        $pos = strpos($body, $needle);
        self::assertNotFalse($pos, 'session_record_audio_chunk case must exist');

        $window = substr($body, $pos, 400);
        self::assertStringContainsString('copilot_voice_scribe_enabled()', $window);
        self::assertStringContainsString('ERR_FEATURE_DISABLED', $window);
    }

    public function testGenerateInsightsEndpointGuardedByFeatureFlag(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../interface/patient_file/summary/clinical_copilot_ajax.php');
        $needle = "case 'session_record_generate_insights':";
        $pos = strpos($body, $needle);
        self::assertNotFalse($pos);

        $window = substr($body, $pos, 400);
        self::assertStringContainsString('copilot_voice_scribe_enabled()', $window);
    }

    public function testVoiceScribeEditedReviewStatusesAreClosedSet(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../../../../../interface/patient_file/summary/clinical_copilot_ajax.php');
        self::assertStringContainsString(
            "['accepted', 'edited', 'dismissed']",
            $body,
            'COPILOT_VOICE_INSIGHT_REVIEW_STATUSES must be the closed Accept/Edit/Dismiss set',
        );
    }
}
