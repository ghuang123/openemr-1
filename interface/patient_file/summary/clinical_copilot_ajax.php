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

if (empty($_GET['site'])) {
    $_GET['site'] = 'default';
}

require_once('../../globals.php');

use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\ClinicalCoPilot\Cache\BriefingCache;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\PostVisit\PostVisitChartWriter;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Support\DiagnosticError;
use OpenEMR\ClinicalCoPilot\Support\LoggingSafetyGate;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\VisitCapture\TranscriptPersistenceService;
use Psr\Clock\ClockInterface;

header('Content-Type: application/json; charset=utf-8');

const COPILOT_MAX_CLARIFY_QUESTION_CHARS = 500;
const COPILOT_ALLOWED_REVIEW_STATUSES = ['accepted', 'edited', 'rejected'];

function copilot_error(int $code, string $errorCode, string $message, bool $retryable = false, array $extra = []): never
{
    http_response_code($code);
    echo json_encode(DiagnosticError::payload($code, $errorCode, $message, $retryable, $extra));
    exit;
}

function copilot_check_csrf(): void
{
    CsrfUtils::checkCsrfInput(INPUT_POST);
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
        $healthLogger->pushHandler(new StreamHandler('php://stderr', Logger::WARNING));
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
$pidForAuth = isset($_POST['pid']) && is_numeric($_POST['pid']) ? (int) $_POST['pid'] : 0;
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

$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$pid    = isset($_POST['pid']) && is_numeric($_POST['pid']) ? (int) $_POST['pid'] : 0;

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
$logger->pushHandler(new StreamHandler('php://stderr', Logger::WARNING));

$llmBaseUrl = (string) getenv('COPILOT_LLM_BASE_URL');
$llmModel   = (string) (getenv('COPILOT_MODEL') ?: '');
$apiKey     = (string) (getenv('OPENROUTER_API_KEY') ?: '');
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

// Token TTL: defaults to 900s (15 min) to cover typical primary-care visits.
// Tunable per environment via COPILOT_SESSION_TTL_SECONDS (clamped to a sane range).
$copilotTtl = (int) (getenv('COPILOT_SESSION_TTL_SECONDS') ?: 900);
if ($copilotTtl < 60 || $copilotTtl > 7200) {
    $copilotTtl = 900;
}

// Track 1 Phase 2.3: resolve the read-side evidence source via the factory.
// Pid is not yet known at boot for the briefing/clarify path; pass 0 as a
// placeholder — flag resolution is pid-independent in v1. The factory is
// also injected so CoPilotService can tag the active span with the
// PHI-clean closed-set openemr.copilot.evidence_source attribute.
$evidenceSourceFactory = new EvidenceSourceFactory($clock, $logger);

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
    llmClient:         new OpenRouterClient($apiKey, $logger, $llmModel, $llmBaseUrl),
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
            echo json_encode($service->getBriefing($token, $userId, $pid)->toArray());
            break;

        case 'clarify':
            $token    = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
            $question = trim(is_string($_POST['question'] ?? null) ? $_POST['question'] : '');
            if ($token === '' || $question === '') {
                copilot_error(400, 'ERR_MISSING_INPUT', 'Token and question are required');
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
            echo json_encode($service->clarify($token, $userId, $pid, $question)->toArray());
            break;

        // ── Session recording persistence ─────────────────────────────────

        case 'session_record_start':
            try {
                $workflowSessionId = is_string($_POST['workflow_session_id'] ?? null)
                    ? $_POST['workflow_session_id']
                    : '';
                $mode = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : 'persisted';
                $persistence = new TranscriptPersistenceService($logger);
                $sessionId = $persistence->startSession($pid, $userId, $workflowSessionId, $mode);
                if ($sessionId === null) {
                    echo json_encode(['ok' => false, 'error' => 'Failed to start recording session']);
                } else {
                    echo json_encode(['ok' => true, 'session_id' => $sessionId]);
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
                $persistence->recordEvent($sessionIdIn, $eventType, $content, $sourceTimestamp, $chunkSeq);
                echo json_encode(['ok' => true]);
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

                $persistence = new TranscriptPersistenceService($logger);
                $persistence->closeSession($sessionIdIn, $status);
                echo json_encode(['ok' => true]);
            } catch (\Throwable $e) {
                error_log('copilot session_record_close error: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'Internal error closing recording session']);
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
                $auditService = new \OpenEMR\ClinicalCoPilot\Audit\ChartWriteAuditService(
                    new \OpenEMR\Common\Crypto\CryptoGen()
                );
                $writerResult = (new PostVisitChartWriter($auditService))->commitProposalSet($proposalSet, $userId);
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
            try {
                // Track 1 Phase 2.4: post-visit path now uses the same
                // factory the briefing/clarify path uses. Both share the
                // single COPILOT_EVIDENCE_SOURCE flag.
                $postVisitAgent = new \OpenEMR\ClinicalCoPilot\PostVisit\PostVisitSummaryAgent(
                    evidenceAssembler: $evidenceSourceFactory->forPatient($pid),
                    llmClient: new OpenRouterClient($apiKey, $logger, $llmModel, $llmBaseUrl),
                    observability: LangfuseObservabilityFactory::createFromEnvironment($logger),
                    logger: $logger
                );
                $proposalSet = $postVisitAgent->summarizeVisit(
                    pid: $pid,
                    userId: $userId,
                    sessionId: $sessionId,
                    workflowSessionId: $workflowSessionId,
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
