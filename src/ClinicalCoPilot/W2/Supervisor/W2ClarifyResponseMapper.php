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

use OpenEMR\ClinicalCoPilot\W2\Synthesis\StarterChipArtifactPresenter;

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
        $artifact = $isScopeRefusal ? null : $result->synthesis->artifact;
        $answer = StarterChipArtifactPresenter::answerForArtifact($artifact) ?? $result->synthesis->briefingText;
        $artifactHasSourceChips = self::artifactHasSourceChips($artifact);
        $usedFallback = $result->synthesis->usedFallback && !$artifactHasSourceChips;
        $trustStatus = $isScopeRefusal
            ? 'Cannot answer'
            : ($usedFallback ? 'Limited information' : 'Cited evidence');
        $flags = $isScopeRefusal
            ? ['out_of_scope_refusal']
            : ($usedFallback ? ['limited_information'] : []);

        return [
            'answer' => $answer,
            'verification_status' => $isScopeRefusal
                ? 'cannot_answer'
                : ($usedFallback ? 'limited_information' : 'supported'),
            'suggested_patient_question' => null,
            'clinician_actions' => [],
            'prompt_version' => 'w2-dense-v1',
            'used_fallback' => $usedFallback,
            'confidence_signal' => [
                'score' => $isScopeRefusal ? 99 : ($usedFallback ? 40 : 85),
                'label' => $trustStatus,
                'rationale' => $isScopeRefusal
                    ? 'The question is outside the Clinical Co-Pilot chart-review scope.'
                    : ($usedFallback
                        ? 'W2 critic or retrieval guardrail downgraded this answer.'
                        : ($artifactHasSourceChips
                            ? 'Structured artifact rows include source-backed citation chips.'
                            : 'W2 answer was generated from the supervisor evidence bundle.')),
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
            'artifact' => $artifact,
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

    /**
     * @param array<string, mixed>|null $artifact
     */
    private static function artifactHasSourceChips(?array $artifact): bool
    {
        if (($artifact['type'] ?? null) !== 'latest_labs') {
            return false;
        }

        $rows = is_array($artifact['rows'] ?? null) ? $artifact['rows'] : [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $citation = is_array($row['citation'] ?? null) ? $row['citation'] : [];
            $sourceType = is_scalar($citation['source_type'] ?? null) ? (string) $citation['source_type'] : '';
            $sourceId = is_scalar($citation['source_id'] ?? null) ? (string) $citation['source_id'] : '';
            $documentId = is_scalar($citation['document_id'] ?? null) ? (string) $citation['document_id'] : '';
            if ($sourceType !== '' && ($sourceId !== '' || $documentId !== '')) {
                return true;
            }
        }

        return false;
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
            $sourceType = str_starts_with($sourceDoc, 'patient_fact') ? 'patient_fact' : 'guideline';
            $sourceId = self::sourceId($sourceDoc);
            $documentId = $sourceType === 'patient_fact' && ctype_digit($sourceId) ? $sourceId : '';
            $chunkId = $chunk['chunk_id'] ?? $chunk['id'] ?? null;
            $citationId = self::chunkString($chunk, 'page_or_section');
            if ($citationId === '') {
                $citationId = is_scalar($chunkId) ? (string) $chunkId : 'unknown';
            }

            $citations[] = [
                'id' => $citationId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'document_id' => $documentId,
                'page_or_section' => $pageOrSection,
                'field_or_chunk_id' => self::fieldOrChunkId($chunk, $chunkId, $citationId, $sourceType),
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

    /**
     * @param array<string, mixed> $chunk
     */
    private static function fieldOrChunkId(array $chunk, mixed $chunkId, string $citationId, string $sourceType): string
    {
        $explicitField = self::chunkString($chunk, 'field_or_chunk_id');
        if ($explicitField !== '') {
            return $explicitField;
        }
        if (
            $sourceType === 'chart'
            || $sourceType === 'patient_fact'
            || $sourceType === 'lab_pdf'
            || $sourceType === 'intake_form'
        ) {
            return $citationId;
        }
        if (is_scalar($chunkId) && (string) $chunkId !== '') {
            return 'chunk:' . (string) $chunkId;
        }

        return $citationId;
    }
}
