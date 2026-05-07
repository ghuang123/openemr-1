<?php

/**
 * W2ClarifyResponseMapper - projects supervisor output to clarify JSON.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

final class W2ClarifyResponseMapper
{
    /**
     * @return array<string, mixed>
     */
    public static function fromSupervisorResult(
        SupervisorRunResult $result,
        ?string $traceId,
        float $latencyMs,
    ): array {
        $trustStatus = $result->synthesis->usedFallback ? 'Limited information' : 'Cited evidence';
        $flags = $result->synthesis->usedFallback ? ['limited_information'] : [];

        return [
            'answer' => $result->synthesis->briefingText,
            'verification_status' => $result->synthesis->usedFallback ? 'limited_information' : 'supported',
            'suggested_patient_question' => null,
            'clinician_actions' => [],
            'prompt_version' => 'w2-dense-v1',
            'used_fallback' => $result->synthesis->usedFallback,
            'confidence_signal' => [
                'score' => $result->synthesis->usedFallback ? 40 : 85,
                'label' => $trustStatus,
                'rationale' => $result->synthesis->usedFallback
                    ? 'W2 critic or retrieval guardrail downgraded this answer.'
                    : 'W2 answer was generated from the supervisor evidence bundle.',
                'definition_version' => 'w2-dense-v1',
                'source' => 'w2_supervisor',
            ],
            'trace_metadata' => [
                'input_tokens' => $result->synthesis->inputTokens,
                'output_tokens' => $result->synthesis->outputTokens,
                'total_tokens' => $result->synthesis->inputTokens + $result->synthesis->outputTokens,
                'latency_ms' => round($latencyMs, 2),
                'model_id' => $result->synthesis->modelId,
                'estimated_cost_usd' => self::costUsd($result),
                'trace_id' => $traceId,
                'request_type' => 'clarify_w2',
            ],
            'citations' => self::citations($result->retrieval),
            'trust_status' => $trustStatus,
            'flags' => $flags,
            'routing_decisions' => array_map(
                static fn (RoutingDecision $decision): string => $decision->name,
                $result->decisionPath(),
            ),
            'handoff_count' => count($result->handoffs),
            'latency_ms' => round($latencyMs, 2),
            'cost_usd' => self::costUsd($result),
        ];
    }

    private static function costUsd(SupervisorRunResult $result): float
    {
        $retrievalCost = $result->retrieval !== null ? $result->retrieval->costUsd : 0.0;
        return round($result->synthesis->costUsd + $retrievalCost, 6);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function citations(?EvidenceRetrievalBatch $retrieval): array
    {
        if ($retrieval === null) {
            return [];
        }

        $citations = [];
        foreach ($retrieval->chunks as $chunk) {
            $citationId = self::chunkString($chunk, 'page_or_section');
            if ($citationId === '') {
                $chunkId = $chunk['chunk_id'] ?? $chunk['id'] ?? null;
                $citationId = is_scalar($chunkId) ? (string) $chunkId : 'unknown';
            }

            $citations[] = [
                'id' => $citationId,
                'chunk_id' => $chunk['chunk_id'] ?? $chunk['id'] ?? null,
                'source_doc' => self::chunkString($chunk, 'source_doc'),
                'page_or_section' => self::chunkString($chunk, 'page_or_section'),
                'quote_or_value' => self::chunkString($chunk, 'rationale') !== ''
                    ? self::chunkString($chunk, 'rationale')
                    : self::chunkString($chunk, 'chunk_text'),
                'score' => is_numeric($chunk['score'] ?? null) ? (float) $chunk['score'] : null,
            ];
        }

        return $citations;
    }

    /**
     * @param array<string, mixed> $chunk
     */
    private static function chunkString(array $chunk, string $key): string
    {
        $value = $chunk[$key] ?? '';
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
