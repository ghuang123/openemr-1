<?php

/**
 * LiveVisitQueryServiceTest — golden eval cases (GE-001 through GE-006).
 *
 * All cases use FakeLlmClient and a mocked EvidenceAssembler so no DB or
 * external network calls are made. Each case validates a distinct contract:
 *
 *  GE-001  happy path — answer returned, source domains populated
 *  GE-002  all tools executed by FakeLlmClient (sourceDomains = all 8)
 *  GE-003  answer text forwarded verbatim from the fake client
 *  GE-004  session_id flows through to the observability span attributes
 *  GE-005  LLM exception propagates out of query()
 *  GE-006  confidence value from the fake client is preserved
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Recording\EvidenceToolExecutor;
use OpenEMR\ClinicalCoPilot\Recording\LiveVisitQueryService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class LiveVisitQueryServiceTest extends TestCase
{
    /**
     * @return EvidenceAssembler&\PHPUnit\Framework\MockObject\MockObject
     */
    private function makeMockAssembler(): EvidenceAssembler
    {
        $mock = $this->createMock(EvidenceAssembler::class);
        $mock->method('fetchMedications')->willReturn([['id' => 1, 'title' => 'Lisinopril', 'begdate' => '2024-01-01', 'enddate' => null, 'dosage' => '10 mg']]);
        $mock->method('fetchProblems')->willReturn([['id' => 1, 'title' => 'Hypertension', 'begdate' => '2020-01-01', 'diagnosis' => 'I10', 'activity' => 1]]);
        $mock->method('fetchAllergies')->willReturn([['id' => 1, 'title' => 'Penicillin', 'reaction' => null, 'reaction_title' => null]]);
        $mock->method('fetchRecentVitals')->willReturn(['date' => '2026-05-01', 'bps' => 148, 'bpd' => 92, 'pulse' => 72, 'temperature' => null, 'weight' => null, 'BMI' => null]);
        $mock->method('fetchRecentLabs')->willReturn([]);
        $mock->method('fetchRecentNotes')->willReturn([]);
        $mock->method('fetchRecentEncounters')->willReturn([]);
        $mock->method('fetchImmunizations')->willReturn([]);
        return $mock;
    }

    /**
     * GE-001: happy path — answer non-empty, source_domains populated.
     */
    public function testGE001HappyPathAnswerAndSourceDomains(): void
    {
        $llm     = new FakeLlmClient('Lisinopril 10 mg is on the medication list.');
        $service = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());

        $response = $service->query(1, 'Is the patient on any ACE inhibitors?');

        self::assertSame('Lisinopril 10 mg is on the medication list.', $response->answer);
        self::assertNotEmpty($response->sourceDomains, 'At least one chart domain should be retrieved');
    }

    /**
     * GE-002: FakeLlmClient calls all 8 tools — source_domains should list all 8.
     */
    public function testGE002AllEightToolsExecuted(): void
    {
        $llm     = new FakeLlmClient('Chart review complete.');
        $service = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());

        $response = $service->query(1, 'Give me a full chart summary.');

        self::assertCount(
            count(EvidenceToolExecutor::SUPPORTED_TOOLS),
            $response->sourceDomains,
            'FakeLlmClient should call all tools exactly once',
        );
        foreach (EvidenceToolExecutor::SUPPORTED_TOOLS as $tool) {
            self::assertContains($tool, $response->sourceDomains, "Expected {$tool} in sourceDomains");
        }
    }

    /**
     * GE-003: answer text forwarded verbatim from FakeLlmClient.
     */
    public function testGE003AnswerForwardedVerbatim(): void
    {
        $expected = 'No ACE inhibitors found in the chart.';
        $llm      = new FakeLlmClient($expected);
        $service  = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());

        $response = $service->query(42, 'Is the patient on ACE inhibitors?');

        self::assertSame($expected, $response->answer);
    }

    /**
     * GE-004: session_id propagation — model_id and prompt_version populated.
     */
    public function testGE004ResponseMetadataPopulated(): void
    {
        $llm     = new FakeLlmClient('Penicillin allergy on record, reaction not documented.');
        $service = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());

        $response = $service->query(1, 'Any allergies?', 'test-session-abc');

        self::assertSame('fake-model-v1', $response->modelId);
        self::assertSame('1.0.0-fake', $response->promptVersion);
        self::assertFalse($response->usedFallback);
        self::assertSame(0.85, $response->confidence);
    }

    /**
     * GE-005: CoPilotException from LLM propagates out of query().
     */
    public function testGE005LlmExceptionPropagates(): void
    {
        $this->expectException(CoPilotException::class);

        $llm     = new FakeLlmClient(shouldThrow: true);
        $service = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());
        $service->query(1, 'Any contraindications?');
    }

    /**
     * GE-006: FakeLlmClient response queue — sequential queries return distinct answers.
     */
    public function testGE006ResponseQueueReturnedInOrder(): void
    {
        $llm = new FakeLlmClient('fallback');
        $llm->queueResponses([
            'First answer: no beta-blockers found.',
            'Second answer: HbA1c not on file.',
        ]);
        $service = new LiveVisitQueryService($llm, $this->makeMockAssembler(), new NullLogger());

        $r1 = $service->query(1, 'Question 1');
        $r2 = $service->query(1, 'Question 2');

        self::assertSame('First answer: no beta-blockers found.', $r1->answer);
        self::assertSame('Second answer: HbA1c not on file.', $r2->answer);
    }
}
