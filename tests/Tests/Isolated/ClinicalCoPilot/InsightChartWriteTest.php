<?php

/**
 * InsightChartWriteTest — verifies that InsightGenerator.normalizeOne()
 * enforces the chart_target requirement added in the closed-loop chart-write
 * feature: insights without a valid chart_target are dropped, insights with a
 * valid one are accepted and returned with the normalised chart_target array.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Recording\InsightGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class InsightChartWriteTest extends TestCase
{
    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Invoke the private normalizeOne() method via reflection.
     *
     * @param mixed $entry
     * @return array<string, mixed>|null
     */
    private function normalizeOne(mixed $entry): ?array
    {
        $gen = new InsightGenerator(new FakeLlmClient('{}'), new NullLogger());
        $ref = new \ReflectionMethod(InsightGenerator::class, 'normalizeOne');
        /** @var array<string, mixed>|null $result */
        $result = $ref->invoke($gen, $entry);
        return $result;
    }

    // ── Test 1: normalizeOne drops insight without chart_target ──────────────

    public function testNormalizeOneDropsInsightWithoutChartTarget(): void
    {
        $entry = [
            'kind'       => 'chart_update',
            'text'       => 'Patient has hypertension.',
            'quote'      => 'My blood pressure has been high.',
            'confidence' => 0.8,
            // No chart_target
        ];

        $result = $this->normalizeOne($entry);

        self::assertNull($result, 'Insight without chart_target must be dropped');
    }

    // ── Test 2: normalizeOne accepts insight with valid chart_target ─────────

    public function testNormalizeOneAcceptsInsightWithChartTarget(): void
    {
        $entry = [
            'kind'       => 'chart_update',
            'text'       => 'Patient reports hypertension.',
            'quote'      => 'My blood pressure has been high.',
            'confidence' => 0.8,
            'chart_target' => [
                'category'  => 'problem',
                'operation' => 'add',
                'fields'    => ['title' => 'Hypertension', 'begdate' => '2026-05-03'],
            ],
        ];

        $result = $this->normalizeOne($entry);

        self::assertNotNull($result, 'Insight with valid chart_target must not be dropped');
        self::assertSame('chart_update', $result['kind']);
        self::assertIsArray($result['chart_target']);
        self::assertSame('problem', $result['chart_target']['category']);
        self::assertSame('add', $result['chart_target']['operation']);
        self::assertIsArray($result['chart_target']['fields']);
        self::assertSame('Hypertension', $result['chart_target']['fields']['title']);
    }

    // ── Test 3: normalizeOne drops insight with invalid category ─────────────

    public function testNormalizeOneDropsInsightWithInvalidChartTargetCategory(): void
    {
        $entry = [
            'kind'       => 'chart_update',
            'text'       => 'Refer to cardiology.',
            'quote'      => 'I think you need a specialist.',
            'confidence' => 0.7,
            'chart_target' => [
                'category'  => 'referral',  // not a valid category
                'operation' => 'add',
                'fields'    => ['title' => 'Cardiology referral'],
            ],
        ];

        $result = $this->normalizeOne($entry);

        self::assertNull($result, 'Insight with invalid chart_target category must be dropped');
    }

    // ── Bonus: verify full generate() pipeline propagates chart_target ────────

    public function testGeneratePropagatesChartTarget(): void
    {
        $payload = json_encode([
            'insights' => [
                [
                    'kind'       => 'chart_update',
                    'text'       => 'Patient has hypertension.',
                    'quote'      => 'Blood pressure been high.',
                    'confidence' => 0.85,
                    'chart_target' => [
                        'category'  => 'problem',
                        'operation' => 'add',
                        'fields'    => ['title' => 'Hypertension', 'begdate' => '2026-05-03'],
                    ],
                ],
                [
                    // This one has no chart_target → should be dropped
                    'kind'       => 'chart_update',
                    'text'       => 'Something without target.',
                    'quote'      => 'Some quote here.',
                    'confidence' => 0.5,
                ],
            ],
        ]);

        $gen = new InsightGenerator(new FakeLlmClient($payload), new NullLogger());
        $result = $gen->generate('patient has high BP', '{}');

        self::assertCount(1, $result);
        self::assertArrayHasKey('chart_target', $result[0]);
        self::assertSame('problem', $result[0]['chart_target']['category']);
    }
}
