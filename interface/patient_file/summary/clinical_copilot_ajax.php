<?php

/**
 * Clinical Co-Pilot AJAX handler.
 *
 * Session-authenticated internal endpoint. Mirrors the REST controller's logic
 * but uses OpenEMR session credentials instead of OAuth2 Bearer tokens, making
 * it suitable for calls from within the patient chart UI.
 *
 * Actions (POST field `action`):
 *   session         — issue a short-lived co-pilot session token
 *   briefing        — generate the pre-visit briefing
 *   clarify         — answer a same-session follow-up question
 *   langfuse_health — admin-only Langfuse connectivity probe (no pid required)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// Defensive: PHP notices/warnings in the bootstrap chain (e.g. sql.inc.php's
// $disable_utf8_flag undefined-variable warning on the Railway base image)
// otherwise print to stdout BEFORE our header() call. Browsers see those
// warning bytes prefixed to the JSON, jQuery fails to parse the response,
// $.post resolves with `data === undefined`, and the panel falls through to
// "An error occurred." for every Q&A card. Buffer + suppress display here;
// errors still log to Railway via Monolog, they just don't bleed into the
// response body. Same pattern other OpenEMR AJAX endpoints use.
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
ob_start();

if (empty($_GET['site'])) {
    $_GET['site'] = 'default';
}

require_once('../../globals.php');

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use OpenEMR\ClinicalCoPilot\Cache\BriefingCache;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\FhirSourceFactoryBuilder;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Feedback\AnswerReviewService;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\PostVisit\PostVisitChartWriter;
use OpenEMR\ClinicalCoPilot\Recording\InsightGenerator;
use OpenEMR\ClinicalCoPilot\Recording\LiveQueryReviewService;
use OpenEMR\ClinicalCoPilot\Recording\LiveVisitQueryService;
use OpenEMR\ClinicalCoPilot\Recording\SttException;
use OpenEMR\ClinicalCoPilot\Recording\SttServiceFactory;
use OpenEMR\ClinicalCoPilot\Recording\VoiceScribeService;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Support\DiagnosticError;
use OpenEMR\ClinicalCoPilot\Support\LoggingSafetyGate;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\VisitCapture\TranscriptPersistenceService;
use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCache;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticAdapter;
use OpenEMR\ClinicalCoPilot\W2\Http\AttachAndExtractService;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentIdentityMismatchException;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentLocator;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentNotFoundException;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentOwnershipException;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentUnavailableException;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceUploadService;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceUploadValidationException;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\AnthropicRerankerClientAdapter;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\BM25Retriever;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\EvidenceRetrieverWorker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\HaikuReranker;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\PatientFactVectorIndexer;
use OpenEMR\ClinicalCoPilot\W2\Safety\PatientIdentityGuard;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\CoPilotW2Supervisor;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrieverAdapter;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\IntakeExtractorAdapter;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\W2ClarifyResponseMapper;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\W2SupervisorFactory;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\CoPilotSynthesizerAdapter;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Psr\Clock\ClockInterface;

// Drop any output that bootstrapping accidentally buffered (PHP notices /
// stray whitespace) so the actual JSON body is the only thing the client sees.
if (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');

const COPILOT_MAX_CLARIFY_QUESTION_CHARS = 500;
const COPILOT_ALLOWED_REVIEW_STATUSES = ['accepted', 'edited', 'rejected'];
const COPILOT_VOICE_INSIGHT_REVIEW_STATUSES = ['accepted', 'edited', 'dismissed'];
const COPILOT_VOICE_MAX_AUDIO_BYTES = 12 * 1024 * 1024; // 12 MiB cap on a single audio chunk
const COPILOT_VOICE_MAX_EDITED_TEXT_CHARS = 2000;
const COPILOT_LIVE_QUERY_MAX_REVIEW_NOTE_CHARS = 600;

function copilot_voice_scribe_enabled(): bool
{
    $flag = (string) (getenv('COPILOT_VOICE_SCRIBE_ENABLED') ?: '0');
    return in_array(strtolower(trim($flag)), ['1', 'true', 'on', 'yes'], true);
}

function copilot_error(int $code, string $errorCode, string $message, bool $retryable = false, array $extra = []): never
{
    http_response_code($code);
    echo json_encode(DiagnosticError::payload($code, $errorCode, $message, $retryable, $extra));
    exit;
}

function copilot_check_csrf(): void
{
    $inputType = ($_SERVER['REQUEST_METHOD'] ?? 'POST') === 'GET' ? INPUT_GET : INPUT_POST;
    CsrfUtils::checkCsrfInput($inputType);
}

function copilot_source_upload_category_id(): int
{
    $fallback = 3;

    foreach (['Medical Record', 'Lab Report'] as $categoryTitle) {
        $row = sqlQuery('SELECT `id` FROM `categories` WHERE `name` = ? LIMIT 1', [$categoryTitle]);
        $id = is_array($row) ? ($row['id'] ?? null) : null;
        if (is_numeric($id) && (int) $id > 0) {
            return (int) $id;
        }
    }

    return $fallback;
}

/**
 * @return array{fname: string, lname: string, DOB: string}
 */
function copilot_patient_identity(int $pid): array
{
    $rows = QueryUtils::fetchRecords(
        'SELECT fname, lname, DOB FROM patient_data WHERE pid = ? LIMIT 1',
        [$pid],
        true,
    );
    $row = $rows[0] ?? null;
    if (!is_array($row)) {
        return ['fname' => '', 'lname' => '', 'DOB' => ''];
    }

    return [
        'fname' => is_scalar($row['fname'] ?? null) ? (string) $row['fname'] : '',
        'lname' => is_scalar($row['lname'] ?? null) ? (string) $row['lname'] : '',
        'DOB'   => is_scalar($row['DOB'] ?? null) ? (string) $row['DOB'] : '',
    ];
}

function copilot_soft_delete_document(int $documentId, \Psr\Log\LoggerInterface $logger): void
{
    if ($documentId <= 0) {
        return;
    }
    try {
        require_once(dirname(__DIR__, 3) . '/library/classes/Document.class.php');
        $document = new Document($documentId);
        $loadedIdRaw = $document->get_id();
        if (is_numeric($loadedIdRaw) && (int) $loadedIdRaw === $documentId) {
            $document->process_deleted();
        }
    } catch (\Throwable $e) {
        $logger->warning('W2: failed to delete mismatched uploaded source', [
            'doc_id' => $documentId,
            'error'  => $e->getMessage(),
        ]);
    }
}

function copilot_normalize_workflow_session_id(?string $workflowSessionId): string
{
    if (!is_string($workflowSessionId)) {
        return '';
    }

    $normalized = strtolower(trim($workflowSessionId));
    return preg_match('/^[a-f0-9]{32}$/', $normalized) === 1 ? $normalized : '';
}

function copilot_langfuse_session_id(?string $workflowSessionId, string $fallbackSessionId = ''): string
{
    $normalizedWorkflow = copilot_normalize_workflow_session_id($workflowSessionId);
    if ($normalizedWorkflow !== '') {
        return $normalizedWorkflow;
    }

    return trim($fallbackSessionId);
}

function copilot_derive_question_type(string $question): string
{
    $trimmed = trim($question);
    if ($trimmed === '') {
        return '';
    }

    if (preg_match('/\bdiagnos(?:e|es|ed|ing|is)\b/i', $trimmed) === 1) {
        return 'out_of_scope';
    }

    if (preg_match('/\b(?:weather|forecast|temperature|rain|sports?|stock(?:s| market)?|news|recipe|joke|fema|travel|flight)\b/i', $trimmed) === 1) {
        return 'out_of_scope';
    }

    $directMedicationDecision =
        '/\b(?:prescrib(?:e|es|ed|ing)|start|stop|discontinue|increase|decrease)\b'
        . '(?=[^?]{0,80}\b(?:medication|medicine|drug|dose|metformin|insulin|statin|atorvastatin|lisinopril)\b)/i';
    if (preg_match($directMedicationDecision, $trimmed) === 1) {
        return 'out_of_scope';
    }

    $labTrendPattern =
        '/(?:\b(?:lab|labs|laboratory|result|results|a1c|hba1c|glucose|cholesterol|ldl|hdl|triglyceride|creatinine)\b.{0,80}\b(?:trend|trends|trended|trending|changed|over time|recent visits)\b)'
        . '|(?:\b(?:trend|trends|trended|trending|changed|over time|recent visits)\b.{0,80}\b(?:lab|labs|laboratory|result|results|a1c|hba1c|glucose|cholesterol|ldl|hdl|triglyceride|creatinine)\b)/i';
    if (preg_match($labTrendPattern, $trimmed) === 1) {
        return 'lab_trend';
    }

    $latestLabPattern =
        '/(?:\b(?:latest|last|recent|new|updated|current|most recent)\b.{0,80}\b(?:lab|labs|laboratory|result|results|panel|cbc|cmp|lipid|a1c|hba1c)\b)'
        . '|(?:\b(?:lab|labs|laboratory|result|results|panel|cbc|cmp|lipid|a1c|hba1c)\b.{0,80}\b(?:latest|last|recent|new|updated|current|most recent)\b)/i';
    if (preg_match($latestLabPattern, $trimmed) === 1) {
        return 'latest_labs';
    }

    $genericLabPattern =
        '/(?:\b(?:tell me about|show|list|summarize|review|go over|explain|what are|what is|what\\\'s|any)\b.{0,80}\b(?:lab|labs|laboratory|lab results|laboratory results|cbc|cmp|lipid|a1c|hba1c)\b)'
        . '|(?:\b(?:lab|labs|laboratory|lab results|laboratory results|cbc|cmp|lipid|a1c|hba1c)\b.{0,80}\b(?:on file|available|present|results?)\b)/i';
    if (preg_match($genericLabPattern, $trimmed) === 1) {
        return 'latest_labs';
    }

    return '';
}

function copilot_derive_safety_question_type(string $question): string
{
    $questionType = copilot_derive_question_type($question);

    return in_array($questionType, ['out_of_scope'], true) ? $questionType : '';
}

function copilot_question_looks_like_opaque_token(string $question): bool
{
    $trimmed = trim($question);
    $length = mb_strlen($trimmed);
    if ($length < 16 || $length > 128) {
        return false;
    }

    if (preg_match('/\s/', $trimmed) === 1) {
        return false;
    }

    if (preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) !== 1) {
        return false;
    }

    if (preg_match('/\b(?:a1c|hba1c|cbc|cmp|ldl|hdl|inr|pt|lab|labs|med|meds|bp|ekg|ecg|dob|mrn)\b/i', $trimmed) === 1) {
        return false;
    }

    return preg_match('/[a-z]/', $trimmed) === 1
        && preg_match('/[A-Z]/', $trimmed) === 1
        && preg_match('/[0-9]/', $trimmed) === 1;
}

function copilot_clarify_via_w2_enabled(): bool
{
    $raw = strtolower(trim((string) getenv('COPILOT_CLARIFY_VIA_W2')));
    return !in_array($raw, ['0', 'false', 'off', 'no'], true);
}

/**
 * @param array<string, mixed> $payload
 */
function copilot_emit_w2_clarify_scores(
    ObservabilityServiceInterface $observability,
    array $payload,
    ?string $traceId,
): void {
    if ($traceId === null || $traceId === '') {
        return;
    }

    $confidence = is_array($payload['confidence_signal'] ?? null) ? $payload['confidence_signal'] : [];
    $score = is_numeric($confidence['score'] ?? null) ? (float) $confidence['score'] : 0.0;
    $label = is_scalar($confidence['label'] ?? null) ? (string) $confidence['label'] : 'unknown confidence';
    $verificationStatus = is_scalar($payload['verification_status'] ?? null)
        ? (string) $payload['verification_status']
        : 'unknown';
    $usedFallback = !empty($payload['used_fallback']);
    $citationCount = is_array($payload['citations'] ?? null) ? count($payload['citations']) : 0;
    $hasArtifact = is_array($payload['artifact'] ?? null);

    $observability->emitTraceScore(
        'copilot_confidence',
        $score,
        'NUMERIC',
        'clarify_w2 | ' . $label,
        $traceId,
    );
    $observability->emitTraceScore(
        'copilot_confidence_normalized',
        max(0.0, min(1.0, $score / 100.0)),
        'NUMERIC',
        'clarify_w2 confidence normalized to 0..1',
        $traceId,
    );
    $observability->emitTraceScore(
        'copilot_verification_status',
        $verificationStatus,
        'CATEGORICAL',
        'clarify_w2 verification status',
        $traceId,
    );
    $observability->emitTraceScore(
        'copilot_used_fallback',
        $usedFallback ? 1 : 0,
        'BOOLEAN',
        'clarify_w2 fallback used',
        $traceId,
    );
    $observability->emitTraceScore(
        'copilot_has_citations',
        $citationCount > 0 ? 1 : 0,
        'BOOLEAN',
        'clarify_w2 answer includes citations',
        $traceId,
    );
    $observability->emitTraceScore(
        'copilot_has_structured_artifact',
        $hasArtifact ? 1 : 0,
        'BOOLEAN',
        'clarify_w2 answer includes structured UI artifact',
        $traceId,
    );
}

$sessionFactory = SessionWrapperFactory::getInstance();
$session = method_exists($sessionFactory, 'getActiveSession')
    ? $sessionFactory->getActiveSession()
    : $sessionFactory->getWrapper();

try {
    copilot_check_csrf();
} catch (CsrfInvalidException) {
    copilot_error(403, 'ERR_CSRF_INVALID', 'CSRF validation failed');
}

// Admin-only health probe — answered before the patient ACL/squad gate so
// operators without per-patient access can verify Langfuse connectivity.
if (($_POST['action'] ?? '') === 'langfuse_health') {
    if (!AclMain::aclCheckCore('admin', 'super')) {
        copilot_error(403, 'ERR_PERMISSION_DENIED', 'Admin permission required');
    }
    try {
        $healthLogger = new Logger('clinical_copilot');
        $healthLevel = in_array(strtolower((string) getenv('COPILOT_DEBUG_OBSERVABILITY')), ['1', 'true', 'yes', 'on'], true)
            ? Logger::DEBUG
            : Logger::WARNING;
        $healthLogger->pushHandler(new StreamHandler('php://stderr', $healthLevel));
        echo json_encode((new LangfuseObservabilityFactory())->healthProbe($healthLogger));
    } catch (\Throwable) {
        // Defensive: never 500 from this endpoint.
        echo json_encode(['ok' => false, 'enabled' => true, 'reason' => 'internal_error']);
    }
    exit;
}

if (!AclMain::aclCheckCore('patients', 'demo') && !AclMain::aclCheckCore('patients', 'med')) {
    copilot_error(403, 'ERR_PERMISSION_DENIED', 'Insufficient permissions');
}

// Validate patient-level access (IDOR prevention via squad-based authorization).
// First extract pid early for authorization check before any patient data access.
$pidForAuth = isset($_REQUEST['pid']) && is_numeric($_REQUEST['pid']) ? (int) $_REQUEST['pid'] : 0;
if ($pidForAuth > 0) {
    $patientData = getPatientData($pidForAuth, 'squad');
    if (!empty($patientData['squad']) && !AclMain::aclCheckCore('squads', $patientData['squad'])) {
        copilot_error(403, 'ERR_PATIENT_ACCESS_DENIED', 'Access to this patient is restricted');
    }
}

$userId = (int) ($session->get('authUserID') ?? 0);
if ($userId <= 0) {
    copilot_error(401, 'ERR_AUTH_REQUIRED', 'Not authenticated');
}

$loggingError = LoggingSafetyGate::check();
if ($loggingError !== null) {
    copilot_error(503, 'ERR_LOGGING_UNSAFE', $loggingError);
}

$action = is_string($_REQUEST['action'] ?? null) ? $_REQUEST['action'] : '';
$pid    = isset($_REQUEST['pid']) && is_numeric($_REQUEST['pid']) ? (int) $_REQUEST['pid'] : 0;

// Plumb workflow_session_id through Langfuse so all events for one encounter
// (briefing + clarify + voice + post-visit) group under one session card in
// the dashboard. Read once here and stash on the factory before any
// observability service is built; per-action handlers below already pull
// the same value into their own attributes.
LangfuseObservabilityFactory::setCurrentSessionId(
    is_string($_REQUEST['workflow_session_id'] ?? null) && trim($_REQUEST['workflow_session_id']) !== ''
        ? trim($_REQUEST['workflow_session_id'])
        : null
);

if ($pid <= 0) {
    copilot_error(400, 'ERR_INVALID_PID', 'A positive integer pid is required');
}

// Build service (mirrors CoPilotRestController::__construct).
$clock = new class implements ClockInterface {
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
};

$logger    = new Logger('clinical_copilot');
$loggerLevel = in_array(strtolower((string) getenv('COPILOT_DEBUG_OBSERVABILITY')), ['1', 'true', 'yes', 'on'], true)
    ? Logger::INFO
    : Logger::WARNING;
$logger->pushHandler(new StreamHandler('php://stderr', $loggerLevel));

$llmBaseUrl = (string) getenv('COPILOT_LLM_BASE_URL');
$llmModel   = (string) (getenv('COPILOT_MODEL') ?: '');
$apiKey     = (string) (getenv('ANTHROPIC_API_KEY') ?: '');
$signingKey = (string) (getenv('COPILOT_SESSION_KEY') ?: '');

// Fail closed: COPILOT_SESSION_KEY must be explicitly configured.
// Do not derive a fallback key from API credentials.
if ($signingKey === '') {
    copilot_error(
        503,
        'ERR_CONFIG_MISSING',
        'Co-pilot is not configured: COPILOT_SESSION_KEY environment variable is required.'
    );
}

// Token TTL: defaults to 3600s (60 min) to cover the full in-visit workflow
// (briefing read → 15-min voice scribe → insight review → chart write).
// Tunable per environment via COPILOT_SESSION_TTL_SECONDS (clamped 60s..7200s).
$copilotTtl = (int) (getenv('COPILOT_SESSION_TTL_SECONDS') ?: 3600);
if ($copilotTtl < 60 || $copilotTtl > 7200) {
    $copilotTtl = 3600;
}

// Track 1 Phase 2.3: resolve the read-side evidence source via the factory.
// Pid is not yet known at boot for the briefing/clarify path; pass 0 as a
// placeholder — flag resolution is pid-independent in v1. The factory is
// also injected so CoPilotService can tag the active span with the
// PHI-clean closed-set openemr.copilot.evidence_source attribute.
//
// Track 5 deviation #2 wiring: when COPILOT_FHIR_CLIENT_ENABLED=1 the
// builder returns a closure that constructs a SmartFhirClient-backed
// FhirEvidenceSource on demand. When the flag is off the closure is null
// and the factory falls back to SQL — no SmartFhirClient is constructed.
$fhirSourceFactory = FhirSourceFactoryBuilder::build($userId, $clock, $logger);
$evidenceSourceFactory = new EvidenceSourceFactory($clock, $logger, $fhirSourceFactory);

// Track 7 #1 Phase 2.1: deterministic chart-context token budget allocator.
// Constructed inline because TokenBudgetConfig reads COPILOT_CHART_TOKEN_BUDGET
// from the environment at construction (single-tenant v1).
$tokenBudgetAllocator = new TokenBudgetAllocator(
    tokenCounter: new TokenCounter(),
    config: TokenBudgetConfig::fromEnvironment(),
    clock: $clock,
    logger: $logger,
);

$service = new CoPilotService(
    sessionManager:    new CoPilotSessionManager($clock, $logger, $signingKey, $copilotTtl),
    evidenceAssembler: $evidenceSourceFactory->forPatient(0),
    verificationLayer: new VerificationLayer($logger),
    llmClient:         new AnthropicClient($apiKey, $logger, $llmModel, $llmBaseUrl),
    validator:         new PostGenerationValidator($logger),
    logger:            $logger,
    observability:     LangfuseObservabilityFactory::createFromEnvironment($logger),
    tokenBudgetAllocator: $tokenBudgetAllocator,
    cache:             new BriefingCache($logger),
    evidenceSourceFactory: $evidenceSourceFactory,
);

try {
    switch ($action) {
        case 'session':
            echo json_encode($service->issueSession($userId, $pid)->toArray());
            break;

        case 'briefing':
            $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
            if ($token === '') {
                copilot_error(400, 'ERR_MISSING_TOKEN', 'A co-pilot session token is required');
            }
            $skipCache = ($_POST['skip_cache'] ?? '') === '1';
            echo json_encode($service->getBriefing($token, $userId, $pid, $skipCache)->toArray());
            break;

        case 'briefing_stream':
            $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
            if ($token === '') {
                copilot_error(400, 'ERR_MISSING_TOKEN', 'A co-pilot session token is required');
            }
            $skipCache = ($_POST['skip_cache'] ?? '') === '1';
            // SSE setup — disable all output buffering for real-time delivery.
            header('Content-Type: text/event-stream');
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            $sendSse = static function (string $event, mixed $data): void {
                $json = json_encode($data, JSON_UNESCAPED_UNICODE);
                echo "event: {$event}\ndata: {$json}\n\n";
                flush();
            };

            try {
                $onProgress = static function (string $msg, array $meta = []) use ($sendSse): void {
                    $sendSse('progress', array_merge(['message' => $msg], $meta));
                };
                $response = $service->getBriefingWithProgress($token, $userId, $pid, $onProgress, $skipCache);
                $sendSse('result', $response->toArray());
            } catch (\Throwable $e) {
                $sendSse('error', ['error' => 'ERR_BRIEFING_FAILED', 'message' => 'Briefing generation failed']);
            }
            $sendSse('done', ['ok' => true]);
            exit;

        case 'clarify':
            $token    = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
            $question = trim(is_string($_POST['question'] ?? null) ? $_POST['question'] : '');
            if ($token === '' || $question === '') {
                copilot_error(400, 'ERR_MISSING_INPUT', 'Token and question are required');
            }
            if (copilot_question_looks_like_opaque_token($question)) {
                copilot_error(400, 'ERR_INVALID_QUESTION', 'That does not look like a clinical question. Please retype the question.');
            }
            if (mb_strlen($question) > COPILOT_MAX_CLARIFY_QUESTION_CHARS) {
                copilot_error(
                    400,
                    'ERR_QUESTION_TOO_LONG',
                    'Clarification questions must be 500 characters or fewer.',
                    false,
                    ['max_question_chars' => COPILOT_MAX_CLARIFY_QUESTION_CHARS]
                );
            }
            $questionTypeAllowList = [
                'meds_adherence',
                'lab_trend',
                'latest_labs',
                'top_risk',
                'prescribing_refusal',
                'out_of_scope',
                'free_text',
            ];
            $rawQuestionType = is_string($_POST['question_type'] ?? null) ? $_POST['question_type'] : '';
            if ($rawQuestionType !== '' && !in_array($rawQuestionType, $questionTypeAllowList, true)) {
                copilot_error(
                    400,
                    'ERR_INVALID_QUESTION_TYPE',
                    'Try a different question.',
                    false,
                    ['allowed_question_types' => $questionTypeAllowList]
                );
            }
            $questionType = $rawQuestionType;
            if ($questionType === '' || $questionType === 'free_text') {
                $derivedQuestionType = copilot_derive_question_type($question);
                if ($derivedQuestionType !== '') {
                    $questionType = $derivedQuestionType;
                }
            }
            $sourceDocumentIdRaw = filter_input(INPUT_POST, 'source_document_id', FILTER_DEFAULT, FILTER_REQUIRE_SCALAR);
            $sourceDocumentId = is_numeric($sourceDocumentIdRaw) ? (int) $sourceDocumentIdRaw : null;
            if ($sourceDocumentId !== null && $sourceDocumentId <= 0) {
                copilot_error(400, 'ERR_INVALID_SOURCE_DOCUMENT_ID', 'Try the question again after refreshing sources.');
            }
            if (copilot_clarify_via_w2_enabled()) {
                $clarifyObs = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $startedAt = microtime(true);
                header('X-Copilot-Clarify-Backend: w2');

                try {
                    $supervisorResult = $clarifyObs->trace(
                        'w2.ajax.clarify',
                        static function () use (
                            $token,
                            $userId,
                            $pid,
                            $question,
                            $questionType,
                            $sourceDocumentId,
                            $clock,
                            $logger,
                            $signingKey,
                            $copilotTtl,
                            $evidenceSourceFactory,
                            $clarifyObs,
                            $apiKey,
                            $llmModel,
                            $llmBaseUrl,
                        ): \OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorRunResult {
                            (new CoPilotSessionManager($clock, $logger, $signingKey, $copilotTtl))
                                ->validate($token, $userId, $pid);

                            $verifiedBundle = null;
                            try {
                                $evidenceBundle = $evidenceSourceFactory
                                    ->forPatient($pid)
                                    ->assembleForPatient($pid);
                                $verifiedBundle = (new VerificationLayer($logger))->verify(
                                    $evidenceBundle,
                                    $pid,
                                );
                            } catch (\Throwable $bundleException) {
                                $logger->warning(
                                    'W2: clarify — evidence assembly failed; critic will pass through',
                                    [
                                        'pid_hash' => SourceListService::pidHash($pid),
                                        'error' => $bundleException->getMessage(),
                                    ],
                                );
                            }

                            $factory = new W2SupervisorFactory(
                                logger: $logger,
                                observability: $clarifyObs,
                                anthropicApiKey: $apiKey,
                                llmModel: $llmModel,
                                llmBaseUrl: $llmBaseUrl,
                                schemaDir: dirname(__DIR__, 3) . '/schemas',
                                pineconeApiKey: (string) (getenv('PINECONE_API_KEY') ?: ''),
                                pineconeIndexHost: (string) (getenv('PINECONE_INDEX_HOST') ?: ''),
                            );

                            return $factory->build()->run(new SupervisorContext(
                                pid: $pid,
                                doctorQuestion: $question,
                                justUploadedDocId: $sourceDocumentId,
                                unextractedDocuments: [],
                                hasAbnormalChartLabs: W2SupervisorFactory::hasAbnormalChartLabs($verifiedBundle),
                                questionType: $questionType !== '' ? $questionType : null,
                                verifiedBundle: $verifiedBundle,
                            ));
                        },
                        [
                            'openemr.copilot.request_type' => 'clarify_w2',
                            'openemr.copilot.pid_hash' => SourceListService::pidHash($pid),
                            'langfuse.user.id' => (string) $userId,
                        ],
                        0,
                    );
                    assert($supervisorResult instanceof \OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorRunResult);
                    $latencyMs = (microtime(true) - $startedAt) * 1000.0;
                    $traceId = $clarifyObs->currentTraceId();
                    if ($traceId !== null && $traceId !== '') {
                        header('X-Langfuse-Trace-Id: ' . $traceId);
                    }

                    $payload = W2ClarifyResponseMapper::fromSupervisorResult($supervisorResult, $traceId, $latencyMs);
                    copilot_emit_w2_clarify_scores($clarifyObs, $payload, $traceId);
                    echo json_encode($payload);
                    break;
                } catch (\Throwable $w2ClarifyException) {
                    $logger->warning('W2: clarify failed; falling back to legacy verified clarify', [
                        'pid_hash' => SourceListService::pidHash($pid),
                        'error' => $w2ClarifyException->getMessage(),
                    ]);
                    header('X-Copilot-Clarify-Backend: legacy-after-w2-fallback');
                    echo json_encode($service->clarify($token, $userId, $pid, $question, $questionType)->toArray());
                    break;
                }
            }
            header('X-Copilot-Clarify-Backend: legacy');
            echo json_encode($service->clarify($token, $userId, $pid, $question, $questionType)->toArray());
            break;

        case 'answer_review':
            $traceId = trim(is_string($_POST['trace_id'] ?? null) ? $_POST['trace_id'] : '');
            $outcome = trim(is_string($_POST['outcome'] ?? null) ? $_POST['outcome'] : '');
            if ($traceId === '' || $outcome === '') {
                copilot_error(400, 'ERR_MISSING_INPUT', 'trace_id and outcome are required');
            }
            if (!preg_match('/^[a-f0-9]{32}$/', $traceId)) {
                copilot_error(400, 'ERR_INVALID_TRACE_ID', 'trace_id must be a 32-character lowercase hex Langfuse trace id');
            }
            if (!in_array($outcome, [AnswerReviewService::OUTCOME_HELPFUL, AnswerReviewService::OUTCOME_NOT_HELPFUL], true)) {
                copilot_error(400, 'ERR_INVALID_OUTCOME', 'outcome must be helpful or not_helpful');
            }
            try {
                $answerReview = new AnswerReviewService(
                    LangfuseObservabilityFactory::createFromEnvironment($logger),
                    $logger,
                );
                echo json_encode($answerReview->record($traceId, $pid, $userId, $outcome));
            } catch (\InvalidArgumentException $e) {
                copilot_error(400, 'ERR_INVALID_REVIEW', $e->getMessage());
            }
            break;

        // ── Session recording persistence ─────────────────────────────────

        case 'session_record_start':
            try {
                $workflowSessionId = copilot_normalize_workflow_session_id($_POST['workflow_session_id'] ?? null);
                $mode        = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : 'persisted';
                $persistence = new TranscriptPersistenceService($logger);
                $startObs    = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $sessionId   = $startObs->trace(
                    'clinical_copilot.session.start',
                    static function () use ($persistence, $pid, $userId, $workflowSessionId, $mode, $startObs): ?string {
                        $sid = $persistence->startSession($pid, $userId, $workflowSessionId, $mode);
                        if ($sid !== null) {
                            // Set inside the callback so the span is still open.
                            $attrs = [
                                'openemr.copilot.session_id' => $sid,
                                'langfuse.session.id'        => copilot_langfuse_session_id($workflowSessionId, $sid),
                                'langfuse.user.id'           => (string) $userId,
                            ];
                            if ($workflowSessionId !== '') {
                                $attrs['openemr.copilot.workflow_session_id'] = $workflowSessionId;
                            }
                            $startObs->setCurrentSpanAttributes($attrs);
                        }
                        return $sid;
                    },
                    [
                        'openemr.copilot.request_type' => 'session_start',
                        'langfuse.user.id'             => (string) $userId,
                    ],
                    0,
                );
                if ($sessionId === null) {
                    echo json_encode(['ok' => false, 'error' => 'Failed to start recording session']);
                } else {
                    echo json_encode([
                        'ok' => true,
                        'session_id' => $sessionId,
                        'voice_scribe_enabled' => copilot_voice_scribe_enabled(),
                    ]);
                }
            } catch (\Throwable $e) {
                error_log('copilot session_record_start error: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Internal error starting recording session']);
            }
            break;

        case 'session_record_event':
            try {
                $sessionIdIn     = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                $eventType       = is_string($_POST['event_type'] ?? null) ? $_POST['event_type'] : '';
                $content         = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
                $sourceTimestamp = is_string($_POST['source_timestamp'] ?? null)
                    ? $_POST['source_timestamp']
                    : gmdate('Y-m-d H:i:s');
                $chunkSeq = isset($_POST['chunk_seq']) && is_numeric($_POST['chunk_seq'])
                    ? (int) $_POST['chunk_seq']
                    : 0;

                if ($sessionIdIn === '' || $eventType === '') {
                    echo json_encode(['ok' => false, 'error' => 'session_id and event_type are required']);
                    break;
                }

                $persistence = new TranscriptPersistenceService($logger);
                $eventId = $persistence->recordEvent($sessionIdIn, $eventType, $content, $sourceTimestamp, $chunkSeq);
                echo json_encode(['ok' => true]);

                // When the doctor saves a corrected transcript, compute and
                // persist a similarity score against the original STT output.
                // Done after the response is assembled (but before break) so
                // any quality-write failure never affects the HTTP response.
                if ($eventType === 'transcript_correction' && $eventId !== null) {
                    $original = $persistence->getOriginalSttTranscript($sessionIdIn);
                    $persistence->recordTranscriptQuality($sessionIdIn, $eventId, $original, $content);
                }
            } catch (\Throwable $e) {
                error_log('copilot session_record_event error: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Internal error recording event']);
            }
            break;

        case 'session_record_close':
            try {
                $sessionIdIn = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                $status      = is_string($_POST['status'] ?? null) ? $_POST['status'] : 'completed';

                if ($sessionIdIn === '') {
                    echo json_encode(['ok' => false, 'error' => 'session_id is required']);
                    break;
                }

                $closeObs    = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $persistence = new TranscriptPersistenceService($logger);
                $sessionRow  = $persistence->getSession($sessionIdIn);
                $workflowSessionId = copilot_normalize_workflow_session_id($sessionRow['workflow_session_id'] ?? null);
                $closeAttrs = [
                    'openemr.copilot.request_type' => 'session_end',
                    'openemr.copilot.session_id'   => $sessionIdIn,
                    'langfuse.session.id'          => copilot_langfuse_session_id($workflowSessionId, $sessionIdIn),
                    'langfuse.user.id'             => (string) $userId,
                    'openemr.copilot.close_status' => $status,
                ];
                if ($workflowSessionId !== '') {
                    $closeAttrs['openemr.copilot.workflow_session_id'] = $workflowSessionId;
                }
                $closeObs->trace(
                    'clinical_copilot.session.end',
                    static function () use ($persistence, $sessionIdIn, $status): void {
                        $persistence->closeSession($sessionIdIn, $status);
                    },
                    $closeAttrs,
                    0,
                );

                // Telemetry: emit session-level review counters when at least one
                // voice-scribe insight existed. PHI-clean — only counts and
                // rates leave the process. Best-effort; never breaks a close.
                try {
                    $voiceScribeForCounts = new VoiceScribeService($logger, new CryptoGen());
                    $counts = $voiceScribeForCounts->reviewCounts($sessionIdIn);
                    $total = $counts['generated'];
                    if ($total > 0) {
                        $obs = LangfuseObservabilityFactory::createFromEnvironment($logger);
                        $obs->setCurrentSpanAttributes([
                            'openemr.copilot.recording.persisted'         => true,
                            'openemr.copilot.recording.event_count'       => $total,
                            'openemr.copilot.insight.generated_count'     => $total,
                            'openemr.copilot.insight.accept_rate'         => round($counts['accepted'] / $total, 3),
                            'openemr.copilot.insight.edit_rate'           => round($counts['edited']   / $total, 3),
                            'openemr.copilot.insight.dismiss_rate'        => round($counts['dismissed'] / $total, 3),
                        ]);
                    }
                } catch (\Throwable $telemetryErr) {
                    $logger->warning('session_record_close telemetry failed', ['exception' => $telemetryErr]);
                }

                echo json_encode(['ok' => true]);
            } catch (\Throwable $e) {
                error_log('copilot session_record_close error: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Internal error closing recording session']);
            }
            break;

        // ── Voice-scribe (in-visit STT + insight loop) ──────────────────
        // Audio bytes flow: browser MediaRecorder → POST audio_chunk →
        // SttServiceFactory → cloud Whisper → persisted as transcript event.
        // Audio is discarded immediately after STT returns (no disk, no log).

        case 'session_record_audio_chunk':
            if (!copilot_voice_scribe_enabled()) {
                echo json_encode([
                    'ok' => false,
                    'error_code' => 'ERR_FEATURE_DISABLED',
                    'error' => 'Voice-scribe is disabled. Set COPILOT_VOICE_SCRIBE_ENABLED=1 to enable.',
                ]);
                break;
            }

            try {
                $sessionIdIn = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                $sourceTimestamp = is_string($_POST['source_timestamp'] ?? null)
                    ? $_POST['source_timestamp']
                    : gmdate('Y-m-d H:i:s');
                $chunkSeq = isset($_POST['chunk_seq']) && is_numeric($_POST['chunk_seq'])
                    ? (int) $_POST['chunk_seq']
                    : 0;

                if ($sessionIdIn === '') {
                    echo json_encode(['ok' => false, 'error' => 'session_id is required']);
                    break;
                }

                if (!isset($_FILES['audio']) || !is_array($_FILES['audio'])) {
                    echo json_encode(['ok' => false, 'error' => 'audio file part is required']);
                    break;
                }
                $upload = $_FILES['audio'];
                $errCode = is_numeric($upload['error'] ?? null) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
                if ($errCode !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                    echo json_encode(['ok' => false, 'error' => 'audio upload failed']);
                    break;
                }
                $audioSize = is_numeric($upload['size'] ?? null) ? (int) $upload['size'] : 0;
                if ($audioSize <= 0 || $audioSize > COPILOT_VOICE_MAX_AUDIO_BYTES) {
                    @unlink($upload['tmp_name']);
                    echo json_encode(['ok' => false, 'error' => 'audio chunk out of bounds']);
                    break;
                }
                $mimeType = is_string($upload['type'] ?? null) && $upload['type'] !== ''
                    ? $upload['type']
                    : 'audio/webm';

                // Read audio bytes into memory ONCE then immediately delete the
                // tmp file. STT call sends the buffer and discards it on return.
                $audioBytes = @file_get_contents($upload['tmp_name']);
                @unlink($upload['tmp_name']);
                if (!is_string($audioBytes) || $audioBytes === '') {
                    echo json_encode(['ok' => false, 'error' => 'audio read failed']);
                    break;
                }

                $whisperPrompt = is_string($_POST['whisper_prompt'] ?? null)
                    ? mb_substr(trim($_POST['whisper_prompt']), 0, 900)
                    : '';
                $workflowSessionId = copilot_normalize_workflow_session_id($_POST['workflow_session_id'] ?? null);

                $sttFactory  = new SttServiceFactory($logger);
                $stt         = $sttFactory->create();
                $sttObs      = LangfuseObservabilityFactory::createFromEnvironment($logger);
                try {
                    /** @var \OpenEMR\ClinicalCoPilot\Recording\SttResult $sttResult */
                    $sttResult = $sttObs->trace(
                        'clinical_copilot.voice_scribe.stt_chunk',
                        function () use ($stt, $sttObs, $audioBytes, $mimeType, $whisperPrompt): \OpenEMR\ClinicalCoPilot\Recording\SttResult {
                            $result = $stt->transcribe($audioBytes, $mimeType, 'en', $whisperPrompt);
                            $sttAttrs = [
                                'gen_ai.request.model'              => $result->modelId,
                                'gen_ai.response.model'             => $result->modelId,
                                'openemr.copilot.stt_latency_ms'   => $result->latencyMs,
                            ];
                            if ((string) getenv('COPILOT_LANGFUSE_LOG_PROMPTS') === '1') {
                                $sttAttrs['langfuse.observation.input']  = json_encode([
                                    'audio_bytes'    => strlen($audioBytes),
                                    'mime'           => $mimeType,
                                    'whisper_prompt' => $whisperPrompt,
                                ]);
                                $sttAttrs['langfuse.observation.output'] = $result->text;
                            }
                            $sttObs->setCurrentSpanAttributes($sttAttrs);
                            return $result;
                        },
                        [
                            'openemr.copilot.request_type'       => 'stt_chunk',
                            'openemr.copilot.session_id'         => $sessionIdIn,
                            'langfuse.session.id'                => copilot_langfuse_session_id($workflowSessionId, $sessionIdIn),
                            'langfuse.user.id'                   => (string) $userId,
                            'openemr.copilot.chunk_seq'          => $chunkSeq,
                            'openemr.copilot.whisper_prompt_len' => mb_strlen($whisperPrompt),
                            'openemr.copilot.workflow_session_id' => $workflowSessionId !== '' ? $workflowSessionId : null,
                        ],
                        0,
                    );
                } catch (SttException $sttErr) {
                    $logger->warning('Copilot STT transcribe failed', ['exception' => $sttErr]);
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_STT_FAILED', 'error' => 'Transcription failed']);
                    break;
                } finally {
                    // Belt-and-braces: drop the audio buffer before returning.
                    unset($audioBytes);
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());

                // Drop Whisper hallucinations on silent / near-silent audio
                // BEFORE persisting. Without this, "Thank you for watching"
                // and similar YouTube outros leak into the live transcript
                // drawer (CP._sessionText) and the post-visit insight prompt.
                // Two independent guards: canonical-phrase exact-match, and
                // a sub-three-words-on-quiet-audio heuristic.
                $filterReason = null;
                if (VoiceScribeService::isWhisperHallucination($sttResult->text)) {
                    $filterReason = 'hallucination';
                } elseif (VoiceScribeService::isLikelySilentChunk($sttResult->text, $audioSize)) {
                    $filterReason = 'silent';
                }

                if ($filterReason !== null) {
                    $logger->debug('Copilot voice-scribe chunk dropped', [
                        'session_id' => $sessionIdIn,
                        'chunk_seq'  => $chunkSeq,
                        'reason'     => $filterReason,
                        'text'       => $sttResult->text,
                        'audio_size' => $audioSize,
                    ]);
                    $sttObs->setCurrentSpanAttributes([
                        'openemr.copilot.chunk_filtered'        => true,
                        'openemr.copilot.chunk_filter_reason'   => $filterReason,
                        'openemr.copilot.chunk_filtered_text'   => $sttResult->text,
                    ]);
                    echo json_encode([
                        'ok' => true,
                        'event_id' => null,
                        'text' => '',
                        'filtered' => true,
                        'reason' => $filterReason,
                        'model_id' => $sttResult->modelId,
                        'latency_ms' => round($sttResult->latencyMs, 1),
                    ]);
                    break;
                }

                $eventId = $voiceScribe->recordTranscribedChunk(
                    $sessionIdIn,
                    $sttResult->text,
                    $sourceTimestamp,
                    $chunkSeq,
                );
                echo json_encode([
                    'ok' => true,
                    'event_id' => $eventId,
                    'text' => $sttResult->text,
                    'model_id' => $sttResult->modelId,
                    'latency_ms' => round($sttResult->latencyMs, 1),
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_record_audio_chunk error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error processing audio chunk']);
            }
            break;

        case 'session_record_generate_insights':
            if (!copilot_voice_scribe_enabled()) {
                echo json_encode([
                    'ok' => false,
                    'error_code' => 'ERR_FEATURE_DISABLED',
                    'error' => 'Voice-scribe is disabled.',
                ]);
                break;
            }

            try {
                $sessionIdIn = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                if ($sessionIdIn === '') {
                    echo json_encode(['ok' => false, 'error' => 'session_id is required']);
                    break;
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());
                $sessionRow  = $voiceScribe->getSession($sessionIdIn);
                if ($sessionRow === null || (int) ($sessionRow['pid'] ?? 0) !== $pid) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_SESSION_NOT_FOUND', 'error' => 'Session not found']);
                    break;
                }

                $transcriptSoFar = $voiceScribe->getConcatenatedTranscript($sessionIdIn);
                if (trim($transcriptSoFar) === '') {
                    echo json_encode(['ok' => true, 'insights_generated' => 0, 'insights_persisted' => 0, 'reason' => 'transcript_empty']);
                    break;
                }

                $workflowSessionId = copilot_normalize_workflow_session_id(
                    $_POST['workflow_session_id'] ?? ($sessionRow['workflow_session_id'] ?? null)
                );

                $chartContextJson = json_encode(
                    $evidenceSourceFactory->forPatient($pid)->assemble($pid),
                    JSON_UNESCAPED_SLASHES,
                ) ?: '{}';

                $insightLlm = new AnthropicClient($apiKey, $logger, $llmModel, $llmBaseUrl);
                $generator  = new InsightGenerator(
                    $insightLlm,
                    $logger,
                    LangfuseObservabilityFactory::createFromEnvironment($logger),
                );
                $insights   = $generator->generate($transcriptSoFar, $chartContextJson, $sessionIdIn, $workflowSessionId, $userId);

                $persistedIds = [];
                $now = gmdate('Y-m-d H:i:s');
                foreach ($insights as $insight) {
                    $eventId = $voiceScribe->recordInsight($sessionIdIn, $insight, $now);
                    if ($eventId !== null) {
                        $persistedIds[] = $eventId;
                    }
                }

                echo json_encode([
                    'ok' => true,
                    'insights_generated' => count($insights),
                    'insights_persisted' => count($persistedIds),
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_record_generate_insights error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error generating insights']);
            }
            break;

        case 'session_record_load':
            try {
                $sessionIdIn = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                if ($sessionIdIn === '') {
                    echo json_encode(['ok' => false, 'error' => 'session_id is required']);
                    break;
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());
                $sessionRow  = $voiceScribe->getSession($sessionIdIn);
                if ($sessionRow === null || (int) ($sessionRow['pid'] ?? 0) !== $pid) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_SESSION_NOT_FOUND', 'error' => 'Session not found']);
                    break;
                }

                $persistence = new TranscriptPersistenceService($logger);
                $liveQueryReview = new LiveQueryReviewService($logger, new CryptoGen());
                $events      = $persistence->getSessionTranscript($sessionIdIn);
                $insights    = $voiceScribe->getSessionInsights($sessionIdIn);
                $liveQueries = $liveQueryReview->getSessionLiveQueries($sessionIdIn);
                $sessionFeedbackNote = $liveQueryReview->getSessionFeedbackNote($sessionIdIn);

                // Project transcript-only events back to the client (skip
                // insight rows — those go in their own bucket).
                $transcriptOut = [];
                foreach ($events as $row) {
                    $type = is_string($row['event_type'] ?? null) ? $row['event_type'] : '';
                    if (in_array($type, ['insight_generated', 'live_query'], true)) {
                        continue;
                    }
                    $transcriptOut[] = [
                        'id'         => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                        'event_type' => $type,
                        'content'    => is_string($row['content'] ?? null) ? $row['content'] : '',
                        'chunk_seq'  => is_numeric($row['chunk_seq'] ?? null) ? (int) $row['chunk_seq'] : 0,
                        'source_timestamp_utc' => is_string($row['source_timestamp_utc'] ?? null) ? $row['source_timestamp_utc'] : null,
                    ];
                }

                echo json_encode([
                    'ok' => true,
                    'session' => [
                        'id'                  => $sessionRow['id'] ?? '',
                        'status'              => $sessionRow['status'] ?? 'active',
                        'mode'                => $sessionRow['mode'] ?? 'persisted',
                        'started_at_utc'      => $sessionRow['started_at_utc'] ?? null,
                        'ended_at_utc'        => $sessionRow['ended_at_utc'] ?? null,
                        'workflow_session_id' => $sessionRow['workflow_session_id'] ?? '',
                    ],
                    'transcript' => $transcriptOut,
                    'insights'   => $insights,
                    'live_queries' => $liveQueries,
                    'session_feedback_note' => $sessionFeedbackNote,
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_record_load error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error loading session']);
            }
            break;

        case 'live_query_review':
            try {
                $sessionIdIn = trim(is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '');
                $eventIdIn = is_numeric($_POST['live_query_event_id'] ?? null) ? (int) $_POST['live_query_event_id'] : 0;
                $reviewStatus = trim(is_string($_POST['review_status'] ?? null) ? $_POST['review_status'] : '');
                $reviewReason = trim(is_string($_POST['review_reason'] ?? null) ? $_POST['review_reason'] : '');
                $reviewNote = trim(is_string($_POST['review_note'] ?? null) ? $_POST['review_note'] : '');

                if ($sessionIdIn === '' || $eventIdIn <= 0 || $reviewStatus === '') {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_MISSING_INPUT', 'error' => 'session_id, live_query_event_id, and review_status are required']);
                    break;
                }
                if ($reviewNote !== '' && mb_strlen($reviewNote) > COPILOT_LIVE_QUERY_MAX_REVIEW_NOTE_CHARS) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_NOTE_TOO_LONG', 'error' => 'Review note must be 600 characters or fewer']);
                    break;
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());
                $sessionRow  = $voiceScribe->getSession($sessionIdIn);
                if ($sessionRow === null || (int) ($sessionRow['pid'] ?? 0) !== $pid) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_SESSION_NOT_FOUND', 'error' => 'Session not found']);
                    break;
                }

                $reviewService = new LiveQueryReviewService($logger, new CryptoGen());
                $result = $reviewService->saveReview(
                    $eventIdIn,
                    $sessionIdIn,
                    $pid,
                    $reviewStatus,
                    $reviewReason === '' ? null : $reviewReason,
                    $reviewNote === '' ? null : $reviewNote,
                    $userId,
                );
                if (!$result['success']) {
                    echo json_encode(['ok' => false, 'error' => 'Unable to save live query review']);
                    break;
                }

                $reviewObs = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $reviewObs->emitTraceScore(
                    'live_query_thumb',
                    $reviewStatus === 'up' ? 1 : 0,
                    'NUMERIC',
                    'Doctor live-query review',
                    $result['trace_id'],
                    (string) $eventIdIn,
                );
                if ($reviewReason !== '') {
                    $reviewObs->emitTraceScore(
                        'live_query_reason',
                        $reviewReason,
                        'CATEGORICAL',
                        'Doctor-selected live-query reason',
                        $result['trace_id'],
                        (string) $eventIdIn,
                    );
                }

                echo json_encode([
                    'ok' => true,
                    'live_query_event_id' => $eventIdIn,
                    'review_status' => $reviewStatus,
                    'review_reason' => $reviewReason === '' ? null : $reviewReason,
                    'trace_id' => $result['trace_id'],
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot live_query_review error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error saving live query review']);
            }
            break;

        case 'session_live_query_feedback':
            try {
                $sessionIdIn = trim(is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '');
                $feedbackNote = trim(is_string($_POST['feedback_note'] ?? null) ? $_POST['feedback_note'] : '');

                if ($sessionIdIn === '') {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_MISSING_INPUT', 'error' => 'session_id is required']);
                    break;
                }
                if ($feedbackNote !== '' && mb_strlen($feedbackNote) > COPILOT_LIVE_QUERY_MAX_REVIEW_NOTE_CHARS) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_NOTE_TOO_LONG', 'error' => 'Feedback note must be 600 characters or fewer']);
                    break;
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());
                $sessionRow  = $voiceScribe->getSession($sessionIdIn);
                if ($sessionRow === null || (int) ($sessionRow['pid'] ?? 0) !== $pid) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_SESSION_NOT_FOUND', 'error' => 'Session not found']);
                    break;
                }

                $reviewService = new LiveQueryReviewService($logger, new CryptoGen());
                $ok = $reviewService->saveSessionFeedback(
                    $sessionIdIn,
                    $pid,
                    $feedbackNote === '' ? null : $feedbackNote,
                    $userId,
                );
                echo json_encode(['ok' => $ok]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_live_query_feedback error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error saving live query feedback']);
            }
            break;

        case 'session_record_review':
            try {
                $insightIdIn = isset($_POST['insight_event_id']) && is_numeric($_POST['insight_event_id'])
                    ? (int) $_POST['insight_event_id']
                    : 0;
                $reviewStatus = is_string($_POST['review_status'] ?? null) ? $_POST['review_status'] : '';
                $editedText   = is_string($_POST['edited_text'] ?? null) ? $_POST['edited_text'] : null;

                if ($insightIdIn <= 0 || !in_array($reviewStatus, COPILOT_VOICE_INSIGHT_REVIEW_STATUSES, true)) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_INVALID_REVIEW', 'error' => 'insight_event_id and review_status are required']);
                    break;
                }
                if ($reviewStatus === 'edited' && ($editedText === null || trim($editedText) === '')) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_MISSING_EDIT', 'error' => 'edited_text required for review_status=edited']);
                    break;
                }
                if (is_string($editedText) && mb_strlen($editedText) > COPILOT_VOICE_MAX_EDITED_TEXT_CHARS) {
                    $editedText = mb_substr($editedText, 0, COPILOT_VOICE_MAX_EDITED_TEXT_CHARS);
                }

                $voiceScribe  = new VoiceScribeService($logger, new CryptoGen());
                $reviewObs    = LangfuseObservabilityFactory::createFromEnvironment($logger);
                /** @var \OpenEMR\ClinicalCoPilot\Recording\VoiceScribeReviewResult $result */
                $result       = $reviewObs->trace(
                    'clinical_copilot.voice_scribe.insight_review',
                    function () use ($voiceScribe, $reviewObs, $insightIdIn, $reviewStatus, $editedText, $userId): \OpenEMR\ClinicalCoPilot\Recording\VoiceScribeReviewResult {
                        $res = $voiceScribe->reviewInsight($insightIdIn, $reviewStatus, $editedText, $userId);
                        if ((string) getenv('COPILOT_LANGFUSE_LOG_PROMPTS') === '1') {
                            $chartWriteResult = $reviewStatus === 'dismissed' ? 'no_action' : ($res->success ? 'accepted' : 'failed');
                            $reviewObs->setCurrentSpanAttributes([
                                'langfuse.observation.input'  => json_encode([
                                    'insight_event_id' => $insightIdIn,
                                    'review_action'    => $reviewStatus,
                                    'edited_text'      => $editedText,
                                ]),
                                'langfuse.observation.output' => $chartWriteResult,
                            ]);
                        }
                        return $res;
                    },
                    [
                        'openemr.copilot.request_type'      => 'insight_review',
                        'openemr.copilot.review_action'     => $reviewStatus,
                        'openemr.copilot.insight_event_id'  => $insightIdIn,
                        'langfuse.user.id'                  => (string) $userId,
                    ],
                    0,
                );
                $ok          = $result->success;
                $editDistance = $result->editDistance;

                // R6 evidence-quote guard: the service returns a structured
                // error code when the insight's quote is not a substring of
                // the persisted transcript. Surface that to the caller so
                // the panel can show a "rejected — quote does not match
                // transcript" message and the doctor can edit before retry.
                if (
                    !$ok
                    && $result->errorCode
                        === \OpenEMR\ClinicalCoPilot\Recording\VoiceScribeReviewResult::ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT
                ) {
                    echo json_encode([
                        'ok'         => false,
                        'error_code' => 'ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT',
                        'error'      => 'Insight evidence_quote is not a substring of the persisted transcript.',
                    ]);
                    break;
                }

                // Edit-delta telemetry — Langfuse scores. PHI-clean: only the
                // distance and outcome leave; raw text stays in MySQL.
                // Reuse $reviewObs — creating a second factory instance registers
                // another shutdown flush and adds a second synchronous OTLP export.
                try {
                    $obs = $reviewObs;
                    $outcomeValue = match ($reviewStatus) {
                        'accepted'  => 1.0,
                        'edited'    => 0.5,
                        'dismissed' => 0.0,
                        default     => 0.0,
                    };
                    $traceId = is_string($_POST['trace_id'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_POST['trace_id'])
                        ? $_POST['trace_id']
                        : null;
                    $obs->emitTraceScore(
                        name: 'copilot_doctor_edit_outcome',
                        value: $outcomeValue,
                        dataType: 'NUMERIC',
                        comment: sprintf('insight=%d | %s | user=%d', $insightIdIn, $reviewStatus, $userId),
                        traceId: $traceId,
                        discriminator: (string) $insightIdIn,
                    );
                    if ($editDistance !== null) {
                        $obs->emitTraceScore(
                            name: 'copilot_doctor_edit_distance',
                            value: (float) $editDistance,
                            dataType: 'NUMERIC',
                            comment: sprintf('insight=%d | levenshtein=%d', $insightIdIn, $editDistance),
                            traceId: $traceId,
                            discriminator: (string) $insightIdIn,
                        );
                    }
                } catch (\Throwable $telemetryErr) {
                    $logger->warning('session_record_review telemetry failed', ['exception' => $telemetryErr]);
                }

                // Chart write: if accepted/edited and insight has a chart_target, commit it now.
                $chartWriteSection = null;
                $chartWriteStatus = null;
                $chartWriteError = null;
                $chartWriteCategory = null;
                $chartWriteAnchor = null;
                $chartWriteExternalId = null;
                if ($ok && in_array($reviewStatus, ['accepted', 'edited'], true)) {
                    try {
                        $payload      = $voiceScribe->getInsightPayload($insightIdIn);
                        $chartTarget  = is_array($payload['chart_target'] ?? null) ? $payload['chart_target'] : null;
                        $insightPid   = isset($payload['pid']) && (int) $payload['pid'] > 0
                            ? (int) $payload['pid']
                            : $pid;
                        if ($chartTarget !== null && is_string($chartTarget['category'] ?? null)) {
                            $category = $chartTarget['category'];
                            $chartWriteCategory = $category;
                            // Generate a proper UUIDv4 as proposal_id (required by validateProposal).
                            $uuidBytes    = random_bytes(16);
                            $uuidBytes[6] = chr((ord($uuidBytes[6]) & 0x0f) | 0x40);
                            $uuidBytes[8] = chr((ord($uuidBytes[8]) & 0x3f) | 0x80);
                            $uuidHex      = bin2hex($uuidBytes);
                            $proposalId   = sprintf(
                                '%s-%s-%s-%s-%s',
                                substr($uuidHex, 0, 8),
                                substr($uuidHex, 8, 4),
                                substr($uuidHex, 12, 4),
                                substr($uuidHex, 16, 4),
                                substr($uuidHex, 20, 12)
                            );
                            $proposal = [
                                'proposal_id'  => $proposalId,
                                'patient_pid'  => $insightPid,
                                'category'     => $category,
                                'operation'    => is_string($chartTarget['operation'] ?? null) ? $chartTarget['operation'] : 'add',
                                'fields'       => is_array($chartTarget['fields'] ?? null) ? $chartTarget['fields'] : [],
                            ];
                            $auditSvc   = new \OpenEMR\ClinicalCoPilot\Audit\ChartWriteAuditService(new CryptoGen());
                            $writer     = new \OpenEMR\ClinicalCoPilot\PostVisit\PostVisitChartWriter($auditSvc);
                            $writeResult = $writer->commitProposal($proposal, $userId);
                            $chartWriteStatus = is_string($writeResult['status'] ?? null) ? $writeResult['status'] : 'unknown';
                            $chartWriteExternalId = is_string($writeResult['external_id'] ?? null) ? $writeResult['external_id'] : null;
                            // Set chart_section so JS knows which fragment to refresh.
                            if (in_array($chartWriteStatus, ['committed', 'duplicate'], true)) {
                                $chartWriteSection = match ($category) {
                                    'problem', 'medication', 'allergy' => 'stats',
                                    'note' => 'pnotes',
                                    default => null,
                                };
                                $chartWriteAnchor = match ($category) {
                                    'problem' => 'medical_problem_ps_expand',
                                    'medication' => 'medication_ps_expand',
                                    'allergy' => 'allergy_ps_expand',
                                    'note' => 'pnotes_ps_expand',
                                    'vital' => 'vitals_ps_expand',
                                    default => null,
                                };
                            } else {
                                $chartWriteError = is_string($writeResult['error'] ?? null) && $writeResult['error'] !== ''
                                    ? $writeResult['error']
                                    : 'Chart write failed.';
                            }
                            // Track in Langfuse — reuse $reviewObs for the same reason.
                            try {
                                $chartObs = $reviewObs;
                                $chartObs->emitTraceScore(
                                    name: 'copilot_insight_chart_write',
                                    value: ($writeResult['status'] ?? '') === 'committed' ? 1.0 : 0.0,
                                    dataType: 'NUMERIC',
                                    comment: sprintf(
                                        'insight=%d | category=%s | status=%s',
                                        $insightIdIn,
                                        $category,
                                        $writeResult['status'] ?? 'unknown'
                                    ),
                                    traceId: isset($traceId) && is_string($traceId) ? $traceId : null,
                                    discriminator: (string) $insightIdIn,
                                );
                            } catch (\Throwable) {
                            }
                        }
                    } catch (\Throwable $chartErr) {
                        $chartWriteError = 'Chart write failed.';
                        $logger->warning('session_record_review chart write failed', ['exception' => $chartErr]);
                    }
                }

                echo json_encode([
                    'ok'               => $ok && $chartWriteError === null,
                    'insight_event_id' => $insightIdIn,
                    'review_status'    => $reviewStatus,
                    'edit_distance'    => $editDistance,
                    'chart_section'    => $chartWriteSection,
                    'chart_write_status' => $chartWriteStatus,
                    'chart_target_category' => $chartWriteCategory,
                    'chart_anchor'      => $chartWriteAnchor,
                    'chart_write_external_id' => $chartWriteExternalId,
                    'error'            => $chartWriteError,
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_record_review error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error recording review']);
            }
            break;

        case 'session_record_inject_test_transcript':
            $evalKeyHeader = $_SERVER['HTTP_X_COPILOT_EVAL_KEY'] ?? '';
            $evalKeyEnv    = (string) (getenv('COPILOT_EVAL_KEY') ?: '');
            if ($evalKeyEnv === '' || !hash_equals($evalKeyEnv, $evalKeyHeader)) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Forbidden']);
                exit;
            }

            try {
                $workflowSessionId = is_string($_POST['workflow_session_id'] ?? null)
                    ? $_POST['workflow_session_id']
                    : '';
                $transcript = is_string($_POST['transcript'] ?? null) ? $_POST['transcript'] : '';

                $persistence = new TranscriptPersistenceService($logger);
                $sessionId   = $persistence->startSession($pid, $userId, $workflowSessionId, 'persisted');
                if ($sessionId === null) {
                    echo json_encode(['ok' => false, 'error' => 'Failed to create injected session']);
                    break;
                }

                $chunks = str_split($transcript, 5000) ?: [''];
                $now    = gmdate('Y-m-d H:i:s');
                foreach ($chunks as $seq => $chunk) {
                    $persistence->recordEvent($sessionId, 'injected_test', $chunk, $now, $seq);
                }

                $persistence->closeSession($sessionId, 'completed');
                echo json_encode(['ok' => true, 'session_id' => $sessionId]);
            } catch (\Throwable $e) {
                error_log('copilot session_record_inject_test_transcript error: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Internal error injecting test transcript']);
            }
            break;

        case 'chart_commit':
            try {
                $proposalSetRaw = $_POST['proposal_set'] ?? null;
                $proposalSet = is_string($proposalSetRaw)
                    ? json_decode($proposalSetRaw, true)
                    : $proposalSetRaw;

                if (!is_array($proposalSet)) {
                    echo json_encode([
                        'ok' => false,
                        'error_code' => 'ERR_INVALID_PROPOSAL_SET',
                        'message' => 'proposal_set must be a JSON object or array.',
                    ]);
                    break;
                }

                if (!isset($proposalSet['patient_pid'])) {
                    $proposalSet['patient_pid'] = $pid;
                }

                // Wire encrypted audit service backed by upstream OpenEMR CryptoGen.
                // Keys live in sites/<site>/documents/logs_and_misc/methods/ (auto-
                // generated on first use). The new() ctor reads logger + siteDir
                // from the active OEGlobalsBag — both safely defaulted.
                $auditService   = new \OpenEMR\ClinicalCoPilot\Audit\ChartWriteAuditService(
                    new \OpenEMR\Common\Crypto\CryptoGen()
                );
                $writer         = new PostVisitChartWriter($auditService);
                $commitObs      = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $proposalCount  = is_array($proposalSet['proposals'] ?? null) ? count($proposalSet['proposals']) : 0;
                /** @var array<string, mixed> $writerResult */
                $traceId = trim(is_string($proposalSet['trace_id'] ?? null) ? $proposalSet['trace_id'] : '');
                $workflowSessionId = copilot_normalize_workflow_session_id($proposalSet['workflow_session_id'] ?? null);
                $writerResult   = $commitObs->trace(
                    'clinical_copilot.post_visit.chart_commit',
                    static fn() => $writer->commitProposalSet($proposalSet, $userId),
                    [
                        'openemr.copilot.request_type'      => 'chart_commit',
                        'openemr.copilot.proposals_count'   => $proposalCount,
                        'openemr.copilot.workflow_session_id' => $workflowSessionId !== '' ? $workflowSessionId : null,
                        'langfuse.session.id'               => copilot_langfuse_session_id($workflowSessionId),
                        'langfuse.user.id'                  => (string) $userId,
                        'openemr.copilot.source_trace_id'   => preg_match('/^[a-f0-9]{32}$/', $traceId) === 1 ? $traceId : null,
                    ],
                    0,
                );
                echo json_encode([
                    'ok' => true,
                    'results' => is_array($writerResult['results'] ?? null) ? $writerResult['results'] : [],
                    'result' => $writerResult,
                ]);
            } catch (\Throwable $e) {
                $logger->error('ClinicalCoPilot chart_commit error', [
                    'exception' => $e,
                    'pid' => $pid,
                    'user_id' => $userId,
                ]);
                echo json_encode([
                    'ok' => false,
                    'error_code' => 'ERR_CHART_COMMIT_FAILED',
                    'message' => 'Chart commit failed.',
                ]);
            }
            break;

        case 'summarize_visit':
            $sessionId = trim(is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '');
            $workflowSessionId = trim(is_string($_POST['workflow_session_id'] ?? null) ? $_POST['workflow_session_id'] : '');
            $traceId = substr(hash('sha256', microtime(true) . '|' . $pid . '|' . $userId), 0, 32);
            $fallbackProposalSet = [
                'schema_version' => '1.0.0',
                'trace_id' => $traceId,
                'workflow_session_id' => preg_match('/^[a-f0-9]{32}$/', strtolower($workflowSessionId)) === 1
                    ? strtolower($workflowSessionId)
                    : substr(hash('sha256', $sessionId . '|' . $pid . '|' . $userId), 0, 32),
                'patient_pid' => $pid,
                'encounter_id' => null,
                'user_id' => $userId,
                'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'summary_text' => 'Post-visit summary unavailable; returning deterministic empty proposals.',
                'proposals' => [],
            ];
            if ($sessionId === '' || $workflowSessionId === '') {
                echo json_encode(array_merge($fallbackProposalSet, [
                    'error' => [
                        'code' => 'ERR_MISSING_INPUT',
                        'message' => 'session_id and workflow_session_id are required',
                    ],
                ]));
                break;
            }
            // Fetch accepted/edited in-session insights to include in the post-visit prompt.
            $acceptedInsights = [];
            if ($sessionId !== '') {
                try {
                    $insightRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
                        'SELECT e.content, r.review_status, r.edited_text'
                        . ' FROM copilot_transcript_event e'
                        . ' JOIN copilot_insight_review r ON r.insight_event_id = e.id'
                        . ' WHERE e.session_id = ? AND e.event_type = ?'
                        . ' AND r.review_status IN (?, ?)'
                        . ' ORDER BY e.id ASC',
                        [$sessionId, 'insight_generated', 'accepted', 'edited'],
                    );
                    if (is_array($insightRows)) {
                        $insightCrypto = new \OpenEMR\Common\Crypto\CryptoGen();
                        foreach ($insightRows as $insightRow) {
                            $rawContent = is_string($insightRow['content'] ?? null) ? $insightRow['content'] : '';
                            try {
                                $rawContent = $insightCrypto->decryptFromDatabase($rawContent);
                            } catch (\Throwable) {
                            }
                            $insightPayload = json_decode($rawContent, true);
                            if (!is_array($insightPayload)) {
                                continue;
                            }
                            $editedText = null;
                            if (is_string($insightRow['edited_text'] ?? null) && $insightRow['edited_text'] !== '') {
                                try {
                                    $editedText = $insightCrypto->decryptFromDatabase($insightRow['edited_text']);
                                } catch (\Throwable) {
                                    $editedText = $insightRow['edited_text'];
                                }
                            }
                            $acceptedInsights[] = [
                                'kind'          => is_string($insightPayload['kind'] ?? null) ? $insightPayload['kind'] : '',
                                'text'          => is_string($insightPayload['text'] ?? null) ? $insightPayload['text'] : '',
                                'quote'         => is_string($insightPayload['quote'] ?? null) ? $insightPayload['quote'] : '',
                                'review_status' => is_string($insightRow['review_status'] ?? null) ? $insightRow['review_status'] : 'accepted',
                                'edited_text'   => $editedText,
                            ];
                        }
                    }
                } catch (\Throwable $e) {
                    $logger->warning('summarize_visit: failed to fetch accepted insights', ['exception' => $e]);
                }
            }

            try {
                // Track 1 Phase 2.4: post-visit path now uses the same
                // factory the briefing/clarify path uses. Both share the
                // single COPILOT_EVIDENCE_SOURCE flag.
                $postVisitAgent = new \OpenEMR\ClinicalCoPilot\PostVisit\PostVisitSummaryAgent(
                    evidenceAssembler: $evidenceSourceFactory->forPatient($pid),
                    llmClient: new AnthropicClient($apiKey, $logger, $llmModel, $llmBaseUrl),
                    observability: LangfuseObservabilityFactory::createFromEnvironment($logger),
                    logger: $logger
                );
                $proposalSet = $postVisitAgent->summarizeVisit(
                    pid: $pid,
                    userId: $userId,
                    sessionId: $sessionId,
                    workflowSessionId: $workflowSessionId,
                    acceptedInsights: $acceptedInsights,
                );
                echo json_encode($proposalSet);
            } catch (\Throwable $e) {
                $logger->error('ClinicalCoPilot summarize_visit failed', [
                    'exception' => $e,
                    'action' => $action,
                ]);
                echo json_encode(array_merge($fallbackProposalSet, [
                    'error' => [
                        'code' => 'ERR_SUMMARIZE_VISIT_FAILED',
                        'message' => 'summarize_visit failed; fallback response returned',
                    ],
                ]));
            }
            break;
        case 'proposal_review':
            $proposalId = trim(is_string($_POST['proposal_id'] ?? null) ? $_POST['proposal_id'] : '');
            $reviewStatus = trim(is_string($_POST['review_status'] ?? null) ? $_POST['review_status'] : '');
            $doctorEditedFieldsRaw = $_POST['doctor_edited_fields'] ?? null;

            if ($proposalId === '' || $reviewStatus === '') {
                copilot_error(400, 'ERR_MISSING_INPUT', 'proposal_id and review_status are required');
            }
            if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $proposalId)) {
                copilot_error(400, 'ERR_INVALID_PROPOSAL_ID', 'proposal_id must be a valid UUIDv4');
            }
            if (!in_array($reviewStatus, COPILOT_ALLOWED_REVIEW_STATUSES, true)) {
                copilot_error(400, 'ERR_INVALID_REVIEW_STATUS', 'review_status must be accepted, edited, or rejected');
            }

            $doctorEditedFieldsJson = null;
            if ($doctorEditedFieldsRaw !== null && $doctorEditedFieldsRaw !== '') {
                $decoded = $doctorEditedFieldsRaw;
                if (is_string($doctorEditedFieldsRaw)) {
                    $decoded = json_decode($doctorEditedFieldsRaw, true);
                }
                if (!is_array($decoded)) {
                    copilot_error(400, 'ERR_INVALID_EDITED_FIELDS', 'doctor_edited_fields must be a JSON object');
                }
                $doctorEditedFieldsJson = json_encode($decoded);
                if ($doctorEditedFieldsJson === false) {
                    copilot_error(400, 'ERR_INVALID_EDITED_FIELDS', 'doctor_edited_fields contains invalid data');
                }
            }
            if ($reviewStatus === 'edited' && $doctorEditedFieldsJson === null) {
                copilot_error(400, 'ERR_MISSING_EDITED_FIELDS', 'doctor_edited_fields is required when review_status is edited');
            }

            $reviewedAtUtc = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            sqlStatement(
                "INSERT INTO copilot_proposal_review (
                    proposal_id,
                    review_status,
                    doctor_edited_fields_json,
                    reviewed_by,
                    reviewed_at_utc
                ) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    review_status = VALUES(review_status),
                    doctor_edited_fields_json = VALUES(doctor_edited_fields_json),
                    reviewed_by = VALUES(reviewed_by),
                    reviewed_at_utc = VALUES(reviewed_at_utc)",
                [
                    $proposalId,
                    $reviewStatus,
                    $doctorEditedFieldsJson,
                    $userId,
                    $reviewedAtUtc,
                ]
            );

            // W5: emit Langfuse scores capturing the doctor's review decision.
            // This is the closed-loop signal — converts pre-visit AI proposals
            // from "what the AI thought" into "what the doctor judged." Each
            // proposal gets its own score row via the proposal_id discriminator
            // so a visit with N proposals produces N independent score records.
            try {
                $traceId = trim(is_string($_POST['trace_id'] ?? null) ? $_POST['trace_id'] : '');
                if ($traceId !== '' && preg_match('/^[a-f0-9]{32}$/', $traceId)) {
                    $observability = LangfuseObservabilityFactory::createFromEnvironment($logger);
                    $outcomeValue = match ($reviewStatus) {
                        'accepted' => 1.0,
                        'edited'   => 0.5,
                        'rejected' => 0.0,
                        default    => 0.0,
                    };
                    $observability->emitTraceScore(
                        name: 'copilot_proposal_outcome',
                        value: $outcomeValue,
                        dataType: 'NUMERIC',
                        comment: sprintf('proposal=%s | %s | user=%d', $proposalId, $reviewStatus, $userId),
                        traceId: $traceId,
                        discriminator: $proposalId,
                    );

                    // Edit-delta: count of changed fields (cheap proxy for impact).
                    // A future refinement could compute Levenshtein per string field
                    // and emit copilot_proposal_edit_distance as NUMERIC.
                    if ($reviewStatus === 'edited' && $doctorEditedFieldsJson !== null) {
                        $originalRaw = $_POST['original_fields'] ?? null;
                        $original = is_string($originalRaw) ? json_decode($originalRaw, true) : null;
                        $edited = json_decode($doctorEditedFieldsJson, true);
                        if (is_array($original) && is_array($edited)) {
                            $changed = 0;
                            foreach ($edited as $key => $val) {
                                if (!array_key_exists($key, $original) || $original[$key] !== $val) {
                                    $changed++;
                                }
                            }
                            $observability->emitTraceScore(
                                name: 'copilot_proposal_edit_distance',
                                value: $changed,
                                dataType: 'NUMERIC',
                                comment: sprintf('proposal=%s | %d fields edited', $proposalId, $changed),
                                traceId: $traceId,
                                discriminator: $proposalId,
                            );
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Score emission failure must not break the review write —
                // the review is already persisted to copilot_proposal_review.
                $logger->warning('ClinicalCoPilot proposal_review score emission failed', [
                    'error' => $e->getMessage(),
                    'proposal_id' => $proposalId,
                ]);
            }

            echo json_encode([
                'ok' => true,
                'proposal_id' => $proposalId,
                'review_status' => $reviewStatus,
                'reviewed_at_utc' => $reviewedAtUtc,
            ]);
            break;

        case 'record_action_edit':
            // Closed-loop edit-delta capture. Gated by COPILOT_EDIT_DELTA_ENABLED;
            // when off we 404 so the surface area is invisible.
            if ((string) (getenv('COPILOT_EDIT_DELTA_ENABLED') ?: '0') !== '1') {
                copilot_error(404, 'ERR_FEATURE_DISABLED', 'Edit-delta capture is not enabled.');
            }

            $traceIdIn   = trim(is_string($_POST['trace_id'] ?? null)   ? $_POST['trace_id']   : '');
            $surfaceIn   = trim(is_string($_POST['surface'] ?? null)    ? $_POST['surface']    : '');
            $fieldPath   = trim(is_string($_POST['field_path'] ?? null) ? $_POST['field_path'] : '');
            $draftId     = trim(is_string($_POST['draft_id'] ?? null)   ? $_POST['draft_id']   : '');
            $aiDraft     = is_string($_POST['ai_draft'] ?? null)        ? $_POST['ai_draft']     : '';
            $doctorFinal = is_string($_POST['doctor_final'] ?? null)    ? $_POST['doctor_final'] : null;
            $outcomeIn   = trim(is_string($_POST['outcome'] ?? null)    ? $_POST['outcome']    : '');
            $workflowSession = trim(is_string($_POST['workflow_session'] ?? null) ? $_POST['workflow_session'] : '');

            if ($traceIdIn === '' || $surfaceIn === '' || $fieldPath === '' || $draftId === '' || $aiDraft === '' || $outcomeIn === '') {
                copilot_error(400, 'ERR_MISSING_INPUT', 'trace_id, surface, field_path, draft_id, ai_draft, and outcome are required');
            }

            // 32-char hex trace id (matches the format used elsewhere in this file).
            if (preg_match('/^[a-f0-9]{32}$/', $traceIdIn) !== 1) {
                copilot_error(400, 'ERR_INVALID_TRACE_ID', 'trace_id must be 32 lowercase hex characters');
            }

            // UUIDv4 draft id — same regex used by the proposal_review handler above.
            if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $draftId) !== 1) {
                copilot_error(400, 'ERR_INVALID_DRAFT_ID', 'draft_id must be a valid UUIDv4');
            }

            $surface = \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditSurface::tryFromWire($surfaceIn);
            if ($surface === null) {
                copilot_error(400, 'ERR_INVALID_SURFACE', 'surface must be one of: clinician_action, clarify_answer, briefing_bullet, post_visit_proposal_field');
            }

            $outcome = \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditOutcome::tryFromWire($outcomeIn);
            if ($outcome === null) {
                copilot_error(400, 'ERR_INVALID_OUTCOME', 'outcome must be one of: accepted_unedited, accepted_edited, discarded');
            }

            // Hard caps — 16 KB per text field, 120 chars on field_path.
            $hardCap = \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditService::INPUT_HARD_CAP_BYTES;
            if (strlen($aiDraft) > $hardCap || ($doctorFinal !== null && strlen($doctorFinal) > $hardCap)) {
                copilot_error(400, 'ERR_INPUT_TOO_LARGE', 'ai_draft and doctor_final must each be 16KB or smaller', false, ['max_bytes' => $hardCap]);
            }
            if (strlen($fieldPath) > 120) {
                copilot_error(400, 'ERR_FIELD_PATH_TOO_LONG', 'field_path must be 120 characters or fewer');
            }
            if ($workflowSession !== '' && preg_match('/^[a-f0-9]{32}$/', $workflowSession) !== 1) {
                copilot_error(400, 'ERR_INVALID_WORKFLOW_SESSION', 'workflow_session must be 32 lowercase hex characters when provided');
            }

            // accepted_edited requires a non-null doctor_final; accepted_unedited
            // and discarded normalize to null inside the service.
            if ($outcome === \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditOutcome::AcceptedEdited && ($doctorFinal === null || $doctorFinal === '')) {
                copilot_error(400, 'ERR_MISSING_DOCTOR_FINAL', 'doctor_final is required when outcome is accepted_edited');
            }
            if ($outcome === \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditOutcome::AcceptedUnedited) {
                // For an unedited acceptance we still record the AI draft as the doctor's final,
                // so analytics can compare the two columns without special-casing this row.
                $doctorFinal = $aiDraft;
            }

            try {
                $editService = new \OpenEMR\ClinicalCoPilot\Feedback\DoctorEditService(
                    crypto:       new \OpenEMR\Common\Crypto\CryptoGen(),
                    scoreEmitter: new \OpenEMR\ClinicalCoPilot\Observability\ObservabilityScoreEmitterAdapter(
                        \OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory::createFromEnvironment($logger),
                    ),
                    clock:        $clock,
                    logger:       $logger,
                );
                $editService->recordEdit(
                    traceId:        $traceIdIn,
                    surface:        $surface,
                    fieldPath:      $fieldPath,
                    draftId:        $draftId,
                    aiDraft:        $aiDraft,
                    doctorFinal:    $doctorFinal,
                    outcome:        $outcome,
                    userId:         $userId,
                    pid:            $pid,
                    workflowSession: $workflowSession === '' ? null : $workflowSession,
                    promptVersion:  null,
                    modelId:        $llmModel === '' ? null : $llmModel,
                );
                echo json_encode(['ok' => true]);
            } catch (\Throwable $e) {
                $logger->error('ClinicalCoPilot record_action_edit failed', [
                    'exception' => $e,
                    'pid' => $pid,
                    'user_id' => $userId,
                    'draft_id' => $draftId,
                ]);
                copilot_error(500, 'ERR_RECORD_EDIT_FAILED', 'Failed to record doctor edit.');
            }
            break;

        case 'session_live_query':
            if (!copilot_voice_scribe_enabled()) {
                echo json_encode([
                    'ok' => false,
                    'error_code' => 'ERR_FEATURE_DISABLED',
                    'error' => 'Voice-scribe is disabled. Set COPILOT_VOICE_SCRIBE_ENABLED=1 to enable.',
                ]);
                break;
            }

            try {
                $sessionIdIn = is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : '';
                $question    = trim(is_string($_POST['question'] ?? null) ? $_POST['question'] : '');

                if ($sessionIdIn === '' || $question === '') {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_MISSING_INPUT', 'error' => 'session_id and question are required']);
                    break;
                }
                if (copilot_question_looks_like_opaque_token($question)) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_INVALID_QUESTION', 'error' => 'That does not look like a clinical question. Please retype the question.']);
                    break;
                }
                if (mb_strlen($question) > COPILOT_MAX_CLARIFY_QUESTION_CHARS) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_QUESTION_TOO_LONG', 'error' => 'Question must be 500 characters or fewer']);
                    break;
                }

                $voiceScribe = new VoiceScribeService($logger, new CryptoGen());
                $sessionRow  = $voiceScribe->getSession($sessionIdIn);
                if ($sessionRow === null || (int) ($sessionRow['pid'] ?? 0) !== $pid) {
                    echo json_encode(['ok' => false, 'error_code' => 'ERR_SESSION_NOT_FOUND', 'error' => 'Session not found']);
                    break;
                }

                $liveQueryLlm = new AnthropicClient($apiKey, $logger, $llmModel, $llmBaseUrl);
                $assembler    = new EvidenceAssembler($clock, $logger);
                $liveObs      = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $liveService  = new LiveVisitQueryService(
                    $liveQueryLlm,
                    $assembler,
                    $logger,
                    $liveObs,
                    $evidenceSourceFactory->forPatient($pid),
                );
                $workflowSessionId = copilot_normalize_workflow_session_id(
                    $_POST['workflow_session_id'] ?? ($sessionRow['workflow_session_id'] ?? null)
                );
                $transcriptContext = $voiceScribe->getRecentTranscriptWindow($sessionIdIn);

                $response = $liveService->query($pid, $question, $sessionIdIn, $workflowSessionId, $transcriptContext, $userId);

                $liveQueryEventId = $voiceScribe->recordLiveQuery(
                    $sessionIdIn,
                    $question,
                    $response->answer,
                    $response->confidence,
                    $response->modelId,
                    $response->latencyMs,
                    $response->sourceDomains,
                    $response->usedFallback,
                    $response->costUsd,
                    $response->traceId,
                );

                echo json_encode([
                    'ok'                       => true,
                    'live_query_event_id'      => $liveQueryEventId,
                    'answer'                   => $response->answer,
                    'source_domains'           => $response->sourceDomains,
                    'confidence'               => $response->confidence,
                    'suggested_patient_question' => $response->suggestedPatientQuestion,
                    'used_fallback'            => $response->usedFallback,
                    'model_id'                 => $response->modelId,
                    'latency_ms'               => round($response->latencyMs, 1),
                    'cost_usd'                 => $response->costUsd,
                    'trace_metadata'           => [
                        'trace_id' => $response->traceId,
                        'model_id' => $response->modelId,
                        'input_tokens' => $response->inputTokens,
                        'output_tokens' => $response->outputTokens,
                        'total_tokens' => $response->inputTokens + $response->outputTokens,
                        'estimated_cost_usd' => $response->costUsd,
                        'request_type' => 'live_query',
                        'workflow_session_id' => $workflowSessionId,
                    ],
                ]);
            } catch (\Throwable $e) {
                $logger->error('copilot session_live_query error', ['exception' => $e]);
                echo json_encode(['ok' => false, 'error' => 'Internal error processing live query']);
            }
            break;

        // ── W2 source detection + extraction ──────────────────────────────
        // V8b endpoints. CSRF + global ACL gates already ran above.
        // Doc-specific ACL (`patients/docs`) is enforced inline here;
        // document-vs-pid ownership is enforced by PatientDocumentLocator.
        // `list_sources` is read-only and uses the pid from the chart frame:
        // OpenEMR's active-session pid can lag when a doctor switches patient
        // charts in tabs, so a mismatch is logged but not treated as fatal.

        case 'list_sources':
            if (!AclMain::aclCheckCore('patients', 'docs')) {
                copilot_error(403, 'ERR_PERMISSION_DENIED', 'Insufficient permissions for documents');
            }

            $rawSessionPid = $session->get('pid');
            $sessionPid = is_numeric($rawSessionPid) ? (int) $rawSessionPid : 0;
            if ($sessionPid > 0 && $sessionPid !== $pid) {
                $logger->info('W2: list_sources tolerated active-patient mismatch', [
                    'pid_hash'         => SourceListService::pidHash($pid),
                    'session_pid_hash' => SourceListService::pidHash($sessionPid),
                ]);
            }

            try {
                $listObs   = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $startedAt = microtime(true);
                $expectedPatient = copilot_patient_identity($pid);
                /** @var array<string, mixed> $payload */
                $payload = $listObs->trace(
                    'w2.ajax.list_sources',
                    static function () use ($pid, $logger, $expectedPatient): array {
                        $sourceListService = new SourceListService(
                            new PatientDocumentLocator(),
                            new ExtractionCache($logger),
                            $logger,
                        );
                        return $sourceListService->build($pid, $expectedPatient);
                    },
                    [
                        'openemr.copilot.request_type' => 'w2_list_sources',
                        'openemr.copilot.pid_hash'     => SourceListService::pidHash($pid),
                        'langfuse.user.id'             => (string) $userId,
                    ],
                    0,
                );
                $latencyMs = (microtime(true) - $startedAt) * 1000.0;

                $newCount       = is_numeric($payload['new_count'] ?? null) ? (int) $payload['new_count'] : 0;
                $retrievedCount = is_numeric($payload['retrieved_count'] ?? null) ? (int) $payload['retrieved_count'] : 0;
                $mismatchCount  = is_numeric($payload['mismatch_count'] ?? null) ? (int) $payload['mismatch_count'] : 0;

                // Set after the trace returns so attributes survive on the
                // closed span. setCurrentSpanAttributes is a no-op outside
                // an active span; that's fine — we still got the metadata
                // captured inside the callback via the tags above.
                $listObs->setCurrentSpanAttributes([
                    'openemr.copilot.list_sources.new_count'       => $newCount,
                    'openemr.copilot.list_sources.retrieved_count' => $retrievedCount,
                    'openemr.copilot.list_sources.mismatch_count'  => $mismatchCount,
                    'openemr.copilot.list_sources.latency_ms'      => round($latencyMs, 2),
                ]);

                $traceId = $listObs->currentTraceId();
                if ($traceId !== null && $traceId !== '') {
                    header('X-Langfuse-Trace-Id: ' . $traceId);
                    $payload['trace_id'] = $traceId;
                }

                echo json_encode($payload);
            } catch (\RuntimeException $e) {
                $logger->error('W2: list_sources error', [
                    'exception' => $e,
                    'pid_hash'  => SourceListService::pidHash($pid),
                ]);
                copilot_error(500, 'ERR_LIST_SOURCES_FAILED', 'Unable to list sources.');
            }
            break;

        case 'retrieve_source_pdf':
            if (!AclMain::aclCheckCore('patients', 'docs')) {
                copilot_error(403, 'ERR_PERMISSION_DENIED', 'Insufficient permissions for documents');
            }

            $documentIdRaw = $_REQUEST['document_id'] ?? null;
            $documentId = is_numeric($documentIdRaw) ? (int) $documentIdRaw : 0;
            if ($documentId <= 0) {
                copilot_error(400, 'ERR_INVALID_DOCUMENT_ID', 'A positive integer document_id is required');
            }

            try {
                $locator = new PatientDocumentLocator();
                $descriptor = $locator->loadDescriptorForExtraction($documentId, $pid);
                $bytes = $locator->readDocumentBytes($descriptor);
                if (!is_string($bytes) || $bytes === '') {
                    copilot_error(409, 'ERR_SOURCE_UNAVAILABLE', 'Source file is unavailable. Upload the file again.');
                }
                $expectedPatient = copilot_patient_identity($pid);
                $hash = hash('sha256', $bytes);
                $docTypeGuess = SourceListService::guessDocType($descriptor->filename);
                $alternateDocType = $docTypeGuess === 'lab_pdf' ? 'intake_form' : 'lab_pdf';
                $cache = new ExtractionCache($logger);
                foreach ([$docTypeGuess, $alternateDocType] as $docTypeForCache) {
                    $cached = $cache->get($hash, IntakeExtractor::PROMPT_VERSION, $docTypeForCache);
                    if ($cached === null) {
                        continue;
                    }
                    PatientIdentityGuard::assertExtractedFactsMatch(
                        $cached,
                        $expectedPatient,
                        $logger,
                        'retrieve_source_pdf',
                    );
                    break;
                }

                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
                header_remove('Content-Type');
                header('Content-Type: ' . ($descriptor->mimetype !== '' ? $descriptor->mimetype : 'application/pdf'));
                header('Content-Disposition: inline; filename="' . addcslashes(basename($descriptor->filename), "\\\"") . '"');
                header('Content-Length: ' . strlen($bytes));
                header('X-Content-Type-Options: nosniff');
                echo $bytes;
                exit;
            } catch (PatientDocumentNotFoundException) {
                copilot_error(404, 'ERR_DOCUMENT_NOT_FOUND', 'Document not found. Refresh sources and try again.');
            } catch (PatientDocumentOwnershipException) {
                copilot_error(403, 'ERR_PATIENT_MISMATCH', 'This document belongs to a different patient chart.');
            } catch (PatientDocumentUnavailableException) {
                copilot_error(409, 'ERR_SOURCE_UNAVAILABLE', 'Source file is unavailable. Upload the file again.');
            } catch (PatientDocumentIdentityMismatchException $e) {
                copilot_error(
                    409,
                    'ERR_DOCUMENT_PATIENT_MISMATCH',
                    $e->getMessage() ?: 'This source appears to belong to a different patient.'
                );
            }
            break;

        case 'upload_source':
            $uploadStartedAt = microtime(true);
            if (!AclMain::aclCheckCore('patients', 'docs')) {
                copilot_error(403, 'ERR_PERMISSION_DENIED', 'Insufficient permissions for documents');
            }

            $rawSessionPid = $session->get('pid');
            $sessionPid = is_numeric($rawSessionPid) ? (int) $rawSessionPid : 0;
            if ($sessionPid > 0 && $sessionPid !== $pid) {
                $logger->warning('W2: upload_source active-patient mismatch', [
                    'pid_hash'         => SourceListService::pidHash($pid),
                    'session_pid_hash' => SourceListService::pidHash($sessionPid),
                ]);
                copilot_error(
                    409,
                    'ERR_ACTIVE_PATIENT_MISMATCH',
                    'Upload stopped: refresh this chart before attaching a source.'
                );
            }

            $uploadedFile = is_array($_FILES['source_file'] ?? null) ? $_FILES['source_file'] : [];
            $uploadService = new SourceUploadService(new PatientDocumentLocator());

            try {
                $validated = $uploadService->validateSourceUpload($uploadedFile);
                $duplicate = $uploadService->findDuplicateDocument($pid, $validated['sha256']);
                if ($duplicate !== null) {
                    $logger->info('W2: upload_source duplicate detected', [
                        'pid_hash' => SourceListService::pidHash($pid),
                        'doc_id'   => $duplicate->documentId,
                    ]);
                    copilot_error(
                        409,
                        'ERR_DUPLICATE_SOURCE',
                        'Duplicate source: this file is already attached to this chart.',
                        false,
                        ['document_id' => $duplicate->documentId]
                    );
                }

                require_once(dirname(__DIR__, 3) . '/library/documents.php');

                $result = addNewDocument(
                    $validated['name'],
                    $validated['type'],
                    $validated['tmp_name'],
                    '',
                    (string) $validated['size'],
                    $userId,
                    (string) $pid,
                    copilot_source_upload_category_id()
                );
                if (!is_array($result) || !is_numeric($result['doc_id'] ?? null)) {
                    $logger->error('W2: upload_source document save failed', [
                        'pid_hash' => SourceListService::pidHash($pid),
                    ]);
                    copilot_error(500, 'ERR_UPLOAD_SAVE_FAILED', 'Upload failed: OpenEMR could not save the source file.', true);
                }

                $documentId = (int) $result['doc_id'];
                $payload = [
                    'ok'          => true,
                    'document_id' => $documentId,
                    'filename'    => (string) ($result['name'] ?? $validated['name']),
                    'mimetype'    => (string) $validated['type'],
                    'preview_type' => SourceListService::previewTypeForMimeType((string) $validated['type']),
                    'status'      => 'new',
                    'available'   => true,
                ];

                $logger->info('W2: upload_source completed', [
                    'pid_hash'      => SourceListService::pidHash($pid),
                    'doc_id'        => $documentId,
                    'filename_hash' => SourceListService::filenameHash($validated['name']),
                ]);

                $uploadObs = LangfuseObservabilityFactory::createFromEnvironment($logger);
                /** @var array<string, mixed> $payload */
                $payload = $uploadObs->trace(
                    'w2.ajax.upload_source',
                    static fn (): array => $payload,
                    [
                        'openemr.copilot.request_type'          => 'w2_upload_source',
                        'openemr.copilot.pid_hash'              => SourceListService::pidHash($pid),
                        'openemr.copilot.doc_id'                => $documentId,
                        'openemr.copilot.upload.size_bytes'     => (int) $validated['size'],
                        'openemr.copilot.upload.filename_hash'  => SourceListService::filenameHash($validated['name']),
                        'openemr.copilot.upload.latency_ms'     => round((microtime(true) - $uploadStartedAt) * 1000.0, 2),
                        'langfuse.user.id'                      => (string) $userId,
                    ],
                    0,
                );
                $traceId = $uploadObs->currentTraceId();
                if ($traceId !== null && $traceId !== '') {
                    header('X-Langfuse-Trace-Id: ' . $traceId);
                    $payload['trace_id'] = $traceId;
                }

                echo json_encode($payload);
            } catch (SourceUploadValidationException $e) {
                copilot_error($e->httpStatus(), $e->errorCode(), $e->getMessage(), $e->retryable());
            } catch (\RuntimeException $e) {
                $logger->error('W2: upload_source unexpected failure', [
                    'exception' => $e,
                    'pid_hash'  => SourceListService::pidHash($pid),
                ]);
                copilot_error(500, 'ERR_UPLOAD_SAVE_FAILED', 'Upload failed: OpenEMR could not save the source file.', true);
            }
            break;

        case 'attach_and_extract':
            if (!AclMain::aclCheckCore('patients', 'docs')) {
                copilot_error(403, 'ERR_PERMISSION_DENIED', 'Insufficient permissions for documents');
            }

            $rawSessionPid = $session->get('pid');
            $sessionPid = is_numeric($rawSessionPid) ? (int) $rawSessionPid : 0;
            if ($sessionPid > 0 && $sessionPid !== $pid) {
                $logger->info('W2: attach_and_extract tolerated active-patient mismatch', [
                    'pid_hash'         => SourceListService::pidHash($pid),
                    'session_pid_hash' => SourceListService::pidHash($sessionPid),
                ]);
            }

            $documentIdRaw = filter_input(INPUT_POST, 'document_id', FILTER_DEFAULT, FILTER_REQUIRE_SCALAR);
            $documentId    = is_numeric($documentIdRaw) ? (int) $documentIdRaw : 0;
            if ($documentId <= 0) {
                copilot_error(400, 'ERR_INVALID_DOCUMENT_ID', 'A positive integer document_id is required');
            }

            $docTypeRaw = filter_input(INPUT_POST, 'doc_type', FILTER_DEFAULT, FILTER_REQUIRE_SCALAR);
            $docType    = is_string($docTypeRaw) ? $docTypeRaw : '';
            if (!in_array($docType, ['lab_pdf', 'intake_form'], true)) {
                copilot_error(400, 'ERR_INVALID_DOC_TYPE', 'doc_type must be lab_pdf or intake_form');
            }

            try {
                $extractObs = LangfuseObservabilityFactory::createFromEnvironment($logger);
                $startedAt  = microtime(true);
                $expectedPatient = copilot_patient_identity($pid);

                /** @var array<string, mixed> $payload */
                $payload = $extractObs->trace(
                    'w2.ajax.attach_and_extract',
                    static function () use ($logger, $documentId, $pid, $docType, $apiKey, $llmModel, $llmBaseUrl, $extractObs, $expectedPatient): array {
                        $locator = new PatientDocumentLocator();
                        $factory = new W2SupervisorFactory(
                            logger: $logger,
                            observability: $extractObs,
                            anthropicApiKey: $apiKey,
                            llmModel: $llmModel,
                            llmBaseUrl: $llmBaseUrl,
                            schemaDir: dirname(__DIR__, 3) . '/schemas',
                            pineconeApiKey: (string) (getenv('PINECONE_API_KEY') ?: ''),
                            pineconeIndexHost: (string) (getenv('PINECONE_INDEX_HOST') ?: ''),
                        );
                        $extractor = $factory->buildExtractor();

                        // Keep the source-ingestion endpoint focused on the
                        // doctor-visible contract: attach the PDF, extract
                        // facts, and refresh source status. Running the full
                        // answer graph here couples extraction to retrieval
                        // and synthesis health, which can turn a successful
                        // ingestion into a 503. Clarify/briefing exercise the
                        // supervisor answer path separately.
                        $service = new AttachAndExtractService(
                            $locator,
                            $extractor,
                            $logger,
                            null,
                            PatientFactVectorIndexer::fromEnvironment($logger, $extractObs),
                        );
                        return $service->run($documentId, $pid, $docType, null, $expectedPatient);
                    },
                    [
                        'openemr.copilot.request_type' => 'w2_attach_and_extract',
                        'openemr.copilot.pid_hash'     => SourceListService::pidHash($pid),
                        'openemr.copilot.doc_id'       => $documentId,
                        'openemr.copilot.doc_type'     => $docType,
                        'langfuse.user.id'             => (string) $userId,
                    ],
                    0,
                );
                $latencyMs = (microtime(true) - $startedAt) * 1000.0;

                $extractObs->setCurrentSpanAttributes([
                    'openemr.copilot.attach_and_extract.cache_hit'   => (bool) ($payload['cache_hit'] ?? false),
                    'openemr.copilot.attach_and_extract.fact_count'  => is_numeric($payload['fact_count'] ?? null) ? (int) $payload['fact_count'] : 0,
                    'openemr.copilot.attach_and_extract.latency_ms'  => round($latencyMs, 2),
                ]);

                $traceId = $extractObs->currentTraceId();
                if ($traceId !== null && $traceId !== '') {
                    header('X-Langfuse-Trace-Id: ' . $traceId);
                    $payload['trace_id'] = $traceId;
                }

                echo json_encode($payload);
            } catch (PatientDocumentNotFoundException) {
                $logger->warning('W2: attach_and_extract document not found', [
                    'pid_hash' => SourceListService::pidHash($pid),
                    'doc_id'   => $documentId,
                ]);
                copilot_error(404, 'ERR_DOCUMENT_NOT_FOUND', 'Document not found. Refresh sources and try again.');
            } catch (PatientDocumentOwnershipException) {
                $logger->warning('W2: attach_and_extract ownership failure', [
                    'pid_hash' => SourceListService::pidHash($pid),
                    'doc_id'   => $documentId,
                ]);
                copilot_error(403, 'ERR_PATIENT_MISMATCH', 'This document belongs to a different patient chart.');
            } catch (PatientDocumentUnavailableException) {
                $logger->warning('W2: attach_and_extract source unavailable', [
                    'pid_hash' => SourceListService::pidHash($pid),
                    'doc_id'   => $documentId,
                ]);
                copilot_error(
                    409,
                    'ERR_SOURCE_UNAVAILABLE',
                    'Source file is unavailable. Upload the file again.'
                );
            } catch (PatientDocumentIdentityMismatchException $e) {
                $logger->warning('W2: attach_and_extract document identity mismatch', [
                    'pid_hash' => SourceListService::pidHash($pid),
                    'doc_id'   => $documentId,
                ]);
                copilot_soft_delete_document($documentId, $logger);
                copilot_error(
                    409,
                    'ERR_DOCUMENT_PATIENT_MISMATCH',
                    $e->getMessage() ?: 'Upload stopped: this file appears to belong to a different patient.',
                    false,
                    ['document_id' => $documentId],
                );
            } catch (\DomainException $e) {
                copilot_error(400, 'ERR_INVALID_DOC_TYPE', $e->getMessage());
            } catch (CoPilotException $e) {
                $logger->error('W2: attach_and_extract pipeline failure', [
                    'exception' => $e,
                    'pid_hash'  => SourceListService::pidHash($pid),
                    'doc_id'    => $documentId,
                ]);
                copilot_error(503, 'ERR_PROVIDER_UNAVAILABLE', 'Extraction failed. Please retry.', true);
            } catch (\RuntimeException $e) {
                // QueryUtils + reflection-driven path resolution surface here.
                // Errors (TypeError, ParseError) propagate to the outer
                // \Throwable handler at the end of the try.
                $logger->error('W2: attach_and_extract unexpected error', [
                    'exception' => $e,
                    'pid_hash'  => SourceListService::pidHash($pid),
                    'doc_id'    => $documentId,
                ]);
                copilot_error(500, 'ERR_INTERNAL', 'An unexpected error occurred during extraction.');
            }
            break;

        default:
            copilot_error(400, 'ERR_UNKNOWN_ACTION', 'Unknown action');
    }
} catch (InvalidSessionException) {
    copilot_error(
        401,
        'ERR_INVALID_SESSION',
        'Co-pilot session expired. Please re-open the panel.',
        true,
        ['expired' => true]
    );
} catch (VerificationBlockedException $e) {
    copilot_error(
        422,
        'ERR_EVIDENCE_TOO_THIN',
        'Insufficient chart data to generate a safe briefing.',
        false,
        ['status' => $e->status->value]
    );
} catch (CoPilotException) {
    copilot_error(503, 'ERR_PROVIDER_UNAVAILABLE', 'Co-pilot service unavailable. Please try again.', true);
} catch (\Throwable $e) {
    $logger->error('ClinicalCoPilot AJAX unexpected error', [
        'exception' => $e,
        'action' => $action,
        'pid' => $pid,
        'user_id' => $userId,
    ]);
    copilot_error(500, 'ERR_INTERNAL', 'An unexpected error occurred.');
}
