<?php

/**
 * CoPilotSynthesizerAdapterTest - four-section show/cite/defer prompt.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Verification\VerificationStatus;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\CoPilotSynthesizerAdapter;
use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Spec requires exact Phase 9 test names.
final class CoPilotSynthesizerAdapterTest extends TestCase
{
    public function test_prompt_includes_all_four_sections_when_data_present(): void
    {
        $fake = new CapturingSynthesizerLlmClient(
            'Relevant guidelines: Per [gl-12], rule text. I can pull more if helpful.'
        );
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Considering metformin for this patient',
            extractedFacts: [self::extractedFacts()],
            retrieval: self::retrieval(),
            verifiedBundle: self::verifiedBundle(),
        );

        $prompt = self::lastUserPrompt($fake);
        self::assertStringContainsString('<patient_chart>', $prompt);
        self::assertStringContainsString('HbA1c', $prompt);
        self::assertStringContainsString('<extracted_facts>', $prompt);
        self::assertStringContainsString('Total cholesterol', $prompt);
        self::assertStringContainsString('<guidelines>', $prompt);
        self::assertStringContainsString('[gl-12]', $prompt);
        self::assertStringContainsString('<patient_history>', $prompt);
        self::assertStringContainsString('[pf-42-8]', $prompt);
    }

    public function test_prompt_omits_empty_sections_entirely(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Factual answer from chart.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'What was the latest HbA1c?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
        );

        $prompt = self::lastUserPrompt($fake);
        self::assertStringContainsString('<patient_chart>', $prompt);
        self::assertStringNotContainsString('<extracted_facts>', $prompt);
        self::assertStringNotContainsString('<guidelines>', $prompt);
        self::assertStringNotContainsString('<patient_history>', $prompt);
    }

    public function test_factual_uploaded_pdf_question_uses_compact_source_answer_style(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Compact PDF answer.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Show me all the lab results from the uploaded PDF.',
            extractedFacts: [],
            retrieval: self::retrieval(),
            verifiedBundle: self::verifiedBundle(),
            questionType: 'free_text',
            currentDocumentId: 30007,
        );

        $prompt = self::lastUserPrompt($fake);
        self::assertStringContainsString('<answer_style>', $prompt);
        self::assertStringContainsString('Do not dump the full chart', self::lastSystemPrompt($fake));
        self::assertStringContainsString('Prioritize retrieved patient-history citations from document_id 30007', $prompt);
        self::assertStringContainsString('If the retrieved source is an immunization record', $prompt);
    }

    public function test_system_instruction_includes_banned_verbs(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Safe response.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Considering metformin for this patient',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
        );

        $system = self::lastSystemPrompt($fake);
        self::assertStringContainsString('I recommend', $system);
        self::assertStringContainsString('you should', $system);
        self::assertStringContainsString('prescribe', $system);
        self::assertStringContainsString('diagnose', $system);
        self::assertStringContainsString('concerning', $system);
    }

    public function test_synthesis_output_excludes_recommendation_verbs(): void
    {
        $fake = new CapturingSynthesizerLlmClient(
            'Per [gl-12], ADA describes metformin as first-line. I can pull more if helpful.'
        );
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Considering metformin for this patient',
            extractedFacts: [self::extractedFacts()],
            retrieval: self::retrieval(),
            verifiedBundle: self::verifiedBundle(),
        );

        self::assertDoesNotMatchRegularExpression(
            '/\b(recommend|should|prescribe|diagnose|advise|concerning)\b/i',
            $result->briefingText,
        );
    }

    public function test_lab_trend_starter_chip_builds_structured_artifact(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Charted A1c values are shown in the trend card.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'How have lab values trended?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
            questionType: 'lab_trend',
        );

        self::assertIsArray($result->artifact);
        self::assertSame('Lab trend signals from the chart are shown below.', $result->briefingText);
        self::assertSame('lab_trend', $result->artifact['type'] ?? null);
        self::assertNotEmpty($result->artifact['series'] ?? []);
        self::assertSame('Hemoglobin A1c', $result->artifact['series'][0]['label'] ?? null);
        self::assertCount(3, $result->artifact['series'][0]['points'] ?? []);
        self::assertStringContainsString('<starter_chip_artifact>', self::lastUserPrompt($fake));
        self::assertStringContainsString('Return exactly one short sentence before the artifact', self::lastUserPrompt($fake));
    }

    public function test_lab_trend_starter_chip_skips_single_point_vaccine_values(): void
    {
        $fake = new CapturingSynthesizerLlmClient('No trend chart is available.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $bundle = new VerifiedBundle(
            new EvidenceBundle(
                pid: 42,
                medications: [],
                allergies: [],
                encounters: [],
                notes: [],
                problems: [],
                vitals: null,
                reminders: [],
                labs: [[
                    'name' => 'MMR (Measles, Mumps, Rubella)',
                    'value' => '1 DOSE',
                    'units' => 'DOSE',
                    'range' => null,
                    'abnormal' => null,
                    'date' => '2025-04-15',
                ]],
                assembledAt: new \DateTimeImmutable('2026-05-07T00:00:00+00:00'),
                patientAgeYears: 5,
                patientSex: 'Female',
            ),
            VerificationStatus::Supported,
            [],
            'test',
        );

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'How have lab values trended?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: $bundle,
            questionType: 'lab_trend',
        );

        self::assertSame('lab_trend', $result->artifact['type'] ?? null);
        self::assertSame([], $result->artifact['series'] ?? null);
        self::assertStringContainsString('No longitudinal numeric lab series', (string) ($result->artifact['summary'] ?? ''));
    }

    public function test_latest_labs_intent_builds_source_backed_latest_result_artifact(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Latest lab rows are shown below.');
        $adapter = new CoPilotSynthesizerAdapter($fake);
        $bundle = new VerifiedBundle(
            new EvidenceBundle(
                pid: 42,
                medications: [],
                allergies: [],
                encounters: [],
                notes: [],
                problems: [],
                vitals: null,
                reminders: [],
                labs: [[
                    'name' => 'LDL Cholesterol',
                    'value' => '148',
                    'units' => 'mg/dL',
                    'range' => '<100',
                    'abnormal' => 'H',
                    'date' => '2026-05-09',
                    '_extracted_meta' => [
                        'source' => 'extracted_facts',
                        'doc_type' => ExtractedFacts::DOC_TYPE_LAB_PDF,
                        'document_id' => 30005,
                        'pdf_hash' => str_repeat('b', 64),
                        'citation' => [
                            'source_type' => 'lab_pdf',
                            'source_id' => '30005',
                            'page_or_section' => 'p1',
                            'field_or_chunk_id' => '/tests/1/value',
                            'quote_or_value' => '148',
                        ],
                    ],
                ], [
                    'name' => 'Hemoglobin A1c',
                    'value' => '5.9',
                    'units' => '%',
                    'range' => '<5.7',
                    'abnormal' => 'H',
                    'date' => '2026-05-03',
                ], [
                    'name' => 'Hypertension',
                    'value' => 'active',
                    'units' => '',
                    'range' => null,
                    'abnormal' => null,
                    'date' => '2026-05-09',
                ]],
                assembledAt: new \DateTimeImmutable('2026-05-09T00:00:00+00:00'),
                patientAgeYears: 55,
                patientSex: 'Female',
            ),
            VerificationStatus::Supported,
            [],
            'test',
        );

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Tell me about the latest lab results',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: $bundle,
            questionType: 'latest_labs',
        );

        self::assertIsArray($result->artifact);
        self::assertSame('Latest available lab/source rows from the chart are shown below.', $result->briefingText);
        self::assertSame('latest_labs', $result->artifact['type'] ?? null);
        self::assertSame('2026-05-09', $result->artifact['date'] ?? null);
        self::assertCount(1, $result->artifact['rows'] ?? []);
        self::assertSame('LDL cholesterol', $result->artifact['rows'][0]['name'] ?? null);
        self::assertSame('30005', $result->artifact['rows'][0]['citation']['source_id'] ?? null);
        self::assertSame('30005', $result->artifact['rows'][0]['citation']['document_id'] ?? null);
        self::assertSame('/tests/1/value', $result->artifact['rows'][0]['citation']['field_or_chunk_id'] ?? null);
        self::assertStringContainsString('<starter_chip_artifact>', self::lastUserPrompt($fake));
    }

    public function test_latest_labs_intent_explains_non_traditional_lab_section_records(): void
    {
        $fake = new CapturingSynthesizerLlmClient('No traditional lab panel rows are present.');
        $adapter = new CoPilotSynthesizerAdapter($fake);
        $bundle = new VerifiedBundle(
            new EvidenceBundle(
                pid: 42,
                medications: [],
                allergies: [],
                encounters: [],
                notes: [],
                problems: [],
                vitals: null,
                reminders: [],
                labs: [[
                    'name' => 'MMR (Measles, Mumps, Rubella)',
                    'value' => '1 of 2',
                    'units' => 'dose',
                    'range' => 'Per ACIP schedule (12-15 mo)',
                    'abnormal' => 'N',
                    'date' => '2025-04-15',
                    '_extracted_meta' => [
                        'source' => 'extracted_facts',
                        'doc_type' => ExtractedFacts::DOC_TYPE_LAB_PDF,
                        'document_id' => 30005,
                        'pdf_hash' => str_repeat('c', 64),
                        'citation' => [
                            'source_type' => 'lab_pdf',
                            'source_id' => '30005',
                            'page_or_section' => 'p1',
                            'field_or_chunk_id' => '/tests/0/value',
                            'quote_or_value' => 'MMR dose 1',
                        ],
                    ],
                ]],
                assembledAt: new \DateTimeImmutable('2026-05-09T00:00:00+00:00'),
                patientAgeYears: 2,
                patientSex: 'Male',
            ),
            VerificationStatus::Supported,
            [],
            'test',
        );

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'Tell me about the labs',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: $bundle,
            questionType: 'latest_labs',
        );

        self::assertSame('latest_labs', $result->artifact['type'] ?? null);
        self::assertSame('No traditional lab results', $result->artifact['title'] ?? null);
        self::assertTrue($result->artifact['non_traditional'] ?? false);
        self::assertStringContainsString('No traditional lab panel was found', (string) ($result->artifact['summary'] ?? ''));
        self::assertSame('30005', $result->artifact['rows'][0]['citation']['source_id'] ?? null);
        self::assertSame('/tests/0/value', $result->artifact['rows'][0]['citation']['field_or_chunk_id'] ?? null);
    }

    public function test_meds_adherence_starter_chip_does_not_invent_adherence(): void
    {
        $fake = new CapturingSynthesizerLlmClient('Here is a long medication essay that the starter chip should not display.');
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'What medications is this patient taking?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
            questionType: 'meds_adherence',
        );

        self::assertIsArray($result->artifact);
        self::assertSame('Medication and adherence signals from the chart are shown below.', $result->briefingText);
        self::assertSame('meds_adherence', $result->artifact['type'] ?? null);
        self::assertSame('Lisinopril', $result->artifact['rows'][0]['name'] ?? null);
        self::assertCount(1, $result->artifact['rows']);
        self::assertStringContainsString(
            'No refill or dispense evidence',
            (string) ($result->artifact['rows'][0]['adherence_signal'] ?? ''),
        );
    }

    public function test_top_risk_starter_chip_uses_existing_chart_signals(): void
    {
        $fake = new CapturingSynthesizerLlmClient(
            "I'm not able to make that clinical decision.\n\n## Top Unresolved Signal Before Today's Visit\n\nThis should stay out of the visible starter-chip prose."
        );
        $adapter = new CoPilotSynthesizerAdapter($fake);

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'What is the top unresolved clinical risk?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
            questionType: 'top_risk',
        );

        self::assertIsArray($result->artifact);
        self::assertSame('Top unresolved chart signals found in the record are shown below.', $result->briefingText);
        self::assertStringNotContainsString("I'm not able", $result->briefingText);
        self::assertStringNotContainsString('##', $result->briefingText);
        self::assertSame('top_risk', $result->artifact['type'] ?? null);
        self::assertNotEmpty($result->artifact['signals'] ?? []);
        self::assertSame('Abnormal lab: Hemoglobin A1c', $result->artifact['signals'][0]['title'] ?? null);
        self::assertCount(1, $result->artifact['signals']);
    }

    public function test_starter_chip_returns_artifact_when_provider_is_unavailable(): void
    {
        $adapter = new CoPilotSynthesizerAdapter(new ThrowingSynthesizerLlmClient());

        $result = $adapter->synthesize(
            pid: 42,
            doctorQuestion: 'What is the top unresolved clinical risk?',
            extractedFacts: [],
            retrieval: null,
            verifiedBundle: self::verifiedBundle(),
            questionType: 'top_risk',
        );

        self::assertTrue($result->usedFallback);
        self::assertSame('provider-unavailable', $result->modelId);
        self::assertSame('Top unresolved chart signals found in the record are shown below.', $result->briefingText);
        self::assertSame('top_risk', $result->artifact['type'] ?? null);
    }

    private static function lastUserPrompt(CapturingSynthesizerLlmClient $fake): string
    {
        $messages = $fake->lastMessages();
        self::assertArrayHasKey(1, $messages);
        $message = $messages[1];
        self::assertSame('user', $message['role']);

        return $message['content'];
    }

    private static function lastSystemPrompt(CapturingSynthesizerLlmClient $fake): string
    {
        $messages = $fake->lastMessages();
        self::assertArrayHasKey(0, $messages);
        $message = $messages[0];
        self::assertSame('system', $message['role']);

        return $message['content'];
    }

    private static function verifiedBundle(): VerifiedBundle
    {
        $evidence = new EvidenceBundle(
            pid: 42,
            medications: [[
                'id' => 1,
                'title' => 'Lisinopril',
                'begdate' => '2025-11-12',
                'enddate' => null,
                'dosage' => '10 mg',
                'route' => 'oral',
                'size' => null,
                'interval' => null,
                'drug_id' => null,
                'active' => 1,
            ], [
                'id' => 2,
                'title' => 'Lisinopril',
                'begdate' => '2025-11-12',
                'enddate' => null,
                'dosage' => '10 mg',
                'route' => 'oral',
                'size' => null,
                'interval' => null,
                'drug_id' => null,
                'active' => 1,
            ]],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [[
                'id' => 10,
                'title' => 'Type 2 diabetes mellitus',
                'begdate' => '2024-01-01',
                'enddate' => null,
                'diagnosis' => 'E11.9',
                'activity' => 1,
            ]],
            vitals: null,
            reminders: [],
            labs: [[
                'name' => 'HbA1c',
                'value' => '8.2',
                'units' => '%',
                'range' => '<7',
                'abnormal' => 'H',
                'date' => '2026-04-30',
            ], [
                'name' => 'Hemoglobin A1c',
                'value' => '7.4',
                'units' => '%',
                'range' => '<7',
                'abnormal' => 'H',
                'date' => '2026-01-30',
            ], [
                'name' => 'Hemoglobin A1c',
                'value' => '7.7',
                'units' => '%',
                'range' => '<7',
                'abnormal' => 'H',
                'date' => '2026-03-15',
            ]],
            assembledAt: new \DateTimeImmutable('2026-05-07T00:00:00+00:00'),
            patientAgeYears: 55,
            patientSex: 'Male',
        );

        return new VerifiedBundle($evidence, VerificationStatus::Supported, [], 'test');
    }

    private static function extractedFacts(): ExtractedFacts
    {
        return new ExtractedFacts(
            docType: ExtractedFacts::DOC_TYPE_LAB_PDF,
            sourceDocHash: str_repeat('a', 64),
            documentId: 30007,
            payload: [
                'tests' => [[
                    'fact_id' => '8-test-1',
                    'test_name' => 'Total cholesterol',
                    'value' => '238',
                    'unit' => 'mg/dL',
                    'observed_at' => '2026-04-30',
                ]],
            ],
            promptVersion: 'v1.1',
            modelId: 'fake-sonnet',
            extractedAt: new \DateTimeImmutable('2026-05-07T00:00:00+00:00'),
            cacheHit: false,
            inputTokens: 10,
            outputTokens: 5,
            latencyMs: 1.0,
            costUsd: 0.001,
            factCount: 1,
            hasAmbiguity: false,
        );
    }

    private static function retrieval(): EvidenceRetrievalBatch
    {
        return new EvidenceRetrievalBatch(
            chunks: [[
                'chunk_id' => 12,
                'chunk_text' => 'ADA Standards: metformin is described as first-line therapy for T2DM.',
                'source_doc' => 'ADA Standards',
                'page_or_section' => 'gl-12',
                'score' => 9.0,
                'rationale' => 'Relevant medication rule.',
            ], [
                'chunk_id' => 8,
                'chunk_text' => 'Total cholesterol 238 mg/dL observed 2026-04-30.',
                'source_doc' => 'patient_fact:30007',
                'page_or_section' => 'pf-42-8',
                'score' => 0.82,
                'rationale' => 'Relevant patient history fact.',
            ]],
            modelId: 'fake-haiku',
            latencyMs: 10.0,
            inputTokens: 10,
            outputTokens: 5,
            costUsd: 0.001,
        );
    }
}
