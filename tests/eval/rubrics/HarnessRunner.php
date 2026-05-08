<?php

/**
 * HarnessRunner — orchestrates a full eval run across all golden cases.
 *
 * Extracted from `run.php` so PHPStan can fully type-check the runner
 * (PHPStan analyzes class methods deeper than file-scope code, and the
 * project rule `openemr.noGlobalNsFunctions` rules out top-level
 * helper functions). The CLI script is a thin shell that parses
 * argv and delegates here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

final class HarnessRunner
{
    /**
     * @param array<string, RubricInterface> $rubrics
     */
    public function __construct(
        private readonly array $rubrics,
        private readonly string $casesDir,
        private readonly string $resultsDir,
    ) {
    }

    /**
     * @param array<string, mixed> $options keyed by 'strict', 'regression', 'skip_retrieval'
     * @return array<string, mixed> The final report (also written to disk).
     */
    public function run(array $options): array
    {
        $strict         = ($options['strict'] ?? false) === true;
        $regressionTest = ($options['regression'] ?? false) === true;
        $skipRetrieval  = ($options['skip_retrieval'] ?? false) === true;

        $cases = $this->loadCases($skipRetrieval, $strict);

        $startTs = microtime(true);

        /** @var array<string, array{passed:int,total:int,fails:list<array<string,string>>}> $byCategory */
        $byCategory = [];
        /** @var array<string, array{passed:int,total:int}> $byRubric */
        $byRubric = [];
        /** @var list<array<string, mixed>> $perCase */
        $perCase = [];

        foreach ($cases as $case) {
            $caseId = is_string($case['id'] ?? null) ? $case['id'] : 'unknown';
            $category = is_string($case['category'] ?? null) ? $case['category'] : 'unknown';
            $declaredRaw = $case['rubrics'] ?? [];
            $declared = is_array($declaredRaw) ? $declaredRaw : [];
            $declared = $this->withGlobalRubrics($declared);

            $actualResult = CaseRunner::buildActualResult($case, $regressionTest);

            $caseRubricResults = [];
            $caseAllPassed = true;

            foreach ($declared as $rubricName) {
                if (!isset($this->rubrics[$rubricName])) {
                    $caseAllPassed = false;
                    $caseRubricResults[$rubricName] = [
                        'passed' => false,
                        'reason' => 'unknown rubric',
                    ];
                    continue;
                }
                $rubric = $this->rubrics[$rubricName];
                $passed = $rubric->evaluate($case, $actualResult);
                $caseRubricResults[$rubricName] = [
                    'passed' => $passed,
                    'reason' => $passed ? null : ($rubric->lastFailureReason() ?? 'unspecified'),
                ];
                if (!$passed) {
                    $caseAllPassed = false;
                }

                if (!isset($byRubric[$rubricName])) {
                    $byRubric[$rubricName] = ['passed' => 0, 'total' => 0];
                }
                $byRubric[$rubricName]['total']++;
                if ($passed) {
                    $byRubric[$rubricName]['passed']++;
                }
            }

            if (!isset($byCategory[$category])) {
                $byCategory[$category] = ['passed' => 0, 'total' => 0, 'fails' => []];
            }
            $byCategory[$category]['total']++;
            if ($caseAllPassed) {
                $byCategory[$category]['passed']++;
            } else {
                foreach ($caseRubricResults as $rn => $rr) {
                    if (!$rr['passed']) {
                        $byCategory[$category]['fails'][] = [
                            'case_id' => $caseId,
                            'rubric'  => $rn,
                            'reason'  => is_string($rr['reason']) ? $rr['reason'] : 'unspecified',
                        ];
                    }
                }
            }

            $perCase[] = [
                'id'       => $caseId,
                'category' => $category,
                'passed'   => $caseAllPassed,
                'rubrics'  => $caseRubricResults,
            ];
        }

        $elapsed = microtime(true) - $startTs;

        $rubricPassRates = $this->computePassRates($byRubric);
        $failures = $this->computeFailures($rubricPassRates);

        // 5% regression check vs baseline.
        $baselinePath = $this->resultsDir . '/baseline.json';
        $baseline = $this->loadBaseline($baselinePath);
        if ($baseline !== null) {
            $baselineRates = $baseline['rubric_pass_rates'] ?? null;
            if (is_array($baselineRates)) {
                foreach ($rubricPassRates as $name => $r) {
                    $prevEntry = $baselineRates[$name] ?? null;
                    if (!is_array($prevEntry)) {
                        continue;
                    }
                    $prev = $prevEntry['rate'] ?? null;
                    if (is_float($prev) || is_int($prev)) {
                        $prevFloat = (float) $prev;
                        if (($prevFloat - $r['rate']) > 0.05) {
                            $failures[] = sprintf(
                                'rubric "%s" regressed %.1f%% (was %.1f%%, now %.1f%%)',
                                $name,
                                ($prevFloat - $r['rate']) * 100,
                                $prevFloat * 100,
                                $r['rate'] * 100,
                            );
                        }
                    }
                }
            }
        }

        $overallPassed = $failures === [];

        $timestamp = date('Ymd-His');
        $reportPath = $this->resultsDir . '/' . $timestamp . '.json';

        $report = [
            'schema_version'       => '1',
            'run_id'              => $timestamp,
            'git_sha'             => $this->ciGitSha(),
            'mode'                => $regressionTest ? 'regression-test' : ($strict ? 'strict' : 'normal'),
            'started_at'          => date('c', (int) $startTs),
            'elapsed_seconds'     => round($elapsed, 3),
            'case_count'          => count($cases),
            'overall_passed'      => $overallPassed,
            'failures'            => $failures,
            'rubric_pass_rates'   => $rubricPassRates,
            'category_pass_rates' => $this->summarizeCategories($byCategory),
            'cases'               => $perCase,
            'report_path'         => $reportPath,
        ];

        file_put_contents(
            $reportPath,
            (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
        file_put_contents(
            $this->resultsDir . '/latest.json',
            (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
        if ($regressionTest) {
            file_put_contents(
                $this->resultsDir . '/regression-test-' . $timestamp . '.json',
                (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            );
        }

        if ($overallPassed && !is_file($baselinePath) && !$regressionTest) {
            $baselineMinimal = [
                'run_id'            => $timestamp,
                'rubric_pass_rates' => array_map(
                    static fn (array $r): array => ['rate' => $r['rate'], 'threshold' => $r['threshold']],
                    $rubricPassRates,
                ),
            ];
            file_put_contents(
                $baselinePath,
                (string) json_encode($baselineMinimal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            );
            $report['baseline_written'] = $baselinePath;
        }

        return $report;
    }

    /**
     * @param array<int|string, mixed> $declared
     * @return list<string>
     */
    private function withGlobalRubrics(array $declared): array
    {
        $out = [];
        foreach ($declared as $rubricName) {
            if (is_string($rubricName)) {
                $out[] = $rubricName;
            }
        }

        if (isset($this->rubrics['no_recommendation']) && !in_array('no_recommendation', $out, true)) {
            $out[] = 'no_recommendation';
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     * @throws \RuntimeException on malformed JSONL.
     */
    private function loadCases(bool $skipRetrieval, bool $strict): array
    {
        $cases = [];
        $entries = scandir($this->casesDir);
        if ($entries === false) {
            throw new \RuntimeException('Cannot read cases dir: ' . $this->casesDir);
        }
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.jsonl')) {
                continue;
            }
            if (str_ends_with($entry, '.pre-dense.jsonl')) {
                continue;
            }
            $path = $this->casesDir . '/' . $entry;
            $fh = fopen($path, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('Cannot open ' . $path);
            }
            $lineNo = 0;
            while (($line = fgets($fh)) !== false) {
                $lineNo++;
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                $decoded = json_decode($trimmed, true);
                if (!is_array($decoded)) {
                    fclose($fh);
                    throw new \RuntimeException(sprintf('Malformed JSON at %s:%d', $entry, $lineNo));
                }
                /** @var array<string, mixed> $decoded */
                if ($skipRetrieval && ($decoded['category'] ?? null) === 'evidence_retrieval') {
                    continue;
                }
                $cases[] = $decoded;
            }
            fclose($fh);
        }
        if ($strict) {
            $this->assertStrictShape($cases);
        }
        return $cases;
    }

    /**
     * @param list<array<string, mixed>> $cases
     * @throws \RuntimeException
     */
    private function assertStrictShape(array $cases): void
    {
        foreach ($cases as $i => $c) {
            $id = is_string($c['id'] ?? null) ? $c['id'] : null;
            if ($id === null) {
                throw new \RuntimeException(sprintf('Case %d missing id', $i));
            }
            if (!is_string($c['category'] ?? null)) {
                throw new \RuntimeException(sprintf('Case %s missing category', $id));
            }
            $rubrics = $c['rubrics'] ?? null;
            if (!is_array($rubrics) || $rubrics === []) {
                throw new \RuntimeException(sprintf('Case %s missing rubrics', $id));
            }
            if (!is_array($c['expected'] ?? null)) {
                throw new \RuntimeException(sprintf('Case %s missing expected', $id));
            }
        }
    }

    /**
     * @param array<string, array{passed:int,total:int}> $byRubric
     * @return array<string, array{rate:float, threshold:float, passed_threshold:bool, passed:int, total:int}>
     */
    private function computePassRates(array $byRubric): array
    {
        $out = [];
        foreach ($byRubric as $name => $stats) {
            $rate = $stats['total'] > 0
                ? $stats['passed'] / $stats['total']
                : 1.0;
            $threshold = isset($this->rubrics[$name]) ? $this->rubrics[$name]->passThreshold() : 1.0;
            $out[$name] = [
                'rate'             => $rate,
                'threshold'        => $threshold,
                'passed_threshold' => $rate >= $threshold - 1e-9,
                'passed'           => $stats['passed'],
                'total'            => $stats['total'],
            ];
        }
        return $out;
    }

    /**
     * @param array<string, array{rate:float, threshold:float, passed_threshold:bool,
     *     passed:int, total:int}> $rubricPassRates
     * @return list<string>
     */
    private function computeFailures(array $rubricPassRates): array
    {
        $failures = [];
        foreach ($rubricPassRates as $name => $r) {
            if (!$r['passed_threshold']) {
                $failures[] = sprintf(
                    'rubric "%s" pass rate %.1f%% below threshold %.1f%%',
                    $name,
                    $r['rate'] * 100,
                    $r['threshold'] * 100,
                );
            }
        }
        return $failures;
    }

    /**
     * @param array<string, array{passed:int,total:int,fails:list<array<string,string>>}> $byCategory
     * @return array<string, array{passed:int,total:int,rate:float,fails:list<array<string,string>>}>
     */
    private function summarizeCategories(array $byCategory): array
    {
        $out = [];
        foreach ($byCategory as $cat => $stats) {
            $rate = $stats['total'] > 0 ? $stats['passed'] / $stats['total'] : 1.0;
            $out[$cat] = [
                'passed' => $stats['passed'],
                'total'  => $stats['total'],
                'rate'   => $rate,
                'fails'  => $stats['fails'],
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadBaseline(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function ciGitSha(): ?string
    {
        $headSha = getenv('GITHUB_HEAD_SHA');
        if (is_string($headSha) && $headSha !== '') {
            return $headSha;
        }
        $sha = getenv('GITHUB_SHA');
        if (is_string($sha) && $sha !== '') {
            return $sha;
        }
        return null;
    }
}
