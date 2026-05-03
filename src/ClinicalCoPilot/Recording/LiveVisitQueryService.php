<?php

/**
 * LiveVisitQueryService — answers physician questions in real time during a visit
 * by driving a tool-calling loop over the patient chart.
 *
 * The LLM selects which chart domains to retrieve (via EvidenceToolExecutor),
 * iterates up to MAX_TOOL_ITERATIONS turns, and returns a structured answer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Llm\LiveQueryResponse;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Log\LoggerInterface;

final class LiveVisitQueryService
{
    public function __construct(
        private readonly AnthropicClient|FakeLlmClient $llmClient,
        private readonly EvidenceAssembler $evidenceAssembler,
        private readonly LoggerInterface $logger,
        private readonly ObservabilityServiceInterface $observability = new NullObservabilityService(),
    ) {}

    /**
     * Answers a physician's real-time question about a patient's chart.
     *
     * @throws \OpenEMR\ClinicalCoPilot\Exception\CoPilotException on LLM failure.
     */
    public function query(
        int $pid,
        string $question,
        string $sessionId = '',
        string $workflowSessionId = '',
    ): LiveQueryResponse
    {
        $messages = [
            ['role' => 'system', 'content' => PromptRegistry::getLiveQuerySystemPrompt()],
            ['role' => 'user',   'content' => $question],
        ];
        $tools    = PromptRegistry::getRetrievalToolDefinitions();
        $executor = new EvidenceToolExecutor($this->evidenceAssembler, $pid);

        $spanInit = [
            'openemr.copilot.request_type' => 'live_query',
            'gen_ai.system'                => 'anthropic',
            'gen_ai.operation.name'        => 'chat',
        ];
        if ($sessionId !== '') {
            $spanInit['openemr.copilot.session_id'] = $sessionId;
        }
        if ($workflowSessionId !== '') {
            $spanInit['openemr.copilot.workflow_session_id'] = $workflowSessionId;
            $spanInit['langfuse.session.id'] = $workflowSessionId;
        } elseif ($sessionId !== '') {
            $spanInit['langfuse.session.id'] = $sessionId;
        }

        /** @var LiveQueryResponse $response */
        $response = $this->observability->trace(
            'clinical_copilot.live_query',
            function () use ($messages, $tools, $executor): LiveQueryResponse {
                $resp = $this->llmClient->completeMultiTurn(
                    $messages,
                    $tools,
                    fn(string $name, array $input): string => $executor->execute($name, $input),
                );
                // Strip any date suffix (e.g. "-20250514") so the model ID matches the
                // Langfuse model config entry registered without the suffix.
                $langfuseModel = preg_replace('/-\d{8}$/', '', $resp->modelId) ?? $resp->modelId;
                $attrs = [
                    'gen_ai.request.model'           => $langfuseModel,
                    'gen_ai.response.model'          => $langfuseModel,
                    'gen_ai.usage.input_tokens'      => $resp->inputTokens,
                    'gen_ai.usage.output_tokens'     => $resp->outputTokens,
                    'gen_ai.usage.prompt_tokens'     => $resp->inputTokens,
                    'gen_ai.usage.completion_tokens' => $resp->outputTokens,
                    'gen_ai.usage.total_tokens'      => $resp->inputTokens + $resp->outputTokens,
                ];
                if ($resp->costUsd !== null) {
                    $attrs['gen_ai.usage.cost']                   = $resp->costUsd;
                    $attrs['openemr.copilot.estimated_cost_usd']  = $resp->costUsd;
                }
                $this->observability->setCurrentSpanAttributes($attrs);
                return $resp;
            },
            $spanInit,
            0,
        );

        return $response;
    }
}
