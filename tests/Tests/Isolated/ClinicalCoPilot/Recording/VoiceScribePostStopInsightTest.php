<?php

/**
 * VoiceScribePostStopInsightTest — locks Phase F's no-polling contract.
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

final class VoiceScribePostStopInsightTest extends TestCase
{
    private function panel(): string
    {
        $path = __DIR__ . '/../../../../../templates/patient/copilot/panel.html.twig';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function testVoiceScribeDoesNotPollForInsightsDuringRecording(): void
    {
        $panel = $this->panel();

        self::assertStringNotContainsString('_VOICE_INSIGHT_EVERY_MS', $panel);
        self::assertStringNotContainsString('_VOICE_POLL_LOAD_MS', $panel);
        self::assertStringNotContainsString('_voiceInsightTimer', $panel);
        self::assertStringNotContainsString('_voiceInsightPollTimer', $panel);
        self::assertStringNotContainsString('setInterval(function () {' . "\n" . '                CP._voiceGenerateInsights', $panel);
    }

    public function testGenerateInsightsRunsFromCloseSuccessCallbackOnly(): void
    {
        $panel = $this->panel();

        self::assertStringContainsString('CP._afterSessionRecordClose(closingId, !suppressPostStopInsight && CP._voiceScribeEnabled);', $panel);
        self::assertStringContainsString('CP._voicePostStopInsightSessionIds[sessionId] = true;', $panel);
        self::assertStringContainsString("CP._voiceGenerateInsights(sessionId, { retries: 1, loadAfter: true });", $panel);
    }

    public function testDrawerCloseCancelsPostStopInsight(): void
    {
        $panel = $this->panel();

        self::assertStringContainsString('CP._sessionActive || CP._activeRecordingSessionId || CP._voiceMediaRecorder', $panel);
        self::assertStringContainsString('CP._sessionStop({ cancel: true });', $panel);
        self::assertStringContainsString('options.cancel === true', $panel);
        self::assertStringContainsString("cancel:          options.cancel === true ? '1' : '0'", $panel);
    }

    public function testInsightFailureRendersRetryControl(): void
    {
        $panel = $this->panel();

        self::assertStringContainsString('CP._renderVoiceInsightRetry', $panel);
        self::assertStringContainsString('cp-voice-insight-retry', $panel);
        self::assertStringContainsString('Insight failed', $panel);
    }
}
