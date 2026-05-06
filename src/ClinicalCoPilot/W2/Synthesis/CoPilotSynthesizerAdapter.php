<?php

/**
 * CoPilotSynthesizerAdapter — production implementation of BriefingSynthesizerInterface.
 *
 * Generates a pre-visit briefing from W2-extracted facts and optional BM25+Haiku
 * evidence chunks using the AnthropicClient. This adapter is intentionally
 * narrower than CoPilotService::getBriefing():
 *
 *   - It does NOT require a session token, user ID, or a VerifiedBundle.
 *   - It does NOT re-run the W1 verification pipeline.
 *   - It synthesises ONLY from the facts and retrieval chunks supplied by the
 *     W2 supervisor. This matches the V8 architecture's intent: the supervisor
 *     owns fact-gathering and evidence retrieval; the synthesis step maps those
 *     outputs to a briefing text for the physician.
 *
 * The PostGenerationValidator critic step is intentionally NOT run here — the
 * supervisor's CriticAdapter runs it after synthesize() returns. Running it
 * twice would waste an LLM call and double the validation burden.
 *
 * System-prompt rules (summary):
 *   1. Only reference facts from the provided extracted-facts block.
 *   2. Never invent clinical values, diagnoses, or medications.
 *   3. If retrieval chunks are available, cite guideline context in brackets.
 *   4. Preserve any uncertainty language from the extracted-facts block.
 *   5. Keep output concise (physician-readable in 30-90 seconds).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// TODO(post-MVP): add tests/Tests/Isolated/.../W2/Synthesis/CoPilotSynthesizerAdapterTest.php
// covering (a) prompt assembly with extracted facts + retrieved chunks,
// (b) Anthropic call mocked via FakeLlmClient, (c) synthesis result projection.
// Deferred from feature/w2-supervisor-wired due to time pressure (2026-05-06).

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Production synthesis adapter for the W2 supervisor pipeline.
 *
 * Wraps AnthropicClient to generate a physician briefing from extracted facts
 * and optional guideline retrieval results, without requiring a W1 session token
 * or full VerifiedBundle.
 */
final class CoPilotSynthesizerAdapter implements BriefingSynthesizerInterface
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a clinical chart assistant helping a physician prepare for an outpatient visit.

CONSTRAINTS — you must follow these without exception:
1. Only use information explicitly provided in the EXTRACTED FACTS section below.
2. Never invent, infer, or guess clinical facts not present in the extracted data.
3. Never suggest diagnoses, differential diagnoses, treatment plans, or prescriptions.
4. If a field is marked as uncertain or ambiguous, preserve that uncertainty language exactly.
5. If guideline evidence is provided, cite it in square brackets (e.g. [ADA 2024]).
6. Keep the response concise — readable by a physician in 30–90 seconds.
7. Structure your response with a brief SUMMARY followed by KEY POINTS (up to 5 bullets).
PROMPT;

    public function __construct(
        private readonly AnthropicClient $llmClient,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param list<ExtractedFacts> $extractedFacts Extracted facts from documents processed
     *                                              in this supervisor turn.
     */
    #[\Override]
    public function synthesize(
        int $pid,
        ?string $doctorQuestion,
        array $extractedFacts,
        ?EvidenceRetrievalBatch $retrieval,
    ): SynthesisResult {
        $messages = [
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            ['role' => 'user',   'content' => $this->buildUserPrompt($doctorQuestion, $extractedFacts, $retrieval)],
        ];

        try {
            $response = $this->llmClient->complete($messages);
        } catch (\Throwable $e) {
            $this->logger->error('CoPilotSynthesizerAdapter: LLM synthesis call failed', [
                'fact_count' => count($extractedFacts),
                'exception'  => $e,
            ]);
            throw new CoPilotException('W2 synthesis LLM call failed', 0, $e);
        }

        return new SynthesisResult(
            briefingText: $response->text,
            modelId:      $response->modelId,
            latencyMs:    $response->latencyMs,
            inputTokens:  $response->inputTokens,
            outputTokens: $response->outputTokens,
            costUsd:      $response->costUsd ?? 0.0,
            usedFallback: false,
        );
    }

    /**
     * Builds the user-turn prompt from extracted facts and optional retrieval.
     *
     * @param list<ExtractedFacts> $extractedFacts
     */
    private function buildUserPrompt(
        ?string $doctorQuestion,
        array $extractedFacts,
        ?EvidenceRetrievalBatch $retrieval,
    ): string {
        $lines = [];

        if ($doctorQuestion !== null && trim($doctorQuestion) !== '') {
            $lines[] = 'PHYSICIAN QUESTION:';
            $lines[] = trim($doctorQuestion);
            $lines[] = '';
        }

        $lines[] = 'EXTRACTED FACTS:';
        if ($extractedFacts === []) {
            $lines[] = '(No extracted facts available for this visit — chart may be empty or documents not yet processed.)';
        } else {
            foreach ($extractedFacts as $index => $facts) {
                $lines[] = sprintf('--- Document %d (type: %s, facts: %d) ---', $index + 1, $facts->docType, $facts->factCount);
                // Encode the validated facts payload for the LLM. The payload is already
                // validated by the JsonSchemaValidator at extraction time; encoding
                // it here keeps the prompt construction simple and auditable.
                $encoded = json_encode($facts->payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                $lines[] = $encoded !== false ? $encoded : '(facts encoding failed)';
                $lines[] = '';
            }
        }

        if ($retrieval !== null && $retrieval->chunkCount() > 0) {
            $lines[] = 'GUIDELINE EVIDENCE:';
            foreach ($retrieval->chunks as $chunk) {
                $sourceDoc      = is_string($chunk['source_doc']      ?? null) ? $chunk['source_doc']      : 'unknown';
                $pageOrSection  = is_string($chunk['page_or_section'] ?? null) ? $chunk['page_or_section'] : '';
                $chunkText      = is_string($chunk['chunk_text']      ?? null) ? $chunk['chunk_text']      : '';
                $rationale      = is_string($chunk['rationale']       ?? null) ? trim($chunk['rationale']) : '';

                $citation = $pageOrSection !== '' ? "{$sourceDoc} §{$pageOrSection}" : $sourceDoc;
                $lines[]  = "--- [{$citation}] ---";
                if ($rationale !== '') {
                    $lines[] = "Relevance: {$rationale}";
                }
                $lines[] = $chunkText;
                $lines[] = '';
            }
        }

        $lines[] = 'Please provide a concise pre-visit briefing based on the above.';

        return implode("\n", $lines);
    }
}
