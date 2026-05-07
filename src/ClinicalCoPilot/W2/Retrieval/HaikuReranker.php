<?php

/**
 * HaikuReranker — cross-encoder rerank over BM25 candidates using Haiku.
 *
 * Single Haiku 4.5 call for the entire candidate set: we batch the top-N
 * BM25 candidates into one prompt, ask the model to score each chunk
 * 0–10 against the query with a one-line rationale, then return the
 * top-K rescored results.
 *
 * Why a cross-encoder rerank: BM25 is fast but lexical only — "diabetes
 * A1c" matches an ADA chunk on lexical overlap; a Haiku-as-cross-encoder
 * call jointly attends to the query and chunk and disambiguates between
 * semantically similar topics (e.g., "what's the A1c target for type 2"
 * vs. "screening cadence for prediabetes"). The rationale doubles as the
 * citation `quote_or_value` per W2_ARCHITECTURE §6.
 *
 * Latency target: <1.5s. Cost: ~$0.011 per call at Haiku 4.5 pricing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\LlmResponse;
use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class HaikuReranker
{
    public const PROMPT_VERSION = 'v1.0';

    private const TOOL_NAME = 'submit_reranked_scores';

    private const RERANK_SYSTEM_PROMPT =
        "You are a clinical evidence reranker. Given a clinical question and a set of\n"
        . "candidate guideline excerpts, score each excerpt's relevance to the question on\n"
        . "a 0-10 scale (10 = directly answers; 0 = unrelated). Provide a one-sentence\n"
        . "rationale per chunk explaining the score. Be precise and conservative — prefer\n"
        . "low scores when relevance is only weakly suggested.";

    public function __construct(
        private readonly RerankerLlmClient $llm,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ObservabilityServiceInterface $observability = new NullObservabilityService(),
    ) {
    }

    /**
     * Reranks the given candidates and returns the top-K by Haiku score.
     *
     * Invariants:
     *   - Empty candidate list → returns [] without an LLM call.
     *   - $topK <= 0 → returns [] without an LLM call.
     *   - $topK >= count(candidates) → returns all candidates reranked.
     *
     * @param list<RetrievalResult> $candidates
     * @return list<RetrievalResult>
     * @throws CoPilotException on LLM error or malformed structured output.
     */
    public function rerank(string $query, array $candidates, int $topK): array
    {
        if (count($candidates) === 0 || $topK <= 0 || trim($query) === '') {
            return [];
        }

        $messages = [
            ['role' => 'system', 'content' => self::RERANK_SYSTEM_PROMPT],
            ['role' => 'user',   'content' => $this->buildUserPrompt($query, $candidates)],
        ];

        $schema = self::responseSchema();

        try {
            $response = $this->llm->complete($messages, $schema);
        } catch (\Throwable $e) {
            // Wrap with a generic message — never surface raw LLM errors to callers.
            $this->logger->error('HaikuReranker: LLM call failed', [
                'candidate_count' => count($candidates),
                'exception'       => $e,
            ]);
            throw new CoPilotException('HaikuReranker: rerank LLM call failed', 0, $e);
        }

        $scored = $this->parseStructuredResponse($response, $candidates);

        usort($scored, static fn (RetrievalResult $a, RetrievalResult $b) => $b->score <=> $a->score);

        $this->logger->info('HaikuReranker: rerank completed', [
            'candidate_count' => count($candidates),
            'returned_count'  => min($topK, count($scored)),
            'model'           => $response->modelId,
            'input_tokens'    => $response->inputTokens,
            'output_tokens'   => $response->outputTokens,
            'latency_ms'      => round($response->latencyMs, 1),
            'cost_usd'        => $response->costUsd !== null ? round($response->costUsd, 6) : null,
        ]);

        $top = array_slice($scored, 0, min($topK, count($scored)));
        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.w2.retrieval.rerank_top_k' => count($top),
            'openemr.copilot.w2.retrieval.top_chunks'   => self::topChunkAttributes($top),
            'gen_ai.usage.cost'                         => $response->costUsd !== null
                ? round($response->costUsd, 8)
                : null,
        ]);

        return $top;
    }

    /**
     * @param list<RetrievalResult> $candidates
     */
    private function buildUserPrompt(string $query, array $candidates): string
    {
        $lines = [
            'CLINICAL QUESTION:',
            trim($query),
            '',
            'CANDIDATE EXCERPTS:',
        ];

        foreach ($candidates as $cand) {
            $lines[] = sprintf(
                '--- chunk_id=%d source=%s loc=%s ---',
                $cand->chunkId,
                $cand->sourceDoc,
                $cand->pageOrSection,
            );
            $lines[] = trim($cand->chunkText);
            $lines[] = '';
        }

        $lines[] = 'Submit your scores by calling the submit_reranked_scores tool. '
            . 'Include every chunk_id you saw above; do not invent new ids.';

        return implode("\n", $lines);
    }

    /**
     * @param list<RetrievalResult> $originals
     * @return list<RetrievalResult>
     * @throws CoPilotException
     */
    private function parseStructuredResponse(LlmResponse $response, array $originals): array
    {
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($response->text, true);
        if (!is_array($decoded)) {
            throw new CoPilotException('HaikuReranker: model output was not JSON');
        }

        $scoresField = $decoded['scores'] ?? null;
        if (!is_array($scoresField)) {
            throw new CoPilotException('HaikuReranker: model output missing "scores" array');
        }

        // Index originals by chunk_id for O(1) lookup.
        $byId = [];
        foreach ($originals as $cand) {
            $byId[$cand->chunkId] = $cand;
        }

        $rescored = [];
        foreach ($scoresField as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $chunkId = $entry['chunk_id'] ?? null;
            $score   = $entry['score']    ?? null;
            $reason  = $entry['rationale'] ?? '';

            if (!is_int($chunkId) || !is_numeric($score)) {
                continue;
            }
            if (!isset($byId[$chunkId])) {
                // Hallucinated chunk_id — drop it. The instruction tells the
                // model not to invent ids; if it does, we refuse to forward.
                continue;
            }

            $rationale = is_string($reason) ? trim($reason) : '';
            $rescored[] = $byId[$chunkId]->withScoreAndRationale((float) $score, $rationale);
        }

        if (count($rescored) === 0) {
            throw new CoPilotException('HaikuReranker: no valid scored entries returned');
        }

        return $rescored;
    }

    /**
     * @param list<RetrievalResult> $results
     * @return list<array{
     *     chunk_id: int,
     *     bm25_score: ?float,
     *     dense_score: ?float,
     *     fusion_rank: ?int,
     *     fusion_score: ?float,
     *     rerank_score: float,
     *     rationale_present: bool,
     *     final_rank: int
     * }>
     */
    private static function topChunkAttributes(array $results): array
    {
        $attributes = [];
        foreach ($results as $idx => $result) {
            $attributes[] = [
                'chunk_id'          => $result->chunkId,
                'bm25_score'        => $result->bm25Score,
                'dense_score'       => $result->denseScore,
                'fusion_rank'       => $result->fusionRank,
                'fusion_score'      => $result->fusionScore,
                'rerank_score'      => $result->score,
                'rationale_present' => trim($result->rationale) !== '',
                'final_rank'        => $idx + 1,
            ];
        }

        return $attributes;
    }

    /**
     * @return array{name: string, strict: bool, schema: array<string, mixed>}
     */
    public static function responseSchema(): array
    {
        return [
            'name'   => self::TOOL_NAME,
            'strict' => true,
            'schema' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['scores'],
                'properties'           => [
                    'scores' => [
                        'type'  => 'array',
                        'items' => [
                            'type'                 => 'object',
                            'additionalProperties' => false,
                            'required'             => ['chunk_id', 'score', 'rationale'],
                            'properties'           => [
                                'chunk_id'  => ['type' => 'integer'],
                                'score'     => [
                                    'type'    => 'number',
                                    'minimum' => 0,
                                    'maximum' => 10,
                                ],
                                'rationale' => [
                                    'type'      => 'string',
                                    'maxLength' => 240,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
