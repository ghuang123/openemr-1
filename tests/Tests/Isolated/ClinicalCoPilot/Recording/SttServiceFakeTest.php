<?php

/**
 * SttServiceFakeTest — covers the deterministic STT contract used in tests
 * and the eval harness. Verifies queue ordering, fixed-response fallback,
 * exception path, and that audio bytes are NOT retained on the result.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Recording\FakeSttService;
use OpenEMR\ClinicalCoPilot\Recording\SttException;
use OpenEMR\ClinicalCoPilot\Recording\SttResult;
use PHPUnit\Framework\TestCase;

final class SttServiceFakeTest extends TestCase
{
    public function testFixedResponseIsReturnedWhenNoQueue(): void
    {
        $stt = new FakeSttService('hello world');
        $result = $stt->transcribe('binary-bytes', 'audio/webm');

        self::assertInstanceOf(SttResult::class, $result);
        self::assertSame('hello world', $result->text);
        self::assertSame(1, $stt->getCallCount());
        // Result carries only metadata + byte count — no raw audio.
        self::assertSame(strlen('binary-bytes'), $result->audioBytesIn);
    }

    public function testQueuedResponsesAreReturnedInOrder(): void
    {
        $stt = new FakeSttService('FALLBACK');
        $stt->queueResponses(['first', 'second']);

        self::assertSame('first',    $stt->transcribe('a', 'audio/webm')->text);
        self::assertSame('second',   $stt->transcribe('a', 'audio/webm')->text);
        self::assertSame('FALLBACK', $stt->transcribe('a', 'audio/webm')->text);
        self::assertSame(3, $stt->getCallCount());
    }

    public function testThrowsWhenConfiguredToFail(): void
    {
        $stt = new FakeSttService('unused');
        $stt->setShouldThrow(true);
        $this->expectException(SttException::class);
        $stt->transcribe('a', 'audio/webm');
    }

    public function testResultModelIdIsStable(): void
    {
        $stt = new FakeSttService();
        $r = $stt->transcribe('a', 'audio/webm');
        self::assertSame('fake-whisper-v1', $r->modelId);
        self::assertGreaterThanOrEqual(0.0, $r->latencyMs);
    }
}
