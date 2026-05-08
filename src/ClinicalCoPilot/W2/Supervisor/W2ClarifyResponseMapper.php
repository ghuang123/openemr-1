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
        $isScopeRefusal = in_array(RoutingDecision::REFUSE_OUT_OF_SCOPE, $result->decisionPath(), true);
        $trustStatus = $isScopeRefusal
            ? 'Cannot answer'
            : ($result->synthesis->usedFallback ? 'Limited information' : 'Cited evidence');
        $flags = $isScopeRefusal
            ? ['out_of_scope_refusal']
            : ($result->synthesis->usedFallback ? ['limited_information'] : []);

        return [
            'answer' => $result->synthesis->briefingText,
            'verification_status' => $isScopeRefusal
                ? 'cannot_answer'
                : ($result->synthesis->usedFallback ? 'limited_information' : 'supported'),
            'suggested_patient_question' => null,
            'clinician_actions' => [],
            'prompt_version' => 'w2-dense-v1',
            'used_fallback' => $result->synthesis->usedFallback,
            'confidence_signal' => [
                'score' => $isScopeRefusal ? 99 : ($result->synthesis->usedFallback ? 40 : 85),
                'label' => $trustStatus,
                'rationale' => $isScopeRefusal
                    ? 'The question is outside the Clinical Co-Pilot chart-review scope.'
                    : ($result->synthesis->usedFallback
                        ? 'W2 critic or retrieval guardrail downgraded this answer.'
                        : 'W2 answer was generated from the supervisor evidence bundle.'),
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
            'citations' => $isScopeRefusal ? [] : self::citations($result->retrieval),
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
            $sourceDoc = self::chunkString($chunk, 'source_doc');
            $pageOrSection = self::chunkString($chunk, 'page_or_section');
            $sourceType = str_starts_with($sourceDoc, 'patient_fact') ? 'chart' : 'guideline';
            $sourceId = self::sourceId($sourceDoc);
            $chunkId = $chunk['chunk_id'] ?? $chunk['id'] ?? null;
            $citationId = self::chunkString($chunk, 'page_or_section');
            if ($citationId === '') {
                $citationId = is_scalar($chunkId) ? (string) $chunkId : 'unknown';
            }

            $citations[] = [
                'id' => $citationId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'page_or_section' => $pageOrSection,
                'field_or_chunk_id' => self::fieldOrChunkId($chunkId, $citationId, $sourceType),
                'quote_or_value' => self::chunkString($chunk, 'rationale') !== ''
                    ? self::chunkString($chunk, 'rationale')
                    : self::chunkString($chunk, 'chunk_text'),
                'chunk_id' => $chunkId,
                'source_doc' => $sourceDoc,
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

    private static function sourceId(string $sourceDoc): string
    {
        if (str_starts_with($sourceDoc, 'patient_fact:')) {
            return substr($sourceDoc, strlen('patient_fact:'));
        }

        return $sourceDoc;
    }

    private static function fieldOrChunkId(mixed $chunkId, string $citationId, string $sourceType): string
    {
        if ($sourceType === 'chart') {
            return $citationId;
        }
        if (is_scalar($chunkId) && (string) $chunkId !== '') {
            return 'chunk:' . (string) $chunkId;
        }

        return $citationId;
    }
}
