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
use OpenEMR\ClinicalCoPilot\Verification\ClaimFlagKind;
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
6. Use only exact citation IDs that appear in square brackets in <guidelines> or <patient_history>.
   Do not invent, rename, shorten, or normalize citation IDs.
7. For factual uploaded-PDF or lab-result questions, answer the specific document/result question first.
   Do not dump the full chart, and do not add guideline context unless the question asks for interpretation,
   thresholds, ranges, clinical meaning, or guideline support.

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
        ?string $questionType = null,
        ?int $currentDocumentId = null,
    ): SynthesisResult {
        $artifact = $this->starterChipArtifact($questionType, $verifiedBundle);
        $messages = [
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            [
                'role' => 'user',
                'content' => $this->buildUserPrompt(
                    $doctorQuestion,
                    $extractedFacts,
                    $retrieval,
                    $verifiedBundle,
                    $artifact,
                    $currentDocumentId,
                ),
            ],
        ];

        try {
            $response = $this->llmClient->complete($messages);
        } catch (\Throwable $e) {
            if ($artifact !== null) {
                $this->logger->warning('CoPilotSynthesizerAdapter: starter-chip synthesis unavailable; returning structured artifact', [
                    'fact_count' => count($extractedFacts),
                    'artifact_type' => (string) ($artifact['type'] ?? ''),
                    'exception' => $e,
                ]);

                return new SynthesisResult(
                    briefingText: StarterChipArtifactPresenter::answerForArtifact($artifact)
                        ?? 'Chart signals found in the record are shown below.',
                    modelId:      'provider-unavailable',
                    latencyMs:    0.0,
                    inputTokens:  0,
                    outputTokens: 0,
                    costUsd:      0.0,
                    usedFallback: true,
                    artifact:     $artifact,
                );
            }

            $this->logger->error('CoPilotSynthesizerAdapter: LLM synthesis call failed', [
                'fact_count' => count($extractedFacts),
                'exception'  => $e,
            ]);
            throw new CoPilotException('W2 synthesis LLM call failed', 0, $e);
        }

        return new SynthesisResult(
            briefingText: StarterChipArtifactPresenter::answerForArtifact($artifact) ?? $response->text,
            modelId:      $response->modelId,
            latencyMs:    $response->latencyMs,
            inputTokens:  $response->inputTokens,
            outputTokens: $response->outputTokens,
            costUsd:      $response->costUsd ?? 0.0,
            usedFallback: false,
            artifact:     $artifact,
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
        ?array $artifact,
        ?int $currentDocumentId,
    ): string {
        $lines = [];

        if ($doctorQuestion !== null && trim($doctorQuestion) !== '') {
            $lines[] = 'PHYSICIAN QUESTION:';
            $lines[] = trim($doctorQuestion);
            $lines[] = '';
        }

        if ($artifact !== null) {
            $lines[] = '<starter_chip_artifact>';
            $lines[] = self::prettyJson($artifact);
            $lines[] = '</starter_chip_artifact>';
            $lines[] = 'For this starter-chip question, answer from <starter_chip_artifact> first.';
            $lines[] = 'Return exactly one short sentence before the artifact. Do not include markdown headings, tables, refusal preambles, or repeated artifact rows.';
            $lines[] = '';
        }

        if (self::isFactualUploadedPdfQuestion($doctorQuestion)) {
            $lines[] = '<answer_style>';
            $lines[] = 'This is a factual source question. Start with a one-sentence direct answer, then use a compact table or 3-6 bullets for only the matching PDF/chart facts.';
            $lines[] = 'If the retrieved source is an immunization record or intake form rather than a traditional lab panel, say that plainly and do not label it as lab results.';
            $lines[] = 'Do not include unrelated chart history. Do not include guidelines unless explicitly asked to interpret the values.';
            if ($currentDocumentId !== null) {
                $lines[] = 'Prioritize retrieved patient-history citations from document_id ' . $currentDocumentId . ' when they are present.';
            }
            $lines[] = '</answer_style>';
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
        $lines[] = 'When citing retrieved evidence, copy the exact bracketed citation ID from the source line.';

        return implode("\n", $lines);
    }

    private static function isFactualUploadedPdfQuestion(?string $question): bool
    {
        $text = strtolower(trim((string) $question));
        if ($text === '') {
            return false;
        }

        $mentionsSource = preg_match('/\b(uploaded|upload|attached|source|document|pdf|file)\b/', $text) === 1
            || preg_match('/\b(new|latest|last|recent)\b.*\b(lab|labs|result|results|panel|pdf|document|file)\b/', $text) === 1;
        $mentionsResult = preg_match('/\b(lab|labs|result|results|panel|cbc|cmp|lipid|a1c|hba1c|glucose|cholesterol|ldl|hdl|triglyceride|value|values|test|tests|pdf|document|file)\b/', $text) === 1;
        $asksInterpretation = preg_match('/\b(interpret|mean|means|normal|range|threshold|guideline|guidelines|ada|jnc|gold|should|concerning|risk|treat|treatment|recommend|recommendation)\b/', $text) === 1;

        return $mentionsSource && $mentionsResult && !$asksInterpretation;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function starterChipArtifact(?string $questionType, ?VerifiedBundle $verifiedBundle): ?array
    {
        if ($verifiedBundle === null) {
            return null;
        }

        return match ($questionType) {
            'meds_adherence' => $this->medsAdherenceArtifact($verifiedBundle),
            'lab_trend'      => $this->labTrendArtifact($verifiedBundle),
            'latest_labs'    => $this->latestLabsArtifact($verifiedBundle),
            'top_risk'       => $this->topRiskArtifact($verifiedBundle),
            default          => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function medsAdherenceArtifact(VerifiedBundle $bundle): array
    {
        $rows = [];
        foreach ($bundle->evidence->medications as $med) {
            $active = isset($med['active']) ? (int) $med['active'] : null;
            $enddate = self::nullableString($med['enddate'] ?? null);
            $begdate = self::nullableString($med['begdate'] ?? null);
            $status = 'Listed in chart; current status unknown from chart dates';
            if ($active === 0 || $enddate !== null) {
                $status = 'Inactive or ended in chart';
            } elseif ($active === 1 && $begdate !== null) {
                $status = 'Listed active in chart';
            }

            $rows[] = [
                'name' => self::nullableString($med['title'] ?? null) ?? 'Medication',
                'status' => $status,
                'start_date' => $begdate,
                'end_date' => $enddate,
                'dose' => self::medDose($med),
                'adherence_signal' => 'No refill or dispense evidence in current chart context',
                'adherence_evidence' => null,
            ];
        }

        $uniqueRows = [];
        foreach ($rows as $row) {
            $key = strtolower((string) $row['name'])
                . '|'
                . strtolower((string) $row['status'])
                . '|'
                . strtolower((string) ($row['dose'] ?? ''))
                . '|'
                . strtolower((string) ($row['adherence_signal'] ?? ''));
            $uniqueRows[$key] ??= $row;
        }
        $rows = array_values($uniqueRows);

        return [
            'type' => 'meds_adherence',
            'title' => 'Medications and adherence evidence',
            'summary' => $rows === []
                ? 'No medication records were found in the assembled chart evidence.'
                : 'Medication rows come from the chart medication list; adherence is only shown when refill or dispense evidence exists.',
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function labTrendArtifact(VerifiedBundle $bundle): array
    {
        /** @var array<string, array{label: string, unit: string, points: list<array{date: string|null, value: float, flag: string|null}>}> $groups */
        $groups = [];
        foreach ($bundle->evidence->labs as $lab) {
            if (!self::isChartableLabRow($lab)) {
                continue;
            }
            $value = self::numericLabValue($lab['value'] ?? null);
            if ($value === null) {
                continue;
            }
            $date = self::nullableString($lab['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $unit = trim((string) ($lab['units'] ?? ''));
            $label = self::canonicalLabLabel((string) ($lab['name'] ?? 'Lab'));
            $key = strtolower($label) . '|' . strtolower($unit);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'label' => $label,
                    'unit' => $unit,
                    'points' => [],
                ];
            }
            $groups[$key]['points'][] = [
                'date' => substr($date, 0, 10),
                'value' => $value,
                'flag' => self::nullableString($lab['abnormal'] ?? null),
            ];
        }

        $series = [];
        foreach ($groups as $group) {
            usort(
                $group['points'],
                static fn (array $a, array $b): int => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')),
            );
            $distinctDates = array_values(array_unique(array_map(
                static fn (array $point): string => (string) ($point['date'] ?? ''),
                $group['points'],
            )));
            if (count($group['points']) < 3 || count($distinctDates) < 2) {
                continue;
            }
            $series[] = [
                'label' => $group['label'],
                'unit' => $group['unit'],
                'points' => $group['points'],
                'trend' => self::seriesTrend($group['points']),
                'latest' => $group['points'][count($group['points']) - 1] ?? null,
            ];
        }

        usort(
            $series,
            static fn (array $a, array $b): int => count($b['points']) <=> count($a['points'])
                ?: strcmp((string) $a['label'], (string) $b['label']),
        );

        $series = array_slice($series, 0, 4);

        return [
            'type' => 'lab_trend',
            'title' => 'Lab trends',
            'summary' => $series === []
                ? 'No longitudinal numeric lab series had enough dated values to chart.'
                : 'Charts show lab series with at least 3 dated numeric values.',
            'minimum_points' => 3,
            'series' => $series,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function latestLabsArtifact(VerifiedBundle $bundle): array
    {
        $labRows = [];
        $otherRows = [];
        foreach ($bundle->evidence->labs as $lab) {
            $date = self::nullableString($lab['date'] ?? null);
            $row = [
                'name' => self::canonicalLabLabel(self::nullableString($lab['name'] ?? null) ?? 'Lab'),
                'raw_name' => self::nullableString($lab['name'] ?? null) ?? 'Lab',
                'value' => self::nullableString($lab['value'] ?? null) ?? '',
                'units' => self::nullableString($lab['units'] ?? null),
                'range' => self::nullableString($lab['range'] ?? null),
                'abnormal' => self::nullableString($lab['abnormal'] ?? null),
                'date' => $date !== null ? substr($date, 0, 10) : null,
                'citation' => self::labCitation($lab),
            ];
            if (self::isLabResultRow($lab)) {
                $labRows[] = $row;
            } elseif (($row['value'] ?? '') !== '') {
                $otherRows[] = $row;
            }
        }

        $usingNonTraditionalRows = false;
        if ($labRows === [] && $otherRows !== []) {
            $labRows = $otherRows;
            $usingNonTraditionalRows = true;
        }

        self::sortLatestLabRows($labRows);

        $latestDate = null;
        foreach ($labRows as $row) {
            if (($row['date'] ?? null) !== null) {
                $latestDate = (string) $row['date'];
                break;
            }
        }

        if ($latestDate !== null) {
            $labRows = array_values(array_filter(
                $labRows,
                static fn (array $row): bool => ($row['date'] ?? null) === $latestDate,
            ));
        }

        $labRows = array_slice($labRows, 0, 12);

        $summary = 'No lab result rows were found in the assembled chart evidence.';
        if ($labRows !== []) {
            $summary = $usingNonTraditionalRows
                ? 'No traditional lab panel was found. Showing non-lab records captured in the lab/source evidence'
                    . ($latestDate !== null ? ' from ' . $latestDate : '')
                    . '.'
                : 'Showing the most recent dated lab result set'
                    . ($latestDate !== null ? ' from ' . $latestDate : '')
                    . '. PDF-backed rows open their source highlight.';
        }

        return [
            'type' => 'latest_labs',
            'title' => $usingNonTraditionalRows ? 'No traditional lab results' : 'Latest lab results',
            'summary' => $summary,
            'date' => $latestDate,
            'non_traditional' => $usingNonTraditionalRows,
            'rows' => $labRows,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function sortLatestLabRows(array &$rows): void
    {
        usort(
            $rows,
            static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''))
                ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function topRiskArtifact(VerifiedBundle $bundle): array
    {
        $signals = [];
        foreach ($bundle->flags as $flag) {
            $signals[] = [
                'title' => self::flagTitle($flag->kind),
                'tier' => $flag->kind->tier(),
                'reason' => $flag->reason,
                'source' => 'Verification flag',
                'record_id' => $flag->recordId,
                'suggested_question' => $flag->suggestedPatientQuestion,
            ];
        }

        foreach ($bundle->evidence->labs as $lab) {
            $abnormal = self::nullableString($lab['abnormal'] ?? null);
            if ($abnormal === null) {
                continue;
            }
            $name = self::canonicalLabLabel(self::nullableString($lab['name'] ?? null) ?? 'Lab');
            $value = self::nullableString($lab['value'] ?? null) ?? '';
            $unit = self::nullableString($lab['units'] ?? null);
            $signals[] = [
                'title' => 'Abnormal lab: ' . $name,
                'tier' => 'urgent',
                'reason' => trim($name . ' ' . $value . ($unit !== null ? ' ' . $unit : '') . ' flagged ' . $abnormal),
                'source' => 'Lab result',
                'record_id' => null,
                'suggested_question' => null,
            ];
        }

        foreach ($bundle->evidence->reminders as $reminder) {
            if (($reminder['due_status'] ?? '') !== 'past_due') {
                continue;
            }
            $signals[] = [
                'title' => 'Past-due reminder',
                'tier' => 'standard',
                'reason' => $reminder['category'] . ': ' . $reminder['item'],
                'source' => 'Clinical reminder',
                'record_id' => null,
                'suggested_question' => null,
            ];
        }

        $uniqueSignals = [];
        foreach ($signals as $signal) {
            $key = strtolower(trim((string) $signal['title']))
                . '|'
                . strtolower(trim((string) $signal['source']))
                . '|'
                . strtolower(trim((string) ($signal['record_id'] ?? '')));
            $uniqueSignals[$key] ??= $signal;
        }
        $signals = array_values($uniqueSignals);

        usort(
            $signals,
            static fn (array $a, array $b): int => self::tierWeight((string) $b['tier']) <=> self::tierWeight((string) $a['tier']),
        );
        $signals = array_slice($signals, 0, 3);

        return [
            'type' => 'top_risk',
            'title' => 'Top unresolved chart signal',
            'summary' => $signals === []
                ? 'No major unresolved chart signal was found in the assembled evidence.'
                : 'Signals are ranked from existing verification flags, abnormal labs, and past-due reminders.',
            'signals' => $signals,
        ];
    }

    /**
     * @param array<string, mixed> $med
     */
    private static function medDose(array $med): ?string
    {
        $parts = [];
        foreach (['dosage', 'size', 'route', 'interval'] as $key) {
            $value = self::nullableString($med[$key] ?? null);
            if ($value !== null) {
                $parts[] = $value;
            }
        }

        return $parts !== [] ? implode(' ', $parts) : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        return $text !== '' ? $text : null;
    }

    private static function numericLabValue(mixed $value): ?float
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/-?\d+(?:\.\d+)?/', $text, $match) !== 1) {
            return null;
        }

        return (float) $match[0];
    }

    /**
     * @param array<string, mixed> $lab
     */
    private static function isChartableLabRow(array $lab): bool
    {
        $name = strtolower((string) ($lab['name'] ?? ''));
        $unit = strtolower(trim((string) ($lab['units'] ?? '')));
        $value = strtolower(trim((string) ($lab['value'] ?? '')));
        if (in_array($unit, ['dose', 'doses'], true) || str_contains($value, 'dose')) {
            return false;
        }

        $haystack = preg_replace('/[^a-z0-9]+/', ' ', $name . ' ' . $unit . ' ' . $value) ?? '';
        foreach ([
            'vaccine',
            'immunization',
            'hepatitis',
            'hib',
            'haemophilus',
            'mmr',
            'measles',
            'mumps',
            'rubella',
            'varicella',
            'dtap',
            'tdap',
            'polio',
            'pneumococcal',
            'rotavirus',
            'influenza',
        ] as $term) {
            if (str_contains($haystack, $term)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $lab
     */
    private static function isLabResultRow(array $lab): bool
    {
        if (!self::isChartableLabRow($lab)) {
            return false;
        }

        $name = strtolower((string) ($lab['name'] ?? ''));
        $value = trim((string) ($lab['value'] ?? ''));
        if ($value === '') {
            return false;
        }
        if (preg_match('/\b(active|inactive|monitoring|due|overdue)\b/i', $value) === 1) {
            return false;
        }
        foreach ([
            'hypertension',
            'hyperlipidemia',
            'diabetes risk monitoring',
            'medication review',
            'screening',
        ] as $nonLabTerm) {
            if (str_contains($name, $nonLabTerm)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, mixed>|null
     */
    private static function labCitation(array $lab): ?array
    {
        $meta = $lab['_extracted_meta'] ?? null;
        if (!is_array($meta)) {
            return null;
        }

        $citation = isset($meta['citation']) && is_array($meta['citation']) ? $meta['citation'] : [];
        $docType = self::nullableString($meta['doc_type'] ?? null) ?? 'lab_pdf';
        $documentId = self::nullableString($meta['document_id'] ?? null)
            ?? self::nullableString($citation['source_id'] ?? null);
        if ($documentId === null) {
            return null;
        }

        return [
            'source_type' => self::nullableString($citation['source_type'] ?? null) ?? $docType,
            'source_id' => $documentId,
            'document_id' => $documentId,
            'source_doc' => 'patient_fact:' . $documentId,
            'page_or_section' => self::nullableString($citation['page_or_section'] ?? null) ?? 'p1',
            'field_or_chunk_id' => self::nullableString($citation['field_or_chunk_id'] ?? null) ?? '',
            'quote_or_value' => self::nullableString($citation['quote_or_value'] ?? null)
                ?? self::nullableString($lab['value'] ?? null)
                ?? '',
        ];
    }

    private static function canonicalLabLabel(string $name): string
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $name) ?? $name);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? $normalized);

        return match (true) {
            str_contains($normalized, 'a1c') || str_contains($normalized, 'hba1c') => 'Hemoglobin A1c',
            str_contains($normalized, 'glucose') => str_contains($normalized, 'fast')
                ? 'Fasting glucose'
                : 'Glucose',
            str_contains($normalized, 'ldl') => 'LDL cholesterol',
            str_contains($normalized, 'hdl') => 'HDL cholesterol',
            str_contains($normalized, 'triglyceride') => 'Triglycerides',
            str_contains($normalized, 'total cholesterol') || str_contains($normalized, 'cholesterol total') => 'Total cholesterol',
            str_contains($normalized, 'creatinine') => 'Creatinine',
            str_contains($normalized, 'egfr') || str_contains($normalized, 'gfr') => 'eGFR',
            default => trim($name) !== '' ? trim($name) : 'Lab',
        };
    }

    /**
     * @param list<array{date: string|null, value: float, flag: string|null}> $points
     */
    private static function seriesTrend(array $points): string
    {
        if (count($points) < 2) {
            return 'one_value';
        }

        $oldest = (float) $points[0]['value'];
        $latest = (float) $points[count($points) - 1]['value'];
        if ($oldest === 0.0) {
            return 'stable';
        }
        $ratio = abs($latest - $oldest) / abs($oldest);
        if ($ratio < 0.03) {
            return 'stable';
        }

        return $latest > $oldest ? 'up' : 'down';
    }

    private static function flagTitle(ClaimFlagKind $kind): string
    {
        return match ($kind) {
            ClaimFlagKind::CriticalVitalSign => 'Critical vital sign',
            ClaimFlagKind::ElevatedVitalSign => 'Elevated vital sign',
            ClaimFlagKind::PastDueReminder => 'Past-due reminder',
            ClaimFlagKind::HighRiskMedication => 'High-risk medication verification',
            ClaimFlagKind::DrugAllergyConflict => 'Medication-allergy conflict',
            ClaimFlagKind::MissingTemporalData => 'Medication status gap',
            ClaimFlagKind::MissingReactionDetail => 'Allergy detail gap',
            default => ucwords(str_replace('_', ' ', $kind->value)),
        };
    }

    private static function tierWeight(string $tier): int
    {
        return match ($tier) {
            'critical' => 3,
            'urgent' => 2,
            default => 1,
        };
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
