<?php

/**
 * Compare a W2 eval result against the committed baseline.
 *
 * Exits non-zero when any rubric drops below threshold or regresses by more
 * than the allowed tolerance. The script accepts both the current harness
 * shape (`rubric_pass_rates`) and the earlier workflow contract shape
 * (`rubrics`) so CI remains stable while the report format evolves.
 *
 * Usage:
 *   php tests/eval/bin/compare-rubrics.php baseline.json result.json \
 *     --regression-tolerance=0.05 \
 *     --summary-output=eval-summary.md \
 *     --json-output=eval-comparison.json
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

final class CompareRubricsCommand
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        try {
            $options = self::parseArgs($argv);
            $baseline = self::readJson($options['baseline']);
            $result = self::readJson($options['result']);

            $baselineRates = self::extractRates($baseline);
            $resultRates = self::extractRates($result);
            if ($resultRates === []) {
                throw new RuntimeException('Result report has no rubric pass-rate entries.');
            }

            $failures = [];
            $rubrics = [];
            foreach ($resultRates as $name => $current) {
                $threshold = $current['threshold'];
                $baselineEntry = $baselineRates[$name] ?? null;
                $baselineRate = is_array($baselineEntry) ? $baselineEntry['rate'] : null;

                if ($current['rate'] < $threshold - 1e-9) {
                    $failures[] = sprintf(
                        'rubric "%s" pass rate %.1f%% below threshold %.1f%%',
                        $name,
                        $current['rate'] * 100,
                        $threshold * 100,
                    );
                }

                if (is_float($baselineRate) && ($baselineRate - $current['rate']) > $options['tolerance']) {
                    $failures[] = sprintf(
                        'rubric "%s" regressed %.1f%% (baseline %.1f%%, current %.1f%%)',
                        $name,
                        ($baselineRate - $current['rate']) * 100,
                        $baselineRate * 100,
                        $current['rate'] * 100,
                    );
                }

                $rubrics[$name] = [
                    'baseline_rate' => $baselineRate,
                    'current_rate'  => $current['rate'],
                    'threshold'     => $threshold,
                    'passed'        => $current['passed'],
                    'total'         => $current['total'],
                ];
            }

            $comparison = [
                'schema_version'       => '1',
                'overall_passed'       => $failures === [],
                'regression_tolerance' => $options['tolerance'],
                'failures'             => $failures,
                'rubrics'              => $rubrics,
                'baseline_file'        => $options['baseline'],
                'result_file'          => $options['result'],
            ];

            if ($options['json_output'] !== null) {
                self::writeFile($options['json_output'], self::encodeJson($comparison));
            }

            $summary = self::renderMarkdown($comparison);
            if ($options['summary_output'] !== null) {
                self::writeFile($options['summary_output'], $summary);
            }
            fwrite(STDOUT, $summary);

            return $failures === [] ? 0 : 1;
        } catch (Throwable $e) {
            fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
            return 2;
        }
    }

    /**
     * @param list<string> $argv
     * @return array{baseline:string,result:string,tolerance:float,summary_output:?string,json_output:?string}
     */
    private static function parseArgs(array $argv): array
    {
        $positionals = [];
        $options = [
            'tolerance'      => 0.05,
            'summary_output' => null,
            'json_output'    => null,
        ];

        foreach (array_slice($argv, 1) as $arg) {
            if (!str_starts_with($arg, '--')) {
                $positionals[] = $arg;
                continue;
            }

            [$flag, $value] = array_pad(explode('=', $arg, 2), 2, null);
            if ($value === null || $value === '') {
                throw new RuntimeException('Flag requires --name=value form: ' . $flag);
            }

            switch ($flag) {
                case '--regression-tolerance':
                    if (!is_numeric($value)) {
                        throw new RuntimeException('regression tolerance must be numeric');
                    }
                    $options['tolerance'] = (float) $value;
                    break;

                case '--summary-output':
                    $options['summary_output'] = $value;
                    break;

                case '--json-output':
                    $options['json_output'] = $value;
                    break;

                default:
                    throw new RuntimeException('Unknown flag: ' . $flag);
            }
        }

        if (count($positionals) !== 2) {
            throw new RuntimeException(
                'Usage: compare-rubrics.php baseline.json result.json [--regression-tolerance=0.05]',
            );
        }

        return [
            'baseline'       => $positionals[0],
            'result'         => $positionals[1],
            'tolerance'      => (float) $options['tolerance'],
            'summary_output' => is_string($options['summary_output']) ? $options['summary_output'] : null,
            'json_output'    => is_string($options['json_output']) ? $options['json_output'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('File not found: ' . $path);
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new RuntimeException('Unable to read: ' . $path);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON: ' . $path);
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, array{rate:float,threshold:float,passed:int,total:int}>
     */
    private static function extractRates(array $report): array
    {
        $out = [];

        $currentShape = $report['rubric_pass_rates'] ?? null;
        if (is_array($currentShape)) {
            foreach ($currentShape as $name => $entry) {
                if (!is_string($name) || !is_array($entry)) {
                    continue;
                }
                $rate = self::floatValue($entry['rate'] ?? null);
                $threshold = self::floatValue($entry['threshold'] ?? null) ?? 1.0;
                if ($rate === null) {
                    continue;
                }
                $out[$name] = [
                    'rate'      => $rate,
                    'threshold' => $threshold,
                    'passed'    => self::intValue($entry['passed'] ?? null) ?? 0,
                    'total'     => self::intValue($entry['total'] ?? null) ?? 0,
                ];
            }
            return $out;
        }

        $legacyShape = $report['rubrics'] ?? null;
        if (is_array($legacyShape)) {
            foreach ($legacyShape as $name => $entry) {
                if (!is_string($name) || !is_array($entry)) {
                    continue;
                }
                $rate = self::floatValue($entry['pct'] ?? null) ?? self::floatValue($entry['rate'] ?? null);
                $threshold = self::floatValue($entry['threshold'] ?? null) ?? 1.0;
                if ($rate === null) {
                    continue;
                }
                $out[$name] = [
                    'rate'      => $rate,
                    'threshold' => $threshold,
                    'passed'    => self::intValue($entry['pass'] ?? null)
                        ?? self::intValue($entry['passed'] ?? null)
                        ?? 0,
                    'total'     => self::intValue($entry['total'] ?? null) ?? 0,
                ];
            }
        }

        return $out;
    }

    private static function floatValue(mixed $value): ?float
    {
        return is_float($value) || is_int($value) ? (float) $value : null;
    }

    private static function intValue(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $comparison
     */
    private static function renderMarkdown(array $comparison): string
    {
        $lines = [];
        $lines[] = '## Co-Pilot Eval Gate';
        $lines[] = '';
        $lines[] = ($comparison['overall_passed'] ?? false) === true
            ? '**Status:** PASS'
            : '**Status:** FAIL';
        $lines[] = '';
        $lines[] = '| Rubric | Baseline | Current | Threshold | Result |';
        $lines[] = '|---|---:|---:|---:|---|';

        $rubrics = is_array($comparison['rubrics'] ?? null) ? $comparison['rubrics'] : [];
        foreach ($rubrics as $name => $entry) {
            if (!is_string($name) || !is_array($entry)) {
                continue;
            }
            $baseline = self::floatValue($entry['baseline_rate'] ?? null);
            $current = self::floatValue($entry['current_rate'] ?? null) ?? 0.0;
            $threshold = self::floatValue($entry['threshold'] ?? null) ?? 1.0;
            $ok = $current >= $threshold - 1e-9
                && (
                    $baseline === null
                    || ($baseline - $current) <= (float) ($comparison['regression_tolerance'] ?? 0.05)
                );
            $lines[] = sprintf(
                '| `%s` | %s | %.1f%% | %.1f%% | %s |',
                $name,
                $baseline === null ? 'n/a' : sprintf('%.1f%%', $baseline * 100),
                $current * 100,
                $threshold * 100,
                $ok ? 'OK' : 'FAIL',
            );
        }

        $failures = is_array($comparison['failures'] ?? null) ? $comparison['failures'] : [];
        if ($failures !== []) {
            $lines[] = '';
            $lines[] = '### Failures';
            foreach ($failures as $failure) {
                if (is_string($failure)) {
                    $lines[] = '- ' . $failure;
                }
            }
        }

        $lines[] = '';
        return implode(PHP_EOL, $lines);
    }

    private static function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create directory: ' . $dir);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function encodeJson(array $value): string
    {
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode JSON output.');
        }
        return $json . PHP_EOL;
    }
}

exit(CompareRubricsCommand::main($_SERVER['argv'] ?? []));
