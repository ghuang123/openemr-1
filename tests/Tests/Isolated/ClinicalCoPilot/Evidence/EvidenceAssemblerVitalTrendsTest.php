<?php

/**
 * EvidenceAssemblerVitalTrendsTest — locks the new vitals series + trend
 * classifier introduced in S10.
 *
 * The fetcher itself talks to QueryUtils, which requires a live DB and is out
 * of scope for isolated tests. The deterministic shape transform
 * (`buildVitalsFromRows`) and trend classifier (`classifyTrend`) are extracted
 * as protected methods on the assembler; this test exposes them via a Testable
 * subclass and drives them with synthetic input rows.
 *
 * Backward-compat assertion: the top-level scalar fields (`bps`, `bpd`,
 * `pulse`, `weight`, `BMI`, `temperature`, `date`) MUST hold the LATEST value
 * so existing verifier code (BP severity, freshness) continues to work.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * Exposes protected vitals helpers so the trend classifier and shape builder
 * can be exercised without a live DB. The concrete EvidenceAssembler stays
 * narrow; this subclass is a test-only seam.
 */
final class TestableEvidenceAssemblerVitals extends EvidenceAssembler
{
    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    public function publicBuildVitalsFromRows(array $rows): ?array
    {
        return $this->buildVitalsFromRows($rows);
    }

    /**
     * @param list<array{date: string|null, value: float|int|null}> $series
     * @return 'up'|'down'|'stable'|'insufficient_data'
     */
    public function publicClassifyTrend(array $series): string
    {
        return self::classifyTrend($series);
    }
}

final class EvidenceAssemblerVitalTrendsTest extends TestCase
{
    private TestableEvidenceAssemblerVitals $assembler;

    protected function setUp(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 00:00:00');
            }
        };

        $this->assembler = new TestableEvidenceAssemblerVitals($clock, new NullLogger());
    }

    // ------------------------------------------------------------------
    // testRecentVitalsReturnsLast5PerMeasure
    // ------------------------------------------------------------------

    public function testRecentVitalsReturnsLast5PerMeasure(): void
    {
        // Five readings, newest first (matches SQL ORDER BY date DESC, id DESC).
        $rows = [
            ['date' => '2026-04-30', 'bps' => 138, 'bpd' => 88, 'weight' => 178, 'BMI' => 27.5, 'pulse' => 72, 'temperature' => 98.6],
            ['date' => '2026-03-15', 'bps' => 132, 'bpd' => 84, 'weight' => 180, 'BMI' => 27.8, 'pulse' => 70, 'temperature' => 98.4],
            ['date' => '2026-02-01', 'bps' => 128, 'bpd' => 82, 'weight' => 182, 'BMI' => 28.1, 'pulse' => 68, 'temperature' => 98.5],
            ['date' => '2026-01-10', 'bps' => 124, 'bpd' => 80, 'weight' => 185, 'BMI' => 28.6, 'pulse' => 66, 'temperature' => 98.7],
            ['date' => '2025-12-01', 'bps' => 120, 'bpd' => 78, 'weight' => 187, 'BMI' => 28.9, 'pulse' => 64, 'temperature' => 98.6],
        ];

        $result = $this->assembler->publicBuildVitalsFromRows($rows);

        self::assertNotNull($result);

        // Top-level latest scalars (backward compat for existing verifier code).
        self::assertSame('2026-04-30', $result['date']);
        self::assertSame(138, $result['bps']);
        self::assertSame(88, $result['bpd']);
        self::assertSame(178.0, $result['weight']);
        self::assertSame(27.5, $result['BMI']);
        self::assertSame(72, $result['pulse']);
        self::assertSame(98.6, $result['temperature']);

        // Each per-measure series has 5 entries newest-first.
        self::assertCount(5, $result['bps_series']);
        self::assertCount(5, $result['bpd_series']);
        self::assertCount(5, $result['weight_series']);
        self::assertCount(5, $result['bmi_series']);
        self::assertCount(5, $result['pulse_series']);
        self::assertCount(5, $result['temperature_series']);

        // Newest entry holds the same date as the top-level `date` field.
        self::assertSame('2026-04-30', $result['bps_series'][0]['date']);
        self::assertSame(138, $result['bps_series'][0]['value']);
        self::assertSame('2025-12-01', $result['bps_series'][4]['date']);
        self::assertSame(120, $result['bps_series'][4]['value']);
    }

    public function testRecentVitalsReturnsNullWhenNoRows(): void
    {
        self::assertNull($this->assembler->publicBuildVitalsFromRows([]));
    }

    public function testRecentVitalsBackwardCompatLatestFieldsPopulated(): void
    {
        // Single-row case must still produce all top-level scalars so the
        // existing verifier (BP severity, freshness) doesn't regress.
        $rows = [
            ['date' => '2026-04-30', 'bps' => 142, 'bpd' => 117, 'weight' => 200, 'BMI' => 31.0, 'pulse' => 88, 'temperature' => 99.0],
        ];

        $result = $this->assembler->publicBuildVitalsFromRows($rows);

        self::assertNotNull($result);
        self::assertSame(142, $result['bps']);
        self::assertSame(117, $result['bpd']);
        // Single-row series → still a list of 1 entry (not 5).
        self::assertCount(1, $result['bps_series']);
        // Trends with only 1 reading → insufficient_data.
        self::assertSame('insufficient_data', $result['trend']['bp']);
        self::assertSame('insufficient_data', $result['trend']['weight']);
    }

    // ------------------------------------------------------------------
    // testVitalTrendUpDetectedOnRising
    // ------------------------------------------------------------------

    public function testVitalTrendUpDetectedOnRising(): void
    {
        // Latest 3 systolic readings: 145, 130, 120. Newest (145) vs
        // oldest-of-3 (120) = +20.8% → up.
        $series = [
            ['date' => '2026-04-30', 'value' => 145],
            ['date' => '2026-03-15', 'value' => 130],
            ['date' => '2026-02-01', 'value' => 120],
            ['date' => '2026-01-10', 'value' => 118],
            ['date' => '2025-12-01', 'value' => 116],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('up', $verdict);
    }

    public function testVitalTrendDownDetectedOnFalling(): void
    {
        // Weight series: 200 → 215 → 230 (newest first means descending).
        $series = [
            ['date' => '2026-04-30', 'value' => 200.0],
            ['date' => '2026-03-15', 'value' => 215.0],
            ['date' => '2026-02-01', 'value' => 230.0],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('down', $verdict);
    }

    // ------------------------------------------------------------------
    // testVitalTrendStableOnFlat
    // ------------------------------------------------------------------

    public function testVitalTrendStableOnFlat(): void
    {
        // 3 readings within the 10% noise band → stable.
        $series = [
            ['date' => '2026-04-30', 'value' => 124],
            ['date' => '2026-03-15', 'value' => 122],
            ['date' => '2026-02-01', 'value' => 120],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('stable', $verdict);
    }

    public function testVitalTrendInsufficientDataWhenLessThanThreeReadings(): void
    {
        $series = [
            ['date' => '2026-04-30', 'value' => 145],
            ['date' => '2026-03-15', 'value' => 120],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('insufficient_data', $verdict);
    }

    public function testVitalTrendInsufficientDataWhenSomeReadingsAreNull(): void
    {
        // Only 2 valid readings (pulse occasionally not captured); trend
        // classifier must not assume it has 3.
        $series = [
            ['date' => '2026-04-30', 'value' => 145],
            ['date' => '2026-03-15', 'value' => null],
            ['date' => '2026-02-01', 'value' => 120],
            ['date' => '2026-01-10', 'value' => null],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('insufficient_data', $verdict);
    }

    public function testVitalTrendStableWhenBaselineIsZero(): void
    {
        // Degenerate baseline — division-by-zero guard returns stable rather
        // than fabricate a direction from 0.
        $series = [
            ['date' => '2026-04-30', 'value' => 5.0],
            ['date' => '2026-03-15', 'value' => 3.0],
            ['date' => '2026-02-01', 'value' => 0.0],
        ];

        $verdict = $this->assembler->publicClassifyTrend($series);

        self::assertSame('stable', $verdict);
    }
}
