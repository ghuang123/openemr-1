<?php

/**
 * CoPilotRestController — REST endpoint handler for the Clinical Co-Pilot.
 *
 * Exposes three endpoints:
 *   POST /api/copilot/session  — issue a short-lived co-pilot session token
 *   POST /api/copilot/briefing — generate a pre-visit briefing
 *   POST /api/copilot/clarify  — answer a same-session clarification question
 *
 * Authorization: all endpoints require a valid OpenEMR REST user session
 * (enforced by RestConfig::request_authorization_check before this controller
 * is reached). The co-pilot adds a second, narrower token layer for
 * patient-context binding.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Controller;

use OpenEMR\ClinicalCoPilot\Cache\BriefingCache;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Exception\InvalidSessionException;
use OpenEMR\ClinicalCoPilot\Exception\VerificationBlockedException;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Support\DiagnosticError;
use OpenEMR\ClinicalCoPilot\Support\LoggingSafetyGate;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\Common\Http\HttpRestRequest;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

final class CoPilotRestController
{
    private const MAX_CLARIFY_QUESTION_CHARS = 500;

    private ?CoPilotService $service = null;
    private ?string $bootError = null;

    public function __construct()
    {
        $clock      = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            }
        };

        $logger = new Logger('clinical_copilot');
        $logger->pushHandler(new StreamHandler('php://stderr', Logger::WARNING));

        $llmBaseUrl = (string) getenv('COPILOT_LLM_BASE_URL');
        $llmModel   = (string) (getenv('COPILOT_MODEL') ?: '');
        $apiKey     = (string) (getenv('OPENROUTER_API_KEY') ?: '');
        $signingKey = (string) (getenv('COPILOT_SESSION_KEY') ?: '');

        // Fail closed: COPILOT_SESSION_KEY must be explicitly configured.
        // Do not derive a fallback key from API credentials.
        if ($signingKey === '') {
            $this->bootError = 'COPILOT_SESSION_KEY environment variable is required.';
            return;
        }

        $loggingError = LoggingSafetyGate::check();
        if ($loggingError !== null) {
            $this->bootError = $loggingError;
            return;
        }

        // Resolve the evidence source via the Track 1 factory. The pid is not
        // known at controller boot; pass 0 as a placeholder — the factory's
        // resolution is flag-driven and pid-independent in v1. The factory is
        // held by the service for span-attribute tagging on each request.
        $evidenceSourceFactory = new EvidenceSourceFactory($clock, $logger);

        // Track 7 #1 Phase 2.1: deterministic chart-context token budget
        // allocator. Single-tenant; reads COPILOT_CHART_TOKEN_BUDGET once.
        $tokenBudgetAllocator = new TokenBudgetAllocator(
            tokenCounter: new TokenCounter(),
            config: TokenBudgetConfig::fromEnvironment(),
            clock: $clock,
            logger: $logger,
        );

        $this->service = new CoPilotService(
            sessionManager:    new CoPilotSessionManager($clock, $logger, $signingKey),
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
    }

    /**
     * POST /api/copilot/session
     * Issues a co-pilot session token for the authenticated user and the given pid.
     *
     * @param array<string, mixed> $data  JSON-decoded request body.
     */
    public function postSession(array $data, HttpRestRequest $request): mixed
    {
        if ($error = $this->bootErrorResponse()) {
            return $error;
        }

        $userId = $request->getRequestUserId();
        if (!is_int($userId) || $userId <= 0) {
            return $this->errorResponse(401, 'ERR_AUTH_REQUIRED', 'Authenticated user context required');
        }

        $pid = isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : null;
        if ($pid === null || $pid <= 0) {
            return $this->errorResponse(400, 'ERR_INVALID_PID', 'A positive integer pid is required');
        }

        try {
            $response = $this->service?->issueSession($userId, $pid);
            if ($response === null) {
                return $this->errorResponse(503, 'ERR_CONFIG_MISSING', 'Co-pilot is not configured.');
            }
            return $response->toArray();
        } catch (\Throwable $e) {
            return $this->errorResponse(500, 'ERR_INTERNAL', 'Failed to issue session');
        }
    }

    /**
     * POST /api/copilot/briefing
     * Generates a pre-visit briefing for the authenticated user and pid.
     *
     * @param array<string, mixed> $data
     */
    public function postBriefing(array $data, HttpRestRequest $request): mixed
    {
        if ($error = $this->bootErrorResponse()) {
            return $error;
        }

        $userId = $request->getRequestUserId();
        if (!is_int($userId) || $userId <= 0) {
            return $this->errorResponse(401, 'ERR_AUTH_REQUIRED', 'Authenticated user context required');
        }

        $pid   = isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : null;
        $token = isset($data['token']) && is_string($data['token']) ? $data['token'] : '';

        if ($pid === null || $pid <= 0) {
            return $this->errorResponse(400, 'ERR_INVALID_PID', 'A positive integer pid is required');
        }
        if ($token === '') {
            return $this->errorResponse(400, 'ERR_MISSING_TOKEN', 'A co-pilot session token is required');
        }

        try {
            $response = $this->service?->getBriefing($token, $userId, $pid);
            if ($response === null) {
                return $this->errorResponse(503, 'ERR_CONFIG_MISSING', 'Co-pilot is not configured.');
            }
            return $response->toArray();
        } catch (InvalidSessionException $e) {
            return $this->errorResponse(401, 'ERR_INVALID_SESSION', 'Invalid or expired co-pilot session token', true);
        } catch (VerificationBlockedException $e) {
            return $this->errorResponse(
                422,
                'ERR_EVIDENCE_TOO_THIN',
                'Insufficient chart evidence: ' . $e->status->value,
                false,
                ['status' => $e->status->value]
            );
        } catch (CoPilotException $e) {
            return $this->errorResponse(503, 'ERR_PROVIDER_UNAVAILABLE', 'Briefing generation failed; please try again', true);
        } catch (\Throwable $e) {
            return $this->errorResponse(500, 'ERR_INTERNAL', 'Unexpected error during briefing');
        }
    }

    /**
     * POST /api/copilot/clarify
     * Answers a same-session clarification question about a flagged chart item.
     *
     * @param array<string, mixed> $data
     */
    public function postClarify(array $data, HttpRestRequest $request): mixed
    {
        if ($error = $this->bootErrorResponse()) {
            return $error;
        }

        $userId = $request->getRequestUserId();
        if (!is_int($userId) || $userId <= 0) {
            return $this->errorResponse(401, 'ERR_AUTH_REQUIRED', 'Authenticated user context required');
        }

        $pid      = isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : null;
        $token    = isset($data['token']) && is_string($data['token']) ? $data['token'] : '';
        $question = isset($data['question']) && is_string($data['question']) ? trim($data['question']) : null;

        if ($pid === null || $pid <= 0) {
            return $this->errorResponse(400, 'ERR_INVALID_PID', 'A positive integer pid is required');
        }
        if ($token === '') {
            return $this->errorResponse(400, 'ERR_MISSING_TOKEN', 'A co-pilot session token is required');
        }
        if ($question === null || $question === '') {
            return $this->errorResponse(400, 'ERR_MISSING_QUESTION', 'A clarification question is required');
        }
        if (mb_strlen($question) > self::MAX_CLARIFY_QUESTION_CHARS) {
            return $this->errorResponse(
                400,
                'ERR_QUESTION_TOO_LONG',
                'Clarification questions must be 500 characters or fewer.',
                false,
                ['max_question_chars' => self::MAX_CLARIFY_QUESTION_CHARS]
            );
        }

        try {
            $response = $this->service?->clarify($token, $userId, $pid, $question);
            if ($response === null) {
                return $this->errorResponse(503, 'ERR_CONFIG_MISSING', 'Co-pilot is not configured.');
            }
            return $response->toArray();
        } catch (InvalidSessionException $e) {
            return $this->errorResponse(401, 'ERR_INVALID_SESSION', 'Invalid or expired co-pilot session token', true);
        } catch (CoPilotException $e) {
            return $this->errorResponse(503, 'ERR_PROVIDER_UNAVAILABLE', 'Clarification failed; please try again', true);
        } catch (\Throwable $e) {
            return $this->errorResponse(500, 'ERR_INTERNAL', 'Unexpected error during clarification');
        }
    }

    private function bootErrorResponse(): ?JsonResponse
    {
        if ($this->bootError === null) {
            return null;
        }

        return $this->errorResponse(
            503,
            'ERR_CONFIG_MISSING',
            'Co-pilot is not configured: ' . $this->bootError
        );
    }

    /**
     * @param array<string, mixed> $details
     */
    private function errorResponse(
        int $code,
        string $errorCode,
        string $message,
        bool $retryable = false,
        array $details = [],
    ): JsonResponse {
        return new JsonResponse(
            DiagnosticError::payload($code, $errorCode, $message, $retryable, $details),
            $code
        );
    }
}
