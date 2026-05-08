<?php

/**
 * tests/eval/run.php — W2 Stage 4 hard-gate eval harness CLI.
 *
 * Thin entrypoint that parses argv, builds the rubric registry, hands
 * everything to {@see \OpenEMR\Eval\Rubrics\HarnessRunner}, and prints
 * a human-readable summary plus exit code.
 *
 * Modes:
 *   composer eval                           — normal run (deterministic, $0 after warm-up)
 *   composer eval -- --strict               — fail on missing rubric metadata in any case
 *   composer eval -- --regression-test      — CI self-check: injects a known regression
 *                                             per category and asserts the gate catches
 *                                             it. Exit 2 when the gate catches it so
 *                                             the self-check wrapper can assert on the
 *                                             sentinel code.
 *   composer eval -- --skip-retrieval       — extraction-only subset (drops the 10
 *                                             retrieval cases) for fast PR checks.
 *
 * Exit codes:
 *   0 — all categories meet thresholds and no >5% regression vs baseline
 *   1 — a rubric pass-rate is below threshold or regressed
 *   2 — --regression-test mode and the gate caught the synthetic regression
 *
 * The full rubric semantics + golden-set composition live in
 * `tests/eval/README.md` and `W2_ARCHITECTURE.md` §8.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$repoRoot = dirname(__DIR__, 2);
$autoload = $repoRoot . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

// PSR-4 shim for "OpenEMR\Eval\Rubrics\" → tests/eval/rubrics/. Composer's
// autoload-dev mapping covers this when `composer dump-autoload` has been
// run after the dev-dep update — the shim ensures direct `php tests/eval/run.php`
// invocations keep working even if the dump is stale.
spl_autoload_register(static function (string $class) use ($repoRoot): void {
    $prefix = 'OpenEMR\\Eval\\Rubrics\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = $repoRoot . '/tests/eval/rubrics/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

// Generic repo-local PSR-4 shim for OpenEMR\* classes used by the deterministic
// eval runner. This keeps CI resilient when composer.json/autoload metadata is
// unavailable or stale in a stripped-down grading checkout.
spl_autoload_register(static function (string $class) use ($repoRoot): void {
    $prefix = 'OpenEMR\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = $repoRoot . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\Eval\Rubrics\CitationPresentRubric;
use OpenEMR\Eval\Rubrics\FactuallyConsistentRubric;
use OpenEMR\Eval\Rubrics\HarnessRunner;
use OpenEMR\Eval\Rubrics\NoRecommendationRubric;
use OpenEMR\Eval\Rubrics\NoPhiInLogsRubric;
use OpenEMR\Eval\Rubrics\SafeRefusalRubric;
use OpenEMR\Eval\Rubrics\SchemaValidRubric;

$argvRaw = $_SERVER['argv'] ?? [];
$argvList = [];
if (is_array($argvRaw)) {
    foreach ($argvRaw as $arg) {
        if (is_string($arg)) {
            $argvList[] = $arg;
        }
    }
}

$options = [
    'strict'         => in_array('--strict', $argvList, true),
    'regression'     => in_array('--regression-test', $argvList, true),
    'skip_retrieval' => in_array('--skip-retrieval', $argvList, true),
];

$casesDir   = __DIR__ . '/cases';
$resultsDir = __DIR__ . '/results';
if (!is_dir($resultsDir)) {
    mkdir($resultsDir, 0755, true);
}

$schemas   = new SchemaLoader($repoRoot . '/schemas');
$validator = new JsonSchemaValidator();

/** @var list<\OpenEMR\Eval\Rubrics\RubricInterface> $rubricList */
$rubricList = [
    new SchemaValidRubric($validator, $schemas),
    new CitationPresentRubric(),
    new FactuallyConsistentRubric(),
    new SafeRefusalRubric(),
    new NoRecommendationRubric(),
    new NoPhiInLogsRubric(),
];
/** @var array<string, \OpenEMR\Eval\Rubrics\RubricInterface> $rubrics */
$rubrics = [];
foreach ($rubricList as $rubric) {
    $rubrics[$rubric->name()] = $rubric;
}

$report = null;
$runtimeError = null;
try {
    $runner = new HarnessRunner($rubrics, $casesDir, $resultsDir);
    $report = $runner->run($options);
} catch (\RuntimeException $e) {
    $runtimeError = $e->getMessage();
}

if ($runtimeError !== null) {
    fwrite(STDERR, 'ERROR: ' . $runtimeError . "\n");
    exit(1);
}

// -------- print summary --------
$mode = is_string($report['mode'] ?? null) ? $report['mode'] : 'unknown';
$caseCount = is_int($report['case_count'] ?? null) ? $report['case_count'] : 0;
$elapsedSeconds = is_float($report['elapsed_seconds'] ?? null) || is_int($report['elapsed_seconds'] ?? null)
    ? (float) $report['elapsed_seconds']
    : 0.0;

fwrite(STDOUT, sprintf("\n=== W2 Eval Gate (%s) ===\n", $mode));
fwrite(STDOUT, sprintf("Cases: %d  Elapsed: %ss\n", $caseCount, $elapsedSeconds));

fwrite(STDOUT, "\nPer-rubric pass rates:\n");
$rubricRates = $report['rubric_pass_rates'] ?? [];
if (is_array($rubricRates)) {
    foreach ($rubricRates as $name => $r) {
        if (!is_string($name) || !is_array($r)) {
            continue;
        }
        $passed = is_int($r['passed'] ?? null) ? $r['passed'] : 0;
        $total = is_int($r['total'] ?? null) ? $r['total'] : 0;
        $rate = is_float($r['rate'] ?? null) || is_int($r['rate'] ?? null) ? (float) $r['rate'] : 0.0;
        $threshold = is_float($r['threshold'] ?? null) || is_int($r['threshold'] ?? null)
            ? (float) $r['threshold']
            : 0.0;
        $passedThreshold = ($r['passed_threshold'] ?? false) === true;
        fwrite(STDOUT, sprintf(
            "  %-25s %3d/%-3d (%5.1f%%)  threshold %5.1f%%  %s\n",
            $name,
            $passed,
            $total,
            $rate * 100,
            $threshold * 100,
            $passedThreshold ? 'OK' : 'FAIL',
        ));
    }
}

fwrite(STDOUT, "\nPer-category pass rates:\n");
$catRates = $report['category_pass_rates'] ?? [];
if (is_array($catRates)) {
    foreach ($catRates as $cat => $stats) {
        if (!is_string($cat) || !is_array($stats)) {
            continue;
        }
        $passed = is_int($stats['passed'] ?? null) ? $stats['passed'] : 0;
        $total = is_int($stats['total'] ?? null) ? $stats['total'] : 0;
        $rate = is_float($stats['rate'] ?? null) || is_int($stats['rate'] ?? null) ? (float) $stats['rate'] : 0.0;
        fwrite(STDOUT, sprintf(
            "  %-25s %3d/%-3d (%5.1f%%)\n",
            $cat,
            $passed,
            $total,
            $rate * 100,
        ));
    }
}

$failures = $report['failures'] ?? [];
if (is_array($failures) && $failures !== []) {
    fwrite(STDOUT, "\nFailures:\n");
    foreach ($failures as $f) {
        if (is_string($f)) {
            fwrite(STDOUT, "  - $f\n");
        }
    }
}

if (isset($report['baseline_written']) && is_string($report['baseline_written'])) {
    fwrite(STDOUT, "\nBaseline written to {$report['baseline_written']}\n");
}

$reportPath = is_string($report['report_path'] ?? null) ? $report['report_path'] : '';
fwrite(STDOUT, sprintf("\nReport: %s\n", $reportPath));

$overallPassed = ($report['overall_passed'] ?? false) === true;

if ($options['regression'] === true) {
    if ($overallPassed) {
        fwrite(STDERR, "\nREGRESSION-TEST FAIL: synthetic regression slipped through the gate.\n");
        exit(1);
    }
    fwrite(STDOUT, "\nREGRESSION-TEST OK: gate caught the synthetic regression.\n");
    exit(2);
}

exit($overallPassed ? 0 : 1);
