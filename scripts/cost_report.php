<?php

/**
 * cost_report.php — generates the per-step + per-encounter cost numbers
 * cited in `docs/W2_COST_LATENCY_REPORT.md`.
 *
 * The script is deliberately self-contained: it does NOT require the
 * OpenEMR bootstrap or a database connection. The published Anthropic
 * pricing constants are the source of truth (mirrored from
 * src/ClinicalCoPilot/Llm/AnthropicClient.php:41-42), and the per-step
 * token estimates are the ones the architecture doc commits to in §12.
 *
 * If a MySQL connection is configurable via env, the script ALSO reads
 * actual per-extraction `cost_usd` rows from `copilot_extracted_facts`
 * and reports the measured-so-far sprint spend. Otherwise that block is
 * marked "no DB available — see Langfuse dashboard" so the report stays
 * honest about what is measured vs. estimated.
 *
 * Usage:
 *   php scripts/cost_report.php             # human-readable summary
 *   php scripts/cost_report.php --json      # machine-readable for CI
 *
 * Env (all optional — script must run with NONE set):
 *   COPILOT_DB_HOST, COPILOT_DB_USER, COPILOT_DB_PASS, COPILOT_DB_NAME
 *
 * Idempotent: read-only; no state mutated. Safe to invoke as often as
 * needed during the report-build cycle.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Pricing constants — published Anthropic rates (USD per 1M tokens).
// Sonnet rates mirror src/ClinicalCoPilot/Llm/AnthropicClient.php:41-42.
// Haiku rates from public Anthropic pricing page (Haiku 4.5).
// ---------------------------------------------------------------------------

const SONNET_INPUT_PER_MTOK  = 3.0;
const SONNET_OUTPUT_PER_MTOK = 15.0;
const HAIKU_INPUT_PER_MTOK   = 1.0;
const HAIKU_OUTPUT_PER_MTOK  = 5.0;

// ---------------------------------------------------------------------------
// Per-step token estimates from W2_ARCHITECTURE.md §12 ("Cost and latency
// targets" table). These are the numbers the architecture doc commits to;
// any change here must be reflected there in the same PR.
// ---------------------------------------------------------------------------

/** @var array<string, array{model: string, input: int, output: int, cache_eligible: bool}> */
$steps = [
    'extraction_lab_pdf' => [
        'model'          => 'sonnet',
        'input'          => 5000,
        'output'         => 500,
        'cache_eligible' => true,   // D14 cache key (pdf_hash, prompt_version, doc_type)
    ],
    'retrieval_bm25' => [
        'model'          => 'none', // Pure-PHP BM25 — no LLM call (D5)
        'input'          => 0,
        'output'         => 0,
        'cache_eligible' => false,
    ],
    'retrieval_haiku_rerank' => [
        'model'          => 'haiku',
        'input'          => 10000, // top-50 chunks batched into one prompt (§6)
        'output'         => 200,
        'cache_eligible' => false,
    ],
    'final_synthesis' => [
        'model'          => 'sonnet',
        'input'          => 3000,
        'output'         => 500,
        'cache_eligible' => false, // Briefing changes per encounter
    ],
];

/**
 * @param array{model: string, input: int, output: int, cache_eligible: bool} $step
 */
function step_cost(array $step): float
{
    if ($step['model'] === 'none') {
        return 0.0;
    }
    [$inRate, $outRate] = match ($step['model']) {
        'sonnet' => [SONNET_INPUT_PER_MTOK, SONNET_OUTPUT_PER_MTOK],
        'haiku'  => [HAIKU_INPUT_PER_MTOK, HAIKU_OUTPUT_PER_MTOK],
        default  => throw new \RuntimeException('Unknown model: ' . $step['model']),
    };
    return ($step['input'] * $inRate + $step['output'] * $outRate) / 1_000_000.0;
}

// ---------------------------------------------------------------------------
// Build the per-step cost table (the heart of the report).
// ---------------------------------------------------------------------------

$rows = [];
foreach ($steps as $name => $step) {
    $cost = step_cost($step);
    $rows[$name] = [
        'model'      => $step['model'],
        'input_tok'  => $step['input'],
        'output_tok' => $step['output'],
        'cost_miss'  => $cost,
        'cost_hit'   => $step['cache_eligible'] ? 0.0 : $cost,
    ];
}

// Per-encounter totals (D16 caps at 3 LLM calls: 1 extract + 1 rerank + 1 synth).
// Note: BM25 step has zero cost so including/excluding it is moot.
$miss_total = $rows['extraction_lab_pdf']['cost_miss']
    + $rows['retrieval_bm25']['cost_miss']
    + $rows['retrieval_haiku_rerank']['cost_miss']
    + $rows['final_synthesis']['cost_miss'];

$hit_total = $rows['extraction_lab_pdf']['cost_hit']
    + $rows['retrieval_bm25']['cost_hit']
    + $rows['retrieval_haiku_rerank']['cost_hit']
    + $rows['final_synthesis']['cost_hit'];

// Cache-hit-on-extraction-only (D14): rerank + synth still pay.
$encounter_cache_hit_extraction = $rows['retrieval_haiku_rerank']['cost_miss']
    + $rows['final_synthesis']['cost_miss'];

// With prompt caching on system prompt (~70% of input savings on synth) and
// Batch API (50% off) — both are documented in arch §12 as future targets.
// We compute the optimistic floor for the report's projection block.
$synth_with_prompt_cache = ($rows['final_synthesis']['input_tok'] * 0.30 * SONNET_INPUT_PER_MTOK
    + $rows['final_synthesis']['output_tok'] * SONNET_OUTPUT_PER_MTOK) / 1_000_000.0;
$encounter_optimised = $rows['retrieval_haiku_rerank']['cost_miss'] + $synth_with_prompt_cache;

// ---------------------------------------------------------------------------
// Optional: read measured per-extraction costs from copilot_extracted_facts.
// Wrapped in try/catch — script must NEVER fail just because no DB is wired.
// ---------------------------------------------------------------------------

$measured = ['available' => false, 'rows' => 0, 'sum_cost_usd' => 0.0, 'avg_cost_usd' => 0.0];
$dbHost = getenv('COPILOT_DB_HOST');
if ($dbHost !== false && $dbHost !== '') {
    try {
        $dsn  = sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            $dbHost,
            getenv('COPILOT_DB_NAME') ?: 'openemr'
        );
        $pdo  = new \PDO(
            $dsn,
            (string) (getenv('COPILOT_DB_USER') ?: 'root'),
            (string) (getenv('COPILOT_DB_PASS') ?: ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 3]
        );
        $row  = $pdo->query(
            'SELECT COUNT(*) AS n, COALESCE(SUM(cost_usd), 0) AS s, COALESCE(AVG(cost_usd), 0) AS a '
            . 'FROM copilot_extracted_facts WHERE cost_usd > 0'
        )?->fetch(\PDO::FETCH_ASSOC) ?: ['n' => 0, 's' => 0, 'a' => 0];
        $measured = [
            'available'    => true,
            'rows'         => (int) $row['n'],
            'sum_cost_usd' => (float) $row['s'],
            'avg_cost_usd' => (float) $row['a'],
        ];
    } catch (\Throwable $e) {
        // Silent fallback — DB block in the report becomes "see Langfuse".
    }
}

// ---------------------------------------------------------------------------
// Output: --json for machine-readable, default for human-readable summary.
// ---------------------------------------------------------------------------

$out = [
    'generated_at' => gmdate('c'),
    'pricing'      => [
        'sonnet_input_per_mtok'  => SONNET_INPUT_PER_MTOK,
        'sonnet_output_per_mtok' => SONNET_OUTPUT_PER_MTOK,
        'haiku_input_per_mtok'   => HAIKU_INPUT_PER_MTOK,
        'haiku_output_per_mtok'  => HAIKU_OUTPUT_PER_MTOK,
    ],
    'per_step'     => $rows,
    'per_encounter' => [
        'cold_cache_miss_usd'        => round($miss_total, 6),
        'cache_hit_extraction_usd'   => round($encounter_cache_hit_extraction, 6),
        'all_cache_hit_usd'          => round($hit_total, 6),
        'optimised_caching_batch'    => round($encounter_optimised, 6),
    ],
    'measured_extraction' => $measured,
];

if (in_array('--json', $argv ?? [], true)) {
    echo json_encode($out, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

printf("W2 Clinical Co-Pilot — cost report (generated %s)\n\n", $out['generated_at']);
printf("Pricing source: src/ClinicalCoPilot/Llm/AnthropicClient.php:41-42 (Sonnet)\n");
printf("                Anthropic public pricing (Haiku 4.5)\n\n");

printf("PER-STEP COST TABLE\n");
printf("  %-26s %-7s %8s %8s %14s %14s\n", 'step', 'model', 'in_tok', 'out_tok', 'miss_usd', 'hit_usd');
foreach ($rows as $name => $r) {
    printf("  %-26s %-7s %8d %8d %14.6f %14.6f\n",
        $name,
        $r['model'],
        $r['input_tok'],
        $r['output_tok'],
        $r['cost_miss'],
        $r['cost_hit']
    );
}

printf("\nPER-ENCOUNTER TOTALS\n");
printf("  cold (cache miss on every step):       \$%.6f  // 1 lab + BM25 + rerank + synth (D16 cap)\n", $miss_total);
printf("  cache hit on extraction (D14):         \$%.6f  // rerank + synth still pay\n", $encounter_cache_hit_extraction);
printf("  optimised (prompt cache + Batch API):  \$%.6f  // arch §12 floor target\n", $encounter_optimised);

printf("\nMEASURED EXTRACTION SPEND (copilot_extracted_facts.cost_usd)\n");
if ($measured['available']) {
    printf("  rows in cache: %d\n", $measured['rows']);
    printf("  sum cost_usd:  \$%.6f\n", $measured['sum_cost_usd']);
    printf("  avg cost_usd:  \$%.6f\n", $measured['avg_cost_usd']);
} else {
    printf("  no DB connection (set COPILOT_DB_HOST to enable) — see Langfuse dashboard\n");
}

printf("\nDone.\n");
exit(0);
