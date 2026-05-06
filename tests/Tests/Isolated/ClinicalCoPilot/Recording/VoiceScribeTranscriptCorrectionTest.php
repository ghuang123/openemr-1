<?php

/**
 * VoiceScribeTranscriptCorrectionTest — pins the contract that
 * `transcript_correction` events feed in-visit insight generation,
 * not just post-visit summaries.
 *
 * Before this fix, `getConcatenatedTranscript` (which feeds
 * `InsightGenerator->generate(...)`) only read `audio_chunk_transcribed`
 * / `final` / `injected_test` events. Meanwhile `PostVisitSummaryAgent`
 * read those PLUS `transcript_correction`. Net effect: a doctor who used
 * the ✏ Edit transcript button to fix Whisper's mistakes saw the
 * correction in the post-visit summary but not in the in-visit insight
 * rail. Same gap blocked the "paste a script via the Edit textarea →
 * generate insights" test path on Railway.
 *
 * Replace semantics (NOT append): the textarea pre-fills with the
 * current _sessionText, so saving means "this is the corrected full
 * transcript". Concatenating with the chunk stream would double-count.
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

final class VoiceScribeTranscriptCorrectionTest extends TestCase
{
    private const SERVICE_PATH = __DIR__
        . '/../../../../../src/ClinicalCoPilot/Recording/VoiceScribeService.php';

    private const POST_VISIT_AGENT_PATH = __DIR__
        . '/../../../../../src/ClinicalCoPilot/PostVisit/PostVisitSummaryAgent.php';

    public function testGetConcatenatedTranscriptReadsTranscriptCorrectionEvents(): void
    {
        $body = (string) file_get_contents(self::SERVICE_PATH);
        self::assertNotSame('', $body);

        // Locate the method body and confirm it references the
        // transcript_correction event type. Without this read, the
        // doctor's edit-textarea content never reaches InsightGenerator.
        $marker = 'public function getConcatenatedTranscript';
        $pos = strpos($body, $marker);
        self::assertNotFalse($pos, 'getConcatenatedTranscript method must exist');

        $methodBody = substr($body, $pos, 2500);
        self::assertStringContainsString(
            "transcript_correction",
            $methodBody,
            'getConcatenatedTranscript must read transcript_correction events so the ✏ Edit textarea feeds insight generation',
        );
    }

    public function testGetConcatenatedTranscriptUsesReplaceSemanticsForCorrection(): void
    {
        // Replace, not append. The doctor's textarea pre-fills with the
        // current _sessionText — saving is "here's the corrected full
        // transcript", not "here's a delta to concatenate."
        //
        // Pin the implementation strategy: a separate query for the
        // latest correction, and an early return if one is present.
        $body = (string) file_get_contents(self::SERVICE_PATH);
        $marker = 'public function getConcatenatedTranscript';
        $pos = strpos($body, $marker);
        $methodBody = substr($body, $pos, 2500);

        // The replace strategy fetches the latest correction first
        // (ORDER BY id DESC LIMIT 1) and returns it directly when found.
        self::assertStringContainsString(
            'ORDER BY id DESC',
            $methodBody,
            'Latest correction must win — implementation should ORDER BY id DESC LIMIT 1',
        );
        self::assertStringContainsString(
            'LIMIT 1',
            $methodBody,
            'Only the latest correction is used (replace, not concat)',
        );
    }

    public function testInVisitAndPostVisitTranscriptSourcesAreNowConsistent(): void
    {
        // Lock in the consistency. Both readers should now include
        // transcript_correction. If a future change drops it from one,
        // this test surfaces the divergence the original bug created.
        $service     = (string) file_get_contents(self::SERVICE_PATH);
        $postVisit   = (string) file_get_contents(self::POST_VISIT_AGENT_PATH);

        self::assertStringContainsString('transcript_correction', $service);
        self::assertStringContainsString('transcript_correction', $postVisit);
    }
}
