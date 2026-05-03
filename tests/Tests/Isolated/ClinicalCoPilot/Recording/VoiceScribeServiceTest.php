<?php

/**
 * VoiceScribeServiceTest — covers the input-validation contracts and the
 * encryption pass-through path. Database-bound paths (recordInsight,
 * recordTranscribedChunk, getSession) are exercised by the integration
 * suite when a database is available; the isolated suite only verifies
 * the per-call guards and the crypto wiring.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Recording\VoiceScribeReviewResult;
use OpenEMR\ClinicalCoPilot\Recording\VoiceScribeService;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Crypto\KeySource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

final class VoiceScribeServiceTest extends TestCase
{
    public function testReviewInsightRejectsPendingStatus(): void
    {
        $svc = new VoiceScribeService(new NullLogger());
        $result = $svc->reviewInsight(1, 'pending', null, 7);

        self::assertInstanceOf(VoiceScribeReviewResult::class, $result);
        self::assertFalse($result->success);
        self::assertNull($result->editDistance);
    }

    public function testReviewInsightRejectsUnknownStatus(): void
    {
        $svc = new VoiceScribeService(new NullLogger());
        $result = $svc->reviewInsight(1, 'banana', null, 7);

        self::assertFalse($result->success);
    }

    public function testReviewInsightRejectsEditedWithoutText(): void
    {
        $svc = new VoiceScribeService(new NullLogger());
        $result = $svc->reviewInsight(1, 'edited', '   ', 7);

        self::assertFalse($result->success);
    }

    public function testReviewCountsHandlesEmptyInsightsArray(): void
    {
        // The DB-bound getSessionInsights() will fail (no DB in isolated mode),
        // so the helper falls back to []; reviewCounts must still produce
        // a valid zero-filled struct.
        $svc = new VoiceScribeService(new NullLogger());
        $counts = $svc->reviewCounts('does-not-exist');

        self::assertArrayHasKey('generated', $counts);
        self::assertSame(0, $counts['generated']);
        self::assertSame(0, $counts['accepted']);
        self::assertSame(0, $counts['edited']);
        self::assertSame(0, $counts['dismissed']);
        self::assertSame(0, $counts['pending']);
    }

    public function testEncryptForStoragePassesThroughWithoutCrypto(): void
    {
        $svc = new VoiceScribeService(new NullLogger());
        $method = (new ReflectionClass($svc))->getMethod('encryptForStorage');

        self::assertSame('plain', $method->invoke($svc, 'plain'));
    }

    public function testEncryptForStorageDelegatesWhenCryptoIsWired(): void
    {
        $crypto = new class implements CryptoInterface {
            public int $encryptCalls = 0;
            public int $decryptCalls = 0;

            public function encryptStandard(?string $value, KeySource $keySource = KeySource::Drive): string
            {
                return 'NOT_USED';
            }

            public function decryptStandard(?string $value, KeySource $keySource = KeySource::Drive, ?int $minimumVersion = null): false|string
            {
                return false;
            }

            public function cryptCheckStandard(?string $value): bool
            {
                return true;
            }

            public function encryptForDatabase(?string $value): string
            {
                $this->encryptCalls++;
                return 'enc(' . (string) $value . ')';
            }

            public function decryptFromDatabase(?string $value, ?int $minimumVersion = null): string
            {
                $this->decryptCalls++;
                return preg_replace('/^enc\((.*)\)$/', '$1', (string) $value) ?? (string) $value;
            }
        };

        $svc = new VoiceScribeService(new NullLogger(), $crypto);
        $method = (new ReflectionClass($svc))->getMethod('encryptForStorage');

        self::assertSame('enc(secret)', $method->invoke($svc, 'secret'));
        self::assertSame(1, $crypto->encryptCalls);

        $decryptMethod = (new ReflectionClass($svc))->getMethod('decryptFromStorage');
        self::assertSame('secret', $decryptMethod->invoke($svc, 'enc(secret)'));
        self::assertSame(1, $crypto->decryptCalls);
    }

    public function testTruncateRespectsMaxChars(): void
    {
        $svc = new VoiceScribeService(new NullLogger());
        $method = (new ReflectionClass($svc))->getMethod('truncate');

        self::assertSame('hello', $method->invoke($svc, 'hello', 100));
        self::assertSame(str_repeat('a', 50), $method->invoke($svc, str_repeat('a', 200), 50));
    }

    public function testValidReviewStatusesConstantIsClosedSet(): void
    {
        // Locks the closed-set down so a future kind addition is intentional.
        self::assertSame(
            ['pending', 'accepted', 'edited', 'dismissed'],
            VoiceScribeService::VALID_REVIEW_STATUSES,
        );
    }

    public function testEvidenceQuoteSubstringEnforcement(): void
    {
        // R6 finding: an insight's evidence_quote MUST be a literal substring
        // of the persisted final-transcript text. quoteIsSubstringOfTranscript
        // is the pure helper that drives the reject path in reviewInsight().
        $transcript = "Doctor: How have you been feeling?\nPatient: I have been having chest pain since Tuesday.";

        // Happy path: literal substring → accepted.
        self::assertTrue(VoiceScribeService::quoteIsSubstringOfTranscript(
            'chest pain since Tuesday',
            $transcript,
        ));

        // Whitespace-tolerant: collapse runs of internal whitespace before
        // matching so a model-emitted single-space quote matches a transcript
        // line that broke at a newline.
        self::assertTrue(VoiceScribeService::quoteIsSubstringOfTranscript(
            'How have you been feeling?  Patient: I have been having',
            $transcript,
        ));

        // Sad path: invented quote → rejected.
        self::assertFalse(VoiceScribeService::quoteIsSubstringOfTranscript(
            'I have been taking warfarin for years',
            $transcript,
        ));

        // Empty quote is a no-op (the rule only applies when the insight
        // actually carries a quote — forward compat with pre-quote insights).
        self::assertTrue(VoiceScribeService::quoteIsSubstringOfTranscript(
            '',
            $transcript,
        ));

        // Empty transcript with non-empty quote → rejected.
        self::assertFalse(VoiceScribeService::quoteIsSubstringOfTranscript(
            'something the patient supposedly said',
            '',
        ));

        // Result error code constant is the single source of truth for the
        // ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT marker the AJAX handler echoes.
        // Use the constant on a runtime VoiceScribeReviewResult instance so
        // PHPStan does not collapse the assertion to a literal-vs-literal
        // tautology.
        $rejection = new VoiceScribeReviewResult(
            success: false,
            editDistance: null,
            originalText: '',
            errorCode: VoiceScribeReviewResult::ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT,
        );
        self::assertSame(
            'ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT',
            $rejection->errorCode,
        );
    }
}
