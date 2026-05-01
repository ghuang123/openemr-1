<?php

/**
 * Clinical Co-Pilot AJAX handler.
 *
 * Session-authenticated internal endpoint. Mirrors the REST controller's logic
 * but uses OpenEMR session credentials instead of OAuth2 Bearer tokens, making
 * it suitable for calls from within the patient chart UI.
 *
 * Actions (POST field `action`):
 *   session  — issue a short-lived co-pilot session token
 *   briefing — generate the pre-visit briefing
 *   clarify  — answer a same-session follow-up question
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
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Support\DiagnosticError;
use OpenEMR\ClinicalCoPilot\Support\LoggingSafetyGate;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use Psr\Clock\ClockInterface;

header('Content-Type: application/json; charset=utf-8');

const COPILOT_MAX_CLARIFY_QUESTION_CHARS = 500;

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

$service = new CoPilotService(
    sessionManager:    new CoPilotSessionManager($clock, $logger, $signingKey),
    evidenceAssembler: new EvidenceAssembler($clock, $logger),
    verificationLayer: new VerificationLayer($logger),
    llmClient:         new OpenRouterClient($apiKey, $logger, $llmModel, $llmBaseUrl),
    validator:         new PostGenerationValidator($logger),
    logger:            $logger,
    observability:     LangfuseObservabilityFactory::createFromEnvironment($logger),
    cache:             new BriefingCache($logger),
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
