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
