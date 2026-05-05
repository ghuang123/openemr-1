<?php

/**
 * PostVisitSummaryAgent — generates post-visit ProposalSet output.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\PostVisit;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\PostVisit\PromptTemplates\PostVisitSummaryPrompt;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

// Not `final` so the in-suite TestablePostVisitSummaryAgent can override
// protected hooks (callLlm, fetchTranscript, fetchChartContext) for testing.
class PostVisitSummaryAgent
{
    /**
     * Resolves the closed-set evidence-source tag value for span attribution.
     * Mirrors EvidenceSourceFactory's logic so the post-visit span emits the
     * same `{sql, fhir}` enum the briefing/clarify spans use, even though this
     * agent does not hold a factory instance.
     *
     * @return 'sql'|'fhir'
     */
    private static function resolveEvidenceSourceFlag(): string
    {
        $env = getenv('COPILOT_EVIDENCE_SOURCE');
        if ($env === 'fhir') {
            return 'fhir';
        }
        return 'sql';
    }

    public function __construct(
        // Parameter name retained as $evidenceAssembler for named-arg
        // compatibility — every existing caller uses `evidenceAssembler:`.
        // Type widened from EvidenceAssembler to EvidenceSourceInterface in
        // Track 1 Phase 2.4. Renaming would break call sites; type widening
        // is non-breaking.
        private readonly EvidenceSourceInterface $evidenceAssembler,
        private readonly AnthropicClient|FakeLlmClient $llmClient,
        private readonly ObservabilityServiceInterface $observability,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param list<array{kind: string, text: string, quote: string, review_status: string, edited_text: ?string}> $acceptedInsights
     * @return array<string, mixed>
     */
    public function summarizeVisit(
        int $pid,
        int $userId,
        string $sessionId,
        string $workflowSessionId,
        array $acceptedInsights = [],
    ): array {
        try {
            $safeWorkflowSessionId = $this->normalizeWorkflowSessionId($workflowSessionId, $sessionId, $pid, $userId);
            return $this->observability->trace(
                'clinical_copilot.post_visit.summarize',
                function () use ($pid, $userId, $sessionId, $safeWorkflowSessionId, $acceptedInsights): array {
                    $generatedAt = gmdate('Y-m-d\TH:i:s\Z');
                    $traceId = $this->observability->currentTraceId() ?? $this->randomHex32();

                    $transcript = $this->observability->trace(
                        'clinical_copilot.post_visit.transcript.fetch',
                        fn(): string => $this->fetchTranscript($sessionId),
                        ['openemr.copilot.request_type' => 'post_visit_summary'],
                    );

                    if (trim($transcript) === '') {
                        $empty = $this->buildEmptyProposalSet(
                            $traceId,
                            $safeWorkflowSessionId,
                            $pid,
                            $userId,
                            $generatedAt,
                            'Visit transcript is empty or non-clinical; no chart update proposals generated.',
                        );
                        $this->observability->setCurrentSpanAttributes([
                            'openemr.copilot.request_type' => 'post_visit_summary',
                            'openemr.copilot.proposal_count' => 0,
                            'openemr.copilot.proposal_categories' => '',
                        ]);
                        return $empty;
                    }

                    $chartContext = $this->observability->trace(
                        'clinical_copilot.post_visit.evidence.assemble',
                        fn(): string => $this->buildChartContext($pid),
                        ['openemr.copilot.request_type' => 'post_visit_summary'],
                    );

                    $messages = PostVisitSummaryPrompt::build([
                        'chart_context'                => $chartContext,
                        'briefing_suggested_questions' => [],
                        'visit_transcript'             => $transcript,
                        'date_today'                   => gmdate('Y-m-d'),
                        'accepted_insights'            => $acceptedInsights,
                    ]);
                    $llmResponse = $this->observability->trace(
                        'clinical_copilot.post_visit.llm.complete',
                        function () use ($messages): LlmResponse {
                            $resp = $this->llmClient->complete($messages);
                            // Set gen_ai.* token/model attributes on THIS span so Langfuse
                            // classifies it as a GENERATION and infers cost correctly.
                            // Must be inside the callback — the span is closed when trace() returns.
                            $costUsd = $resp->costUsd ?? 0.0;
                            $langfuseModel = preg_replace('/-\d{8}$/', '', str_replace('.', '-', $resp->modelId))
                                ?? str_replace('.', '-', $resp->modelId);
                            $this->observability->setCurrentSpanAttributes([
                                'gen_ai.request.model'           => $langfuseModel,
                                'gen_ai.response.model'          => $langfuseModel,
                                'gen_ai.usage.input_tokens'      => $resp->inputTokens,
                                'gen_ai.usage.output_tokens'     => $resp->outputTokens,
                                'gen_ai.usage.prompt_tokens'     => $resp->inputTokens,
                                'gen_ai.usage.completion_tokens' => $resp->outputTokens,
                                'gen_ai.usage.total_tokens'      => $resp->inputTokens + $resp->outputTokens,
                                'openemr.copilot.estimated_cost_usd' => $costUsd,
                                'gen_ai.usage.cost' => $costUsd,
                            ]);
                            return $resp;
                        },
                        [
                            'openemr.copilot.request_type' => 'post_visit_summary',
                            'gen_ai.system'                => 'anthropic',
                            'gen_ai.operation.name'        => 'chat',
                        ],
                    );

                    $proposalSet = $this->decodeAndNormalize($llmResponse->text, $traceId, $safeWorkflowSessionId, $pid, $userId, $generatedAt);
                    if ($proposalSet === null) {
                        $this->observability->addEvent('clinical_copilot.post_visit.schema_violation', [
                            'openemr.copilot.request_type' => 'post_visit_summary',
                        ]);
                        $messages[] = [
                            'role' => 'user',
                            'content' => 'Previous output was invalid. Return strict JSON only for ProposalSet schema 1.0.0. No extra keys. No markdown. No prose.',
                        ];
                        $retryResponse = $this->observability->trace(
                            'clinical_copilot.post_visit.llm.retry',
                            function () use ($messages): LlmResponse {
                                $resp = $this->llmClient->complete($messages);
                                // Set gen_ai.* token/model attributes on THIS retry span so
                                // Langfuse can attribute cost to the retry generation as well.
                                $costUsd = $resp->costUsd ?? 0.0;
                                $langfuseModel = preg_replace('/-\d{8}$/', '', str_replace('.', '-', $resp->modelId))
                                    ?? str_replace('.', '-', $resp->modelId);
                                $this->observability->setCurrentSpanAttributes([
                                    'gen_ai.request.model'           => $langfuseModel,
                                    'gen_ai.response.model'          => $langfuseModel,
                                    'gen_ai.usage.input_tokens'      => $resp->inputTokens,
                                    'gen_ai.usage.output_tokens'     => $resp->outputTokens,
                                    'gen_ai.usage.prompt_tokens'     => $resp->inputTokens,
                                    'gen_ai.usage.completion_tokens' => $resp->outputTokens,
                                    'gen_ai.usage.total_tokens'      => $resp->inputTokens + $resp->outputTokens,
                                    'openemr.copilot.estimated_cost_usd' => $costUsd,
                                    'gen_ai.usage.cost' => $costUsd,
                                ]);
                                return $resp;
                            },
                            [
                                'openemr.copilot.request_type' => 'post_visit_summary',
                                'gen_ai.system' => 'anthropic',
                            ],
                        );
                        $proposalSet = $this->decodeAndNormalize($retryResponse->text, $traceId, $safeWorkflowSessionId, $pid, $userId, $generatedAt);
                        if ($proposalSet === null) {
                            $proposalSet = $this->buildEmptyProposalSet(
                                $traceId,
                                $safeWorkflowSessionId,
                                $pid,
                                $userId,
                                $generatedAt,
                                'Structured proposal generation failed; returning deterministic empty proposal set.',
                            );
                        }
                        $llmResponse = $retryResponse;
                    }

                    $proposalCount = count($proposalSet['proposals']);
                    $categories = [];
                    foreach ($proposalSet['proposals'] as $proposal) {
                        if (is_array($proposal) && is_string($proposal['category'] ?? null)) {
                            $categories[] = $proposal['category'];
                        }
                    }
                    $categories = array_values(array_unique($categories));
                    // Set proposal-level and evidence-source metadata on the outer
                    // span. The gen_ai token/model attributes are set inside each
                    // LLM sub-span callback so Langfuse reads them from an open span.
                    $this->observability->setCurrentSpanAttributes([
                        'openemr.copilot.request_type' => 'post_visit_summary',
                        'openemr.copilot.proposal_count' => $proposalCount,
                        'openemr.copilot.proposal_categories' => implode(',', $categories),
                        'langfuse.user.id'                    => (string) $userId,
                        // PHI-clean closed-set tag from the Track 1 read flag.
                        // Mirrors EvidenceSourceFactory's resolution so the
                        // post-visit span ties back to the same {sql, fhir}
                        // enum the briefing/clarify spans use.
                        'openemr.copilot.evidence_source' => self::resolveEvidenceSourceFlag(),
                    ]);

                    return $proposalSet;
                },
                [
                    'openemr.copilot.request_type' => 'post_visit_summary',
                    'openemr.copilot.session_id' => $sessionId,
                    'openemr.copilot.workflow_session_id' => $safeWorkflowSessionId,
                    'langfuse.session.id' => $safeWorkflowSessionId,
                ]
            );
        } catch (\Throwable $e) {
            $this->logger->error('PostVisitSummaryAgent: summarize failed', ['exception' => $e]);
            return $this->buildEmptyProposalSet(
                $this->observability->currentTraceId() ?? $this->randomHex32(),
                $this->normalizeWorkflowSessionId($workflowSessionId, $sessionId, $pid, $userId),
                $pid,
                $userId,
                gmdate('Y-m-d\TH:i:s\Z'),
                'Post-visit summary unavailable due to internal error; returning deterministic fallback.',
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeAndNormalize(
        string $llmText,
        string $traceId,
        string $workflowSessionId,
        int $pid,
        int $userId,
        string $generatedAtUtc,
    ): ?array {
        $decoded = json_decode(trim($llmText), true);
        if (!is_array($decoded)) {
            return null;
        }
        if (!is_array($decoded['proposals'] ?? null)) {
            return null;
        }
        if (!is_string($decoded['summary_text'] ?? null)) {
            return null;
        }

        $proposals = [];
        foreach ($decoded['proposals'] as $proposal) {
            if (!is_array($proposal)) {
                return null;
            }
            $normalized = $this->normalizeProposal($proposal);
            if ($normalized === null) {
                return null;
            }
            $proposals[] = $normalized;
        }

        $encounterId = null;
        if ($this->containsVitalProposal($proposals)) {
            $encounterId = $this->latestEncounterId($pid);
        }

        return [
            'schema_version' => '1.0.0',
            'trace_id' => $traceId,
            'workflow_session_id' => $workflowSessionId,
            'patient_pid' => $pid,
            'encounter_id' => $encounterId,
            'user_id' => $userId,
            'generated_at_utc' => $generatedAtUtc,
            'summary_text' => mb_substr(trim($decoded['summary_text']), 0, 400),
            'proposals' => $proposals,
        ];
    }

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>|null
     */
    private function normalizeProposal(array $proposal): ?array
    {
        $category = is_string($proposal['category'] ?? null) ? $proposal['category'] : null;
        $operation = is_string($proposal['operation'] ?? null) ? $proposal['operation'] : null;
        $rationale = is_string($proposal['rationale'] ?? null) ? trim($proposal['rationale']) : '';
        $evidenceQuote = is_string($proposal['evidence_quote'] ?? null) ? trim($proposal['evidence_quote']) : '';
        $fields = is_array($proposal['fields'] ?? null) ? $proposal['fields'] : null;

        if (!in_array($category, ['medication', 'problem', 'allergy', 'vital'], true)) {
            return null;
        }
        if (!in_array($operation, ['add', 'modify', 'discontinue'], true)) {
            return null;
        }
        if ($rationale === '' || mb_strlen($rationale) > 200) {
            return null;
        }
        if ($evidenceQuote === '' || mb_strlen($evidenceQuote) > 300) {
            return null;
        }
        if ($fields === null) {
            return null;
        }

        if ($category === 'vital') {
            $allowed = ['bps', 'bpd', 'weight', 'temperature', 'pulse', 'measurement_at_utc'];
            foreach ($fields as $fieldName => $_) {
                if (!in_array((string) $fieldName, $allowed, true)) {
                    return null;
                }
            }
            $hasAnyVital = false;
            foreach (['bps', 'bpd', 'weight', 'temperature', 'pulse'] as $vitalField) {
                if (array_key_exists($vitalField, $fields) && $fields[$vitalField] !== null && $fields[$vitalField] !== '') {
                    $hasAnyVital = true;
                    break;
                }
            }
            if (!$hasAnyVital) {
                return null;
            }
        }

        return [
            'proposal_id' => $this->newUuidV4(),
            'category' => $category,
            'operation' => $operation,
            'rationale' => $rationale,
            'evidence_quote' => $evidenceQuote,
            'fields' => $fields,
            'review_status' => 'pending',
            'doctor_edited_fields' => null,
            'doctor_review_at_utc' => null,
            'chart_write_status' => null,
            'chart_write_external_id' => null,
            'chart_write_error' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function fetchTranscriptRows(string $sessionId): array
    {
        // event_type list mirrors TranscriptPersistenceService::getConcatenatedTranscript
        // — keep these in sync when adding new transcript-bearing event types.
        $sql = "SELECT event_type, content
                FROM copilot_transcript_event
                WHERE session_id = ?
                  AND event_type IN ('final', 'injected_test', 'audio_chunk_transcribed', 'transcript_correction')
                ORDER BY source_timestamp_utc ASC, chunk_seq ASC, id ASC";
        return QueryUtils::fetchRecords($sql, [$sessionId], noLog: true);
    }

    protected function fetchTranscript(string $sessionId): string
    {
        try {
            $rows = $this->fetchTranscriptRows($sessionId);
        } catch (\Throwable $e) {
            $this->logger->warning('PostVisitSummaryAgent: transcript fetch failed', ['exception' => $e]);
            return '';
        }

        // Voice-scribe persists transcript rows encrypted via CryptoGen. Use
        // decryptFromDatabase which is a passthrough for plaintext rows
        // (older sessions, eval-injected rows) and only decrypts when the
        // value carries the encryption prefix.
        $crypto = new \OpenEMR\Common\Crypto\CryptoGen();

        // A transcript_correction event is a full replacement — last one wins.
        $lastCorrection = null;
        foreach ($rows as $row) {
            if (($row['event_type'] ?? '') === 'transcript_correction') {
                $raw = is_string($row['content'] ?? null) ? $row['content'] : '';
                if ($raw === '') { continue; }
                try {
                    $content = trim($crypto->decryptFromDatabase($raw));
                } catch (\Throwable $e) {
                    $this->logger->warning('PostVisitSummaryAgent: transcript row decrypt failed', ['exception' => $e]);
                    $content = trim($raw);
                }
                if ($content !== '') {
                    $lastCorrection = $content;
                }
            }
        }
        if ($lastCorrection !== null) {
            return $lastCorrection;
        }
        // Fall through to concatenate STT chunks below...

        $parts = [];
        foreach ($rows as $row) {
            $raw = is_string($row['content'] ?? null) ? $row['content'] : '';
            if ($raw === '') {
                continue;
            }
            try {
                $content = trim($crypto->decryptFromDatabase($raw));
            } catch (\Throwable $e) {
                $this->logger->warning('PostVisitSummaryAgent: transcript row decrypt failed', ['exception' => $e]);
                $content = trim($raw);
            }
            if ($content !== '') {
                $parts[] = $content;
            }
        }

        return implode("\n", $parts);
    }

    protected function buildChartContext(int $pid): string
    {
        $evidence = $this->evidenceAssembler->assemble($pid);
        $json = json_encode($evidence, JSON_PRETTY_PRINT);
        return is_string($json) ? $json : '{}';
    }

    /**
     * @param list<array<string, mixed>> $proposals
     */
    private function containsVitalProposal(array $proposals): bool
    {
        foreach ($proposals as $proposal) {
            if (($proposal['category'] ?? null) === 'vital') {
                return true;
            }
        }
        return false;
    }

    protected function latestEncounterId(int $pid): ?int
    {
        try {
            $rows = QueryUtils::fetchRecords(
                'SELECT id FROM form_encounter WHERE pid = ? ORDER BY date DESC, id DESC LIMIT 1',
                [$pid],
                noLog: true
            );
        } catch (\Throwable $e) {
            $this->logger->warning('PostVisitSummaryAgent: encounter lookup failed', ['exception' => $e]);
            return null;
        }

        if ($rows === [] || !isset($rows[0]['id']) || !is_numeric($rows[0]['id'])) {
            return null;
        }
        return (int) $rows[0]['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEmptyProposalSet(
        string $traceId,
        string $workflowSessionId,
        int $pid,
        int $userId,
        string $generatedAtUtc,
        string $summaryText,
    ): array {
        return [
            'schema_version' => '1.0.0',
            'trace_id' => $traceId,
            'workflow_session_id' => $workflowSessionId,
            'patient_pid' => $pid,
            'encounter_id' => null,
            'user_id' => $userId,
            'generated_at_utc' => $generatedAtUtc,
            'summary_text' => mb_substr($summaryText, 0, 400),
            'proposals' => [],
        ];
    }

    private function normalizeWorkflowSessionId(string $workflowSessionId, string $sessionId, int $pid, int $userId): string
    {
        $candidate = strtolower(trim($workflowSessionId));
        if (preg_match('/^[a-f0-9]{32}$/', $candidate) === 1) {
            return $candidate;
        }
        return substr(hash('sha256', $sessionId . '|' . $pid . '|' . $userId), 0, 32);
    }

    private function randomHex32(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function newUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    private function estimateCostUsd(string $modelId, int $totalTokens): ?float
    {
        if ($totalTokens <= 0 || str_ends_with($modelId, ':free')) {
            return 0.0;
        }
        return null;
    }
}
