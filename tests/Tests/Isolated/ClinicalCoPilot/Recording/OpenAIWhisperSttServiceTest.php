<?php

/**
 * OpenAIWhisperSttServiceTest — covers the input-guard contracts.
 * Network paths are not exercised in the isolated suite (no outbound calls).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Recording\OpenAIWhisperSttService;
use OpenEMR\ClinicalCoPilot\Recording\SttException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class OpenAIWhisperSttServiceTest extends TestCase
{
    public function testRejectsEmptyAudio(): void
    {
        $svc = new OpenAIWhisperSttService('sk-fake', new NullLogger());
        $this->expectException(SttException::class);
        $this->expectExceptionMessage('STT input is empty');
        $svc->transcribe('', 'audio/webm');
    }

    public function testRejectsAudioOverSizeLimit(): void
    {
        $svc = new OpenAIWhisperSttService('sk-fake', new NullLogger());
        $tooBig = str_repeat('A', 26 * 1024 * 1024); // > 25MB cap
        $this->expectException(SttException::class);
        $this->expectExceptionMessage('STT input exceeds maximum size');
        $svc->transcribe($tooBig, 'audio/webm');
    }

    public function testRejectsMissingApiKey(): void
    {
        $svc = new OpenAIWhisperSttService('', new NullLogger());
        $this->expectException(SttException::class);
        $this->expectExceptionMessage('STT API key is not configured');
        $svc->transcribe('hello-bytes', 'audio/webm');
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mimeProvider(): array
    {
        return [
            'webm-opus' => ['audio/webm;codecs=opus', 'webm'],
            'webm'      => ['audio/webm',             'webm'],
            'ogg'       => ['audio/ogg',              'ogg'],
            'mp4'       => ['audio/mp4',              'm4a'],
            'mpeg'      => ['audio/mpeg',             'mp3'],
            'wav'       => ['audio/wav',              'wav'],
            'wave'      => ['audio/wave',             'wav'],
            'flac'      => ['audio/flac',             'flac'],
            'unknown'   => ['application/octet',      'webm'],
        ];
    }

    #[DataProvider('mimeProvider')]
    public function testExtensionForMimeTypeMapping(string $mime, string $expected): void
    {
        $svc = new OpenAIWhisperSttService('sk-fake', new NullLogger());
        $method = new ReflectionMethod(OpenAIWhisperSttService::class, 'extensionForMimeType');

        self::assertSame($expected, (string) $method->invoke($svc, $mime));
    }
}
