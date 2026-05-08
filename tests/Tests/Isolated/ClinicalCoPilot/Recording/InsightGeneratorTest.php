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
        $chartTarget = ['category' => 'problem', 'operation' => 'add', 'fields' => ['title' => 'Chest pain', 'begdate' => '2026-05-03']];
        $payload = json_encode([
            'insights' => [
                [
                    'kind' => 'chart_update',
                    'text' => 'Patient reports chest pain radiating to left arm.',
                    'quote' => 'It started yesterday and goes down my left arm.',
                    'confidence' => 0.85,
                    'chart_target' => $chartTarget,
                ],
                [
                    'kind' => 'chart_update',
                    'text' => 'Ask whether pain is associated with exertion.',
                    'quote' => 'I notice it when I climb stairs.',
                    'confidence' => 0.6,
                    'chart_target' => ['category' => 'note', 'operation' => 'add', 'fields' => ['title' => 'Visit Note', 'body' => 'Exertional chest pain noted']],
                ],
            ],
        ]);
        $llm = new FakeLlmClient($payload);
        $gen = new InsightGenerator($llm, new NullLogger());

        $result = $gen->generate('chest pain transcript ...', '{"problems":[]}');

        self::assertCount(2, $result);
        self::assertSame('chart_update', $result[0]['kind']);
        self::assertSame(0.85, $result[0]['confidence']);
        self::assertSame('chart_update', $result[1]['kind']);
    }

    public function testGenerationUsesStructuredSchemaAndEmitsLangfuseGeneration(): void
    {
        $payload = json_encode([
            'insights' => [
                [
                    'kind' => 'chart_update',
                    'text' => 'Patient reports OTC ibuprofen use for headaches.',
                    'quote' => 'taking over-the-counter ibuprofen',
                    'confidence' => 0.85,
                    'chart_target' => [
                        'category' => 'note',
                        'operation' => 'add',
                        'fields' => ['title' => 'Visit Note', 'body' => 'OTC ibuprofen use discussed'],
                    ],
                ],
            ],
        ]);
        self::assertIsString($payload);
        $llm = new FakeLlmClient($payload);
        $observability = new RecordingInsightObservabilityService();
        $gen = new InsightGenerator($llm, new NullLogger(), $observability);

        $result = $gen->generate('patient is taking over-the-counter ibuprofen', '{}');

        self::assertCount(1, $result);
        self::assertIsArray($llm->getLastResponseSchema());
        self::assertSame('record_in_visit_insights', $llm->getLastResponseSchema()['name']);
        self::assertSame('clinical_copilot.voice_scribe.insight.llm', $observability->generations[0]['name']);
        self::assertSame('fake-model-v1', $observability->generations[0]['model']);
        self::assertSame(100, $observability->generations[0]['input_tokens']);
        self::assertSame(50, $observability->generations[0]['output_tokens']);
    }

    public function testUnknownKindIsDropped(): void
    {
        $chartTarget = ['category' => 'problem', 'operation' => 'add', 'fields' => ['title' => 'Hypertension', 'begdate' => '2026-05-03']];
        $payload = json_encode([
            'insights' => [
                ['kind' => 'send_to_specialist', 'text' => 'send', 'quote' => 'q', 'confidence' => 0.9, 'chart_target' => $chartTarget],
                ['kind' => 'chart_update',       'text' => 'BP today 150/95', 'quote' => 'BP 150/95', 'confidence' => 0.7, 'chart_target' => $chartTarget],
            ],
        ]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('something', '{}');

        self::assertCount(1, $result);
        self::assertSame('chart_update', $result[0]['kind']);
    }

    public function testTextOver200CharsIsDropped(): void
    {
        $tooLong    = str_repeat('a', 201);
        $chartTarget = ['category' => 'note', 'operation' => 'add', 'fields' => ['title' => 'Visit Note', 'body' => 'observation']];
        $payload = json_encode([
            'insights' => [
                ['kind' => 'chart_update', 'text' => $tooLong, 'quote' => 'q', 'confidence' => 0.5, 'chart_target' => $chartTarget],
                ['kind' => 'chart_update', 'text' => 'short',  'quote' => 'q', 'confidence' => 0.5, 'chart_target' => $chartTarget],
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
        $chartTarget = ['category' => 'note', 'operation' => 'add', 'fields' => ['title' => 'Visit Note', 'body' => 'observation']];
        $insights = [];
        for ($i = 0; $i < 8; $i++) {
            $insights[] = [
                'kind'         => 'chart_update',
                'text'         => 'Q ' . $i,
                'quote'        => 'q',
                'confidence'   => 0.5,
                'chart_target' => $chartTarget,
            ];
        }
        $payload = json_encode(['insights' => $insights]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('blah', '{}');

        self::assertSame(5, count($result));
    }

    public function testFencedJsonIsAccepted(): void
    {
        $chartTarget = ['category' => 'medication', 'operation' => 'add', 'fields' => ['title' => 'Lisinopril', 'begdate' => '2026-05-03']];
        $inner = json_encode([
            'insights' => [
                ['kind' => 'chart_update', 'text' => 'verify lisinopril dose', 'quote' => 'taking 10mg', 'confidence' => 0.7, 'chart_target' => $chartTarget],
            ],
        ]);
        $payload = "```json\n" . $inner . "\n```";
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('takes lisinopril', '{}');

        self::assertCount(1, $result);
        self::assertSame('chart_update', $result[0]['kind']);
    }

    public function testConfidenceClampedToZeroToOne(): void
    {
        $chartTarget = ['category' => 'problem', 'operation' => 'add', 'fields' => ['title' => 'Condition', 'begdate' => '2026-05-03']];
        $payload = json_encode([
            'insights' => [
                ['kind' => 'chart_update', 'text' => 'over',  'quote' => 'q', 'confidence' => 5.0,  'chart_target' => $chartTarget],
                ['kind' => 'chart_update', 'text' => 'under', 'quote' => 'q', 'confidence' => -0.5, 'chart_target' => $chartTarget],
            ],
        ]);
        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('blah', '{}');

        self::assertCount(2, $result);
        self::assertSame(1.0, $result[0]['confidence']);
        self::assertSame(0.0, $result[1]['confidence']);
    }
}
