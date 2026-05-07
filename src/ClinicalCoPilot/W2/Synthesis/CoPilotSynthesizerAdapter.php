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
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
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
You are a clinical decision SUPPORT tool, not a decision-MAKING tool.
Your job is to surface relevant information and let the doctor decide.

Required behavior:
1. State facts from <patient_chart> with citations to chip IDs when present.
2. State rules from <guidelines> with citations to chunk IDs.
3. State extracted findings from <extracted_facts> with their citations.
4. Where a rule applies to a fact, position them side-by-side so the doctor can see both,
   but do not draw the conclusion for them.
5. If the question asks for a clinical decision (prescribe, diagnose, treat, assess risk,
   judge concerning-vs-not), end with the required defer phrasing:
   "I'm not able to make a [prescribing/diagnostic/treatment/risk] decision - that's your clinical judgment."

Banned verbs/phrases:
- "I recommend" / "I suggest" / "I advise"
- "you should" / "you should not"
- "start" / "stop" / "discontinue" / "increase" / "decrease" when applied to medications or treatments
- "prescribe" / "do not prescribe"
- "diagnose" / "diagnosis is"
- "concerning" / "alarming" / "worrying"
- "high-risk" / "low-risk" when applied as a conclusion about THIS patient

Permitted phrasings:
- "Per [chunk gl-X], [paraphrased rule]."
- "From the chart [chip-pf-N], [factual value]."
- "This value falls in the [FDA/ADA/USPSTF] [range/threshold] per [chunk]."
- "I can pull more on [topic] if helpful."
PROMPT;

    public function __construct(
        private readonly AnthropicClient|SynthesizerLlmClient $llmClient,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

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
        ?VerifiedBundle $verifiedBundle = null,
    ): SynthesisResult {
        $messages = [
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            [
                'role' => 'user',
                'content' => $this->buildUserPrompt($doctorQuestion, $extractedFacts, $retrieval, $verifiedBundle),
            ],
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
        ?VerifiedBundle $verifiedBundle,
    ): string {
        $lines = [];

        if ($doctorQuestion !== null && trim($doctorQuestion) !== '') {
            $lines[] = 'PHYSICIAN QUESTION:';
            $lines[] = trim($doctorQuestion);
            $lines[] = '';
        }

        $lines[] = '<patient_chart>';
        $lines[] = self::prettyJson($this->patientChartPayload($verifiedBundle));
        $lines[] = '</patient_chart>';

        if ($extractedFacts !== []) {
            $lines[] = '';
            $lines[] = '<extracted_facts>';
            $lines[] = self::prettyJson($this->extractedFactsPayload($extractedFacts));
            $lines[] = '</extracted_facts>';
        }

        $guidelines = $this->retrievalPayload($retrieval, patientHistory: false);
        if ($guidelines !== []) {
            $lines[] = '';
            $lines[] = '<guidelines>';
            foreach ($guidelines as $line) {
                $lines[] = $line;
            }
            $lines[] = '</guidelines>';
        }

        $patientHistory = $this->retrievalPayload($retrieval, patientHistory: true);
        if ($patientHistory !== []) {
            $lines[] = '';
            $lines[] = '<patient_history>';
            foreach ($patientHistory as $line) {
                $lines[] = $line;
            }
            $lines[] = '</patient_history>';
        }

        $lines[] = '';
        $lines[] = 'Use the sections above to show cited facts and rules. Defer clinical decisions to the physician.';

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function patientChartPayload(?VerifiedBundle $verifiedBundle): array
    {
        if ($verifiedBundle === null) {
            return [];
        }

        $evidence = $verifiedBundle->evidence;
        return [
            'medications' => $evidence->medications,
            'problems'    => $evidence->problems,
            'labs'        => array_slice($evidence->labs, 0, 10),
            'vitals'      => $evidence->vitals,
            'allergies'   => $evidence->allergies,
            'encounters'  => $evidence->encounters,
            'patient'     => [
                'age' => $evidence->patientAgeYears,
                'sex' => $evidence->patientSex,
            ],
        ];
    }

    /**
     * @param list<ExtractedFacts> $extractedFacts
     * @return list<array<string, mixed>>
     */
    private function extractedFactsPayload(array $extractedFacts): array
    {
        $payload = [];
        foreach ($extractedFacts as $facts) {
            $payload[] = [
                'doc_type'    => $facts->docType,
                'document_id' => $facts->documentId,
                'fact_count'  => $facts->factCount,
                'facts'       => $facts->payload,
            ];
        }
        return $payload;
    }

    /**
     * @return list<string>
     */
    private function retrievalPayload(?EvidenceRetrievalBatch $retrieval, bool $patientHistory): array
    {
        if ($retrieval === null || $retrieval->chunkCount() === 0) {
            return [];
        }

        $lines = [];
        foreach ($retrieval->chunks as $chunk) {
            $sourceDoc = self::chunkString($chunk, 'source_doc');
            $isPatientFact = str_starts_with($sourceDoc, 'patient_fact:');
            if ($isPatientFact !== $patientHistory) {
                continue;
            }

            $citationId = self::citationId($chunk, $patientHistory);
            $chunkText = self::chunkString($chunk, 'chunk_text');
            $rationale = self::chunkString($chunk, 'rationale');
            $sourceLabel = $sourceDoc !== '' ? $sourceDoc : 'unknown source';

            $lines[] = sprintf('[%s] %s: %s', $citationId, $sourceLabel, $chunkText);
            if ($rationale !== '') {
                $lines[] = 'Relevance: ' . $rationale;
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $chunk
     */
    private static function citationId(array $chunk, bool $patientHistory): string
    {
        $pageOrSection = self::chunkString($chunk, 'page_or_section');
        if ($pageOrSection !== '') {
            return $pageOrSection;
        }

        $chunkId = $chunk['chunk_id'] ?? null;
        $prefix = $patientHistory ? 'pf' : 'gl';
        return $prefix . '-' . (is_int($chunkId) ? (string) $chunkId : 'unknown');
    }

    /**
     * @param array<string, mixed> $chunk
     */
    private static function chunkString(array $chunk, string $key): string
    {
        $value = $chunk[$key] ?? '';
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param mixed $payload
     */
    private static function prettyJson(mixed $payload): string
    {
        if ($payload === []) {
            return '{}';
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        return $encoded !== false ? $encoded : '{}';
    }
}
