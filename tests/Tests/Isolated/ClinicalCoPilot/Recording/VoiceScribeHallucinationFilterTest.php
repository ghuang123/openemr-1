<?php

/**
 * VoiceScribeHallucinationFilterTest — pins the server-side filter that
 * drops Whisper's hallucinated YouTube outros ("Thank you for watching",
 * "Please subscribe", etc.) on silent or near-silent audio chunks.
 *
 * The filter has two independent guards. Both are pure functions and
 * exposed as static methods on VoiceScribeService so the AJAX handler
 * can call them before persisting a chunk.
 *
 *   1. isWhisperHallucination(string $text): bool
 *      Returns true when the trimmed, lowercased text matches one of
 *      the canonical hallucination phrases exactly. Substring matches
 *      are NOT dropped — a legitimate clinical sentence that happens
 *      to contain "thanks" must pass.
 *
 *   2. isLikelySilentChunk(string $text, int $audioByteSize): bool
 *      Returns true when the trimmed text is fewer than 3 words AND
 *      the audio chunk was below the silence-byte threshold. This
 *      catches short hallucinations that aren't on the canonical list
 *      but are clearly produced from near-silent audio.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Recording\VoiceScribeService;
use PHPUnit\Framework\TestCase;

final class VoiceScribeHallucinationFilterTest extends TestCase
{
    /**
     * Every canonical hallucination phrase must be flagged when it is
     * the entire chunk text.
     *
     * @dataProvider canonicalHallucinationProvider
     */
    public function testCanonicalHallucinationPhrasesAreFlagged(string $phrase): void
    {
        self::assertTrue(
            VoiceScribeService::isWhisperHallucination($phrase),
            sprintf('Expected canonical phrase "%s" to be flagged as a hallucination', $phrase),
        );
    }

    /**
     * Same phrases with leading/trailing whitespace and different
     * casing must still match — Whisper varies casing chunk to chunk.
     *
     * @dataProvider canonicalHallucinationProvider
     */
    public function testCanonicalPhrasesAreCaseAndWhitespaceInsensitive(string $phrase): void
    {
        $upper = '  ' . strtoupper($phrase) . '  ';
        $lower = "\t" . strtolower($phrase) . "\n";

        self::assertTrue(
            VoiceScribeService::isWhisperHallucination($upper),
            sprintf('Uppercase + padded "%s" should still match', $upper),
        );
        self::assertTrue(
            VoiceScribeService::isWhisperHallucination($lower),
            sprintf('Lowercase + padded "%s" should still match', $lower),
        );
    }

    /**
     * Internal whitespace in Whisper output is sometimes doubled up
     * ("Thank  you  for  watching"). Normalize before comparing so
     * those still match.
     */
    public function testCollapsesInternalWhitespaceBeforeMatching(): void
    {
        self::assertTrue(
            VoiceScribeService::isWhisperHallucination('Thank   you  for   watching'),
        );
        self::assertTrue(
            VoiceScribeService::isWhisperHallucination("Thanks\tfor watching"),
        );
    }

    /**
     * The filter must NOT drop legitimate clinical phrases that happen
     * to contain a hallucination phrase as a substring. Substring
     * matches are explicitly out of scope — only whole-text matches.
     *
     * @dataProvider legitimatePhraseProvider
     */
    public function testLegitimateClinicalPhrasesArePreserved(string $phrase): void
    {
        self::assertFalse(
            VoiceScribeService::isWhisperHallucination($phrase),
            sprintf('Legitimate phrase "%s" must not be dropped', $phrase),
        );
    }

    /**
     * Empty / whitespace-only strings are not hallucinations per se
     * (no canonical match), so the phrase guard returns false. The
     * AJAX layer already short-circuits empty STT output above this
     * filter, so this contract just keeps the predicate honest.
     */
    public function testEmptyStringIsNotConsideredAHallucination(): void
    {
        self::assertFalse(VoiceScribeService::isWhisperHallucination(''));
        self::assertFalse(VoiceScribeService::isWhisperHallucination('   '));
        self::assertFalse(VoiceScribeService::isWhisperHallucination("\n\t  "));
    }

    /**
     * The phrase list must be exposed as a class constant so it can
     * be enumerated by tests and audited in code review. A method
     * call returning a fresh array each time would not provide the
     * same compile-time guarantee.
     */
    public function testPhraseListIsExposedAsClassConstant(): void
    {
        $phrases = VoiceScribeService::WHISPER_HALLUCINATION_PHRASES;
        self::assertIsArray($phrases);
        self::assertNotEmpty($phrases);
        // Every entry must already be lowercase + trimmed so the
        // matcher only has to normalise the input side.
        foreach ($phrases as $entry) {
            self::assertIsString($entry);
            self::assertSame(strtolower(trim($entry)), $entry, sprintf(
                'Entry "%s" must be stored pre-normalised (lowercase, trimmed)',
                $entry,
            ));
        }
    }

    public function testSilentChunkGuardFlagsShortTextOnQuietAudio(): void
    {
        // 1 word + tiny chunk → silent
        self::assertTrue(
            VoiceScribeService::isLikelySilentChunk('Thanks.', 4096),
        );
        // 2 words + tiny chunk → silent
        self::assertTrue(
            VoiceScribeService::isLikelySilentChunk('Mm hmm', 5000),
        );
    }

    public function testSilentChunkGuardLeavesShortTextOnLoudAudioAlone(): void
    {
        // Short text, but bytes above the threshold — assume real speech.
        self::assertFalse(
            VoiceScribeService::isLikelySilentChunk('Yes.', 24000),
        );
        self::assertFalse(
            VoiceScribeService::isLikelySilentChunk('Okay sure', 32000),
        );
    }

    public function testSilentChunkGuardLeavesLongTextAlone(): void
    {
        // 3+ words: even on a quiet chunk, assume the speaker spoke.
        self::assertFalse(
            VoiceScribeService::isLikelySilentChunk('I take lisinopril daily', 1000),
        );
        self::assertFalse(
            VoiceScribeService::isLikelySilentChunk('Pain at four out of ten', 100),
        );
    }

    public function testSilentChunkGuardHandlesEmptyAndZero(): void
    {
        // Empty text shouldn't even reach this guard, but contract
        // says: 0 words is fewer than 3, so empty + small bytes
        // returns true. AJAX caller already filters empty STT
        // output earlier, so this is a defensive baseline.
        self::assertTrue(VoiceScribeService::isLikelySilentChunk('', 0));
        self::assertFalse(VoiceScribeService::isLikelySilentChunk('', 50000));
    }

    public function testSilentChunkThresholdIsExposedAsClassConstant(): void
    {
        // Must be tunable without code archaeology — pin the constant
        // exists and is a positive int.
        self::assertIsInt(VoiceScribeService::SILENT_CHUNK_AUDIO_BYTES_THRESHOLD);
        self::assertGreaterThan(0, VoiceScribeService::SILENT_CHUNK_AUDIO_BYTES_THRESHOLD);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function canonicalHallucinationProvider(): array
    {
        return [
            'thank you for watching'         => ['Thank you for watching'],
            'thank you for watching!'        => ['Thank you for watching!'],
            'thanks for watching'            => ['Thanks for watching'],
            'thanks for watching!'           => ['Thanks for watching!'],
            'please subscribe'               => ['Please subscribe'],
            'subscribe to my channel'        => ['Subscribe to my channel'],
            'like and subscribe'             => ['Like and subscribe'],
            'thank you'                      => ['Thank you.'],
            'thanks'                         => ['Thanks.'],
            'bye'                            => ['Bye.'],
            'you'                            => ['you'],
            'period only'                    => ['.'],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function legitimatePhraseProvider(): array
    {
        return [
            'clinical thanks substring'   => ['Thank you for watching me check your blood pressure'],
            'clinical with thanks'        => ['Thanks, I will check your labs now'],
            'subscribe substring'         => ['Please subscribe to your medication regimen'],
            'lisinopril'                  => ['I am currently taking lisinopril daily'],
            'allergy report'              => ['Patient reports no known drug allergies'],
            'pain scale'                  => ['Pain is rated four out of ten'],
            'long sentence'               => ['BP is one forty four over ninety three'],
        ];
    }
}
