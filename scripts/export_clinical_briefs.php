<?php

declare(strict_types=1);

if (empty($_GET['site'])) {
    $_GET['site'] = getenv('COPILOT_SITE') ?: 'default';
}

require_once __DIR__ . '/../interface/globals.php';

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use OpenEMR\ClinicalCoPilot\Cache\BriefingCache;
use OpenEMR\ClinicalCoPilot\Controller\CoPilotRestController;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;

/**
 * @return list<array{pid:int,pubpid:string,name:string}>
 */
function fetchPatients(): array
{
    /** @var list<array<string,mixed>> $rows */
    $rows = QueryUtils::fetchRecords(
        "SELECT pid, pubpid, fname, lname FROM patient_data WHERE pid > 0 ORDER BY pid"
    );

    $patients = [];
    foreach ($rows as $row) {
        $pid = isset($row['pid']) ? (int) $row['pid'] : 0;
        if ($pid <= 0) {
            continue;
        }
        $fname = is_string($row['fname'] ?? null) ? trim($row['fname']) : '';
        $lname = is_string($row['lname'] ?? null) ? trim($row['lname']) : '';
        $patients[] = [
            'pid' => $pid,
            'pubpid' => is_string($row['pubpid'] ?? null) ? $row['pubpid'] : '',
            'name' => trim($fname . ' ' . $lname),
        ];
    }

    return $patients;
}

/**
 * @param list<array<string,mixed>> $results
 */
function writeReports(array $results, string $outputDir): array
{
    if (!is_dir($outputDir)) {
        mkdir($outputDir, 0775, true);
    }

    $ts = gmdate('Ymd\THis\Z');
    $jsonPath = rtrim($outputDir, '/') . "/clinical_briefs_{$ts}.json";
    $mdPath = rtrim($outputDir, '/') . "/clinical_briefs_{$ts}.md";

    $summary = [
        'generated_at_utc' => gmdate('c'),
        'total' => count($results),
        'success' => count(array_filter($results, static fn ($r): bool => (bool) ($r['success'] ?? false))),
        'failed' => count(array_filter($results, static fn ($r): bool => !(bool) ($r['success'] ?? false))),
        'total_input_tokens' => array_sum(array_map(static fn ($r): int => (int) ($r['trace']['input_tokens'] ?? 0), $results)),
        'total_output_tokens' => array_sum(array_map(static fn ($r): int => (int) ($r['trace']['output_tokens'] ?? 0), $results)),
    ];

    file_put_contents($jsonPath, json_encode(['summary' => $summary, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $lines = [];
    $lines[] = '# Clinical Brief Export';
    $lines[] = '';
    $lines[] = '- Generated: ' . $summary['generated_at_utc'];
    $lines[] = '- Total patients: ' . $summary['total'];
    $lines[] = '- Success: ' . $summary['success'];
    $lines[] = '- Failed: ' . $summary['failed'];
    $lines[] = '- Total input tokens: ' . $summary['total_input_tokens'];
    $lines[] = '- Total output tokens: ' . $summary['total_output_tokens'];
    $lines[] = '';

    foreach ($results as $row) {
        $pid = (int) ($row['pid'] ?? 0);
        $pubpid = (string) ($row['pubpid'] ?? '');
        $name = (string) ($row['name'] ?? '');
        $status = (string) ($row['verification_status'] ?? '');
        $usedFallback = ((bool) ($row['used_fallback'] ?? false)) ? 'yes' : 'no';
        $model = (string) ($row['trace']['model_id'] ?? '');
        $inTok = (int) ($row['trace']['input_tokens'] ?? 0);
        $outTok = (int) ($row['trace']['output_tokens'] ?? 0);
        $confidence = $row['confidence_signal']['label'] ?? '';

        $lines[] = "## pid {$pid} ({$pubpid}) - {$name}";
        $lines[] = '';
        $lines[] = '- success: ' . (((bool) ($row['success'] ?? false)) ? 'yes' : 'no');
        $lines[] = '- verification_status: ' . $status;
        $lines[] = '- used_fallback: ' . $usedFallback;
        $lines[] = '- confidence: ' . (is_string($confidence) ? $confidence : '');
        $lines[] = '- model_id: ' . $model;
        $lines[] = '- input_tokens: ' . $inTok;
        $lines[] = '- output_tokens: ' . $outTok;
        if (isset($row['error']) && is_string($row['error']) && $row['error'] !== '') {
            $lines[] = '- error: ' . $row['error'];
            $lines[] = '';
            continue;
        }
        $lines[] = '';
        $lines[] = '```text';
        $lines[] = (string) ($row['briefing'] ?? '');
        $lines[] = '```';
        $lines[] = '';
    }

    file_put_contents($mdPath, implode(PHP_EOL, $lines) . PHP_EOL);
    return [$jsonPath, $mdPath];
}

$clock = new class implements ClockInterface {
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
};

$logger = new Logger('clinical_copilot_export');
$logger->pushHandler(new StreamHandler('php://stderr', Logger::WARNING));

$llmBaseUrl = (string) getenv('COPILOT_LLM_BASE_URL');
$llmModel   = (string) (getenv('COPILOT_MODEL') ?: '');
$apiKey     = (string) (getenv('OPENROUTER_API_KEY') ?: '');
$signingKey = (string) (getenv('COPILOT_SESSION_KEY') ?: '');
$outputDir  = (string) (getenv('COPILOT_EXPORT_OUTPUT_DIR') ?: (__DIR__ . '/../output/evals'));
$userId     = (int) (getenv('COPILOT_EXPORT_USER_ID') ?: 1);

if ($signingKey === '') {
    fwrite(STDERR, "COPILOT_SESSION_KEY is required.\n");
    exit(1);
}

// Track 7 #1 Phase 2.1: deterministic chart-context token budget allocator.
$tokenBudgetAllocator = new TokenBudgetAllocator(
    tokenCounter: new TokenCounter(),
    config: TokenBudgetConfig::fromEnvironment(),
    clock: $clock,
    logger: $logger,
);

$service = new CoPilotService(
    sessionManager:    new CoPilotSessionManager($clock, $logger, $signingKey),
    evidenceAssembler: new EvidenceAssembler($clock, $logger),
    verificationLayer: new VerificationLayer($logger),
    llmClient:         new OpenRouterClient($apiKey, $logger, $llmModel, $llmBaseUrl),
    validator:         new PostGenerationValidator($logger),
    logger:            $logger,
    observability:     LangfuseObservabilityFactory::createFromEnvironment($logger),
    tokenBudgetAllocator: $tokenBudgetAllocator,
    cache:             new BriefingCache($logger),
);

$patients = fetchPatients();
$results = [];

foreach ($patients as $patient) {
    $pid = $patient['pid'];
    try {
        $session = $service->issueSession($userId, $pid);
        $briefing = $service->getBriefing($session->token, $userId, $pid);
        $payload = $briefing->toArray();
        $results[] = [
            'pid' => $pid,
            'pubpid' => $patient['pubpid'],
            'name' => $patient['name'],
            'success' => true,
            'verification_status' => (string) ($payload['verification_status'] ?? ''),
            'used_fallback' => (bool) ($payload['used_fallback'] ?? false),
            'confidence_signal' => $payload['confidence_signal'] ?? [],
            'trace' => $payload['trace_metadata'] ?? [],
            'briefing' => (string) ($payload['briefing'] ?? ''),
            'prompt_version' => (string) ($payload['prompt_version'] ?? ''),
            'generated_at_utc' => (string) ($payload['generated_at_utc'] ?? ''),
        ];
    } catch (VerificationBlockedException $e) {
        $results[] = [
            'pid' => $pid,
            'pubpid' => $patient['pubpid'],
            'name' => $patient['name'],
            'success' => false,
            'verification_status' => $e->status->value,
            'used_fallback' => false,
            'trace' => [],
            'briefing' => '',
            'error' => 'Verification blocked: ' . $e->status->value,
        ];
    } catch (CoPilotException $e) {
        $results[] = [
            'pid' => $pid,
            'pubpid' => $patient['pubpid'],
            'name' => $patient['name'],
            'success' => false,
            'verification_status' => '',
            'used_fallback' => false,
            'trace' => [],
            'briefing' => '',
            'error' => 'Provider error: ' . $e->getMessage(),
        ];
    } catch (\Throwable $e) {
        $results[] = [
            'pid' => $pid,
            'pubpid' => $patient['pubpid'],
            'name' => $patient['name'],
            'success' => false,
            'verification_status' => '',
            'used_fallback' => false,
            'trace' => [],
            'briefing' => '',
            'error' => 'Internal error: ' . $e->getMessage(),
        ];
    }
}

[$jsonPath, $mdPath] = writeReports($results, $outputDir);

echo 'Clinical brief export complete.' . PHP_EOL;
echo 'JSON: ' . $jsonPath . PHP_EOL;
echo 'MD:   ' . $mdPath . PHP_EOL;
