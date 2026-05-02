<?php

/**
 * BriefingPrewarmTrigger — convenience entry point for legacy form
 * handlers that need to fire a post-save briefing pre-warm.
 *
 * Responsibilities:
 *   - Decide between async (PHP-FPM `fastcgi_finish_request`) and sync.
 *   - Assemble the BriefingPrewarmer with production dependencies.
 *   - Build the briefing-invocation closure that wraps CoPilotService.
 *   - Swallow every error so the host save flow is never affected.
 *
 * Async path: when `fastcgi_finish_request()` is available we flush the
 * response first, then run the prewarm in the same PHP-FPM worker after
 * the client has already received the saved-state dialog. This makes
 * the user-perceived latency identical to a flag-disabled save.
 *
 * Sync path: when fastcgi is not available (CLI runs, tests, alternative
 * SAPIs) we run the prewarm inline — the flag is the kill switch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Cache;

use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetAllocator;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenBudgetConfig;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Llm\OpenRouterClient;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseObservabilityFactory;
use OpenEMR\ClinicalCoPilot\Service\CoPilotService;
use OpenEMR\ClinicalCoPilot\Session\CoPilotSessionManager;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use Psr\Clock\ClockInterface;

final class BriefingPrewarmTrigger
{
    /**
     * Single static entry point — designed to be called from
     * `interface/forms/vitals/save.php` (and any other form handler that
     * commits patient state).
     *
     * Always returns void. Never throws. Honors the feature flag check at
     * the very first step so a `flag=0` deployment incurs zero cost.
     */
    public static function fire(int $userId, int $pid): void
    {
        try {
            if (!BriefingPrewarmer::flagEnabled()) {
                return;
            }
            if ($pid <= 0 || $userId <= 0) {
                return;
            }
            // Hand the client its response before doing the LLM work.
            // fastcgi_finish_request is only available on the FPM SAPI;
            // when absent, fall through and run synchronously.
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            self::runPrewarm($userId, $pid);
        } catch (\RuntimeException) {
            // Defense in depth: any failure in dependency wiring must not
            // surface to the caller. The trigger has no return value the
            // caller depends on. \RuntimeException covers OpenRouter
            // network failures, missing-config exceptions, and the bulk
            // of co-pilot internal exceptions; \Error / \ErrorException /
            // \LogicException all propagate (per ForbiddenCatchTypeRule —
            // they indicate programmer bugs, not transient runtime issues).
        }
    }

    private static function runPrewarm(int $userId, int $pid): void
    {
        $logger = new Logger('clinical_copilot_prewarm');
        $logger->pushHandler(new StreamHandler('php://stderr', Level::Warning));

        $llmBaseUrl = (string) getenv('COPILOT_LLM_BASE_URL');
        $llmModel   = (string) (getenv('COPILOT_MODEL') ?: '');
        $apiKey     = (string) (getenv('OPENROUTER_API_KEY') ?: '');
        $signingKey = (string) (getenv('COPILOT_SESSION_KEY') ?: '');

        if ($signingKey === '' || $apiKey === '') {
            // Fail-closed: no config => no prewarm. Same posture as the
            // REST controller, which surfaces 503 in the same case.
            return;
        }

        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            }
        };

        $observability         = LangfuseObservabilityFactory::createFromEnvironment($logger);
        $evidenceSourceFactory = new EvidenceSourceFactory($clock, $logger);
        $tokenBudgetAllocator  = new TokenBudgetAllocator(
            tokenCounter: new TokenCounter(),
            config: TokenBudgetConfig::fromEnvironment(),
            clock: $clock,
            logger: $logger,
        );

        $cache = new BriefingCache($logger);

        $service = new CoPilotService(
            sessionManager:    new CoPilotSessionManager($clock, $logger, $signingKey),
            evidenceAssembler: $evidenceSourceFactory->forPatient($pid),
            verificationLayer: new VerificationLayer($logger),
            llmClient:         new OpenRouterClient($apiKey, $logger, $llmModel, $llmBaseUrl),
            validator:         new PostGenerationValidator($logger),
            logger:            $logger,
            observability:     $observability,
            tokenBudgetAllocator: $tokenBudgetAllocator,
            cache:             $cache,
            evidenceSourceFactory: $evidenceSourceFactory,
        );

        $invoker = static function (int $userId, int $pid) use ($service): void {
            // Empty token => synthetic in-process session; CoPilotService
            // still enforces verification + cache + token-budget gates.
            $service->getBriefing('', $userId, $pid);
        };

        $prewarmer = new BriefingPrewarmer(
            cache:              $cache,
            appointmentChecker: new SqlUpcomingAppointmentChecker($logger),
            rateLimiter:        new SqlPrewarmRateLimiter($logger),
            observability:      $observability,
            logger:             $logger,
            briefingInvoker:    $invoker,
        );

        // Wrap the prewarm in its own root span so duration/triggered/success
        // attributes have an active span to attach to. The trigger runs
        // AFTER fastcgi_finish_request, so any in-flight HTTP-request span
        // is already closed by the time we get here.
        $observability->trace(
            'clinical_copilot.prewarm',
            static fn() => $prewarmer->prewarm($userId, $pid),
            ['openemr.copilot.request_type' => 'prewarm'],
            0,
        );
    }
}
