<?php

/**
 * InsightGeneratorTest — covers the end-to-end happy path, schema
 * validation, and the silent-failure contract (LLM throws → empty result,
 * unparseable output → empty result, kind out of allowed set → drop card).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Recording\InsightGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class InsightGeneratorTest extends TestCase
{
    public function testEmptyTranscriptReturnsEmpty(): void
    {
        $gen = new InsightGenerator(new FakeLlmClient('{}'), new NullLogger());
        self::assertSame([], $gen->generate('   ', '{}'));
    }

    public function testValidJsonProducesInsightCards(): void
    {
        $payload = json_encode([
            'insights' => [
                [
                    'kind' => 'red_flag',
                    'text' => 'Patient reports chest pain radiating to left arm.',
                    'quote' => 'It started yesterday and goes down my left arm.',
                    'confidence' => 0.85,
                ],
                [
                    'kind' => 'follow_up_question',
                    'text' => 'Ask whether pain is associated with exertion.',
                    'quote' => 'I notice it when I climb stairs.',
                    'confidence' => 0.6,
                ],
            ],
        ]);
        $llm = new FakeLlmClient($payload);
        $gen = new InsightGenerator($llm, new NullLogger());

        $result = $gen->generate('chest pain transcript ...', '{"problems":[]}');

        self::assertCount(2, $result);
        self::assertSame('red_flag', $result[0]['kind']);
        self::assertSame(0.85, $result[0]['confidence']);
        self::assertSame('follow_up_question', $result[1]['kind']);
    }

    public function testUnknownKindIsDropped(): void
    {
        $payload = json_encode([
            'insights' => [
                ['kind' => 'send_to_specialist', 'text' => 'send', 'quote' => 'q', 'confidence' => 0.9],
                ['kind' => 'chart_update',       'text' => 'BP today 150/95', 'quote' => 'BP 150/95', 'confidence' => 0.7],
            ],
        ]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('something', '{}');

        self::assertCount(1, $result);
        self::assertSame('chart_update', $result[0]['kind']);
    }

    public function testTextOver200CharsIsDropped(): void
    {
        $tooLong = str_repeat('a', 201);
        $payload = json_encode([
            'insights' => [
                ['kind' => 'red_flag', 'text' => $tooLong, 'quote' => 'q', 'confidence' => 0.5],
                ['kind' => 'red_flag', 'text' => 'short', 'quote' => 'q', 'confidence' => 0.5],
            ],
        ]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('something', '{}');

        self::assertCount(1, $result);
        self::assertSame('short', $result[0]['text']);
    }

    public function testInvalidJsonReturnsEmpty(): void
    {
        $gen = new InsightGenerator(new FakeLlmClient('not-a-json'), new NullLogger());
        self::assertSame([], $gen->generate('something happened', '{}'));
    }

    public function testResultIsCappedAt5Insights(): void
    {
        $insights = [];
        for ($i = 0; $i < 8; $i++) {
            $insights[] = [
                'kind' => 'follow_up_question',
                'text' => 'Q ' . $i,
                'quote' => 'q',
                'confidence' => 0.5,
            ];
        }
        $payload = json_encode(['insights' => $insights]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('blah', '{}');

        self::assertSame(5, count($result));
    }

    public function testFencedJsonIsAccepted(): void
    {
        $inner = json_encode([
            'insights' => [
                ['kind' => 'medication_check', 'text' => 'verify lisinopril dose', 'quote' => 'taking 10mg', 'confidence' => 0.7],
            ],
        ]);
        $payload = "```json\n" . $inner . "\n```";
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('takes lisinopril', '{}');

        self::assertCount(1, $result);
        self::assertSame('medication_check', $result[0]['kind']);
    }

    public function testConfidenceClampedToZeroToOne(): void
    {
        $payload = json_encode([
            'insights' => [
                ['kind' => 'red_flag', 'text' => 'over', 'quote' => 'q', 'confidence' => 5.0],
                ['kind' => 'red_flag', 'text' => 'under', 'quote' => 'q', 'confidence' => -0.5],
            ],
        ]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('blah', '{}');

        self::assertCount(2, $result);
        self::assertSame(1.0, $result[0]['confidence']);
        self::assertSame(0.0, $result[1]['confidence']);
    }
}
