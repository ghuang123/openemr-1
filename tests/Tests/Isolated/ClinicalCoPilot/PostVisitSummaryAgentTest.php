<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceFactory;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Llm\FakeLlmClient;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\PostVisit\PostVisitSummaryAgent;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class PostVisitSummaryAgentTest extends TestCase
{
    public function testValidJsonProposalSetPopulatesRequiredFieldsAndSpanAttributes(): void
    {
        $llm = new FakeLlmClient($this->validMedicationProposalJson());
        $observability = new RecordingObservabilityService();
        $agent = $this->buildAgent($llm, $observability, 'Doctor discussed lisinopril adjustment.');

        $result = $agent->summarizeVisit(7, 1, 'session-1', str_repeat('a', 32));

        $this->assertSame('1.0.0', $result['schema_version']);
        $this->assertSame(7, $result['patient_pid']);
        $this->assertSame(1, $result['user_id']);
        $this->assertIsString($result['trace_id']);
        $this->assertCount(1, $result['proposals']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $result['proposals'][0]['proposal_id']
        );

        $this->assertSame(1, (int) ($observability->attributes['openemr.copilot.proposal_count'] ?? 0));
        $this->assertSame('medication', $observability->attributes['openemr.copilot.proposal_categories'] ?? null);
        $this->assertSame('fake-model-v1', $observability->attributes['gen_ai.request.model'] ?? null);
    }

    public function testInvalidJsonRetriesThenReturnsFallback(): void
    {
        $llm = new FakeLlmClient('invalid-json');
        $llm->queueResponses(['{bad', '{"not":"proposal_set"}']);
        $observability = new RecordingObservabilityService();
        $agent = $this->buildAgent($llm, $observability, 'Transcript has useful content');

        $result = $agent->summarizeVisit(7, 1, 'session-2', str_repeat('b', 32));

        $this->assertCount(0, $result['proposals']);
        $this->assertStringContainsString('Structured proposal generation failed', $result['summary_text']);
        $this->assertSame(2, $llm->getCallCount());
        $this->assertContains('clinical_copilot.post_visit.schema_violation', $observability->events);
    }

    public function testEmptyTranscriptReturnsEmptyProposalsWithoutLlmCall(): void
    {
        $llm = new FakeLlmClient($this->validMedicationProposalJson());
        $observability = new RecordingObservabilityService();
        $agent = $this->buildAgent($llm, $observability, '');

        $result = $agent->summarizeVisit(7, 1, 'session-3', str_repeat('c', 32));

        $this->assertCount(0, $result['proposals']);
        $this->assertSame(0, $llm->getCallCount());
    }

    public function testLlmExceptionReturnsGracefulFallback(): void
    {
        $llm = new FakeLlmClient(shouldThrow: true);
        $observability = new RecordingObservabilityService();
        $agent = $this->buildAgent($llm, $observability, 'Doctor discussed care plan updates.');

        $result = $agent->summarizeVisit(7, 1, 'session-4', str_repeat('d', 32));

        $this->assertCount(0, $result['proposals']);
        $this->assertStringContainsString('internal error', strtolower($result['summary_text']));
    }

    public function testVitalProposalSetsEncounterIdFromLookup(): void
    {
        $llm = new FakeLlmClient($this->validVitalProposalJson());
        $observability = new RecordingObservabilityService();
        $agent = $this->buildAgent($llm, $observability, 'BP one fifty over ninety five and pulse seventy four.', 412);

        $result = $agent->summarizeVisit(7, 1, 'session-5', str_repeat('e', 32));

        $this->assertSame(412, $result['encounter_id']);
        $this->assertSame('vital', $result['proposals'][0]['category']);
    }

    private function buildAgent(
        FakeLlmClient $llm,
        RecordingObservabilityService $observability,
        string $transcript,
        ?int $encounterId = null,
    ): TestablePostVisitSummaryAgent {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            }
        };

        $factory = new EvidenceSourceFactory($clock, new NullLogger());

        return new TestablePostVisitSummaryAgent(
            evidenceAssembler: $factory->forPatient(7),
            llmClient: $llm,
            observability: $observability,
            logger: new NullLogger(),
            transcript: $transcript,
            chartContext: '{"medications":[]}',
            encounterId: $encounterId
        );
    }

    private function validMedicationProposalJson(): string
    {
        return (string) json_encode([
            'summary_text' => 'Visit reviewed blood pressure and medication adherence.',
            'proposals' => [[
                'category' => 'medication',
                'operation' => 'modify',
                'rationale' => 'Dose adjustment discussed due to elevated home blood pressure readings.',
                'evidence_quote' => 'Doctor said increase lisinopril to twenty milligrams daily.',
                'fields' => [
                    'title' => 'Lisinopril',
                    'dosage' => '20mg',
                ],
            ]],
        ]);
    }

    private function validVitalProposalJson(): string
    {
        return (string) json_encode([
            'summary_text' => 'Visit included new vital signs.',
            'proposals' => [[
                'category' => 'vital',
                'operation' => 'add',
                'rationale' => 'Vital signs captured during intake.',
                'evidence_quote' => 'Blood pressure 150 over 95 and pulse 74 recorded today.',
                'fields' => [
                    'bps' => 150,
                    'bpd' => 95,
                    'pulse' => 74,
                    'measurement_at_utc' => '2026-05-01T18:00:00Z',
                ],
            ]],
        ]);
    }
}

final class TestablePostVisitSummaryAgent extends PostVisitSummaryAgent
{
    public function __construct(
        EvidenceSourceInterface $evidenceAssembler,
        FakeLlmClient $llmClient,
        ObservabilityServiceInterface $observability,
        NullLogger $logger,
        private readonly string $transcript,
        private readonly string $chartContext,
        private readonly ?int $encounterId,
    ) {
        // Until Phase 2.4 widens PostVisitSummaryAgent's own ctor to accept
        // EvidenceSourceInterface, narrow back to the concrete legacy type.
        // The factory under default flag returns EvidenceAssembler, so the
        // narrow is total at runtime in this test.
        \assert($evidenceAssembler instanceof EvidenceAssembler);
        parent::__construct($evidenceAssembler, $llmClient, $observability, $logger);
    }

    protected function fetchTranscript(string $sessionId): string
    {
        return $this->transcript;
    }

    protected function buildChartContext(int $pid): string
    {
        return $this->chartContext;
    }

    protected function latestEncounterId(int $pid): ?int
    {
        return $this->encounterId;
    }
}

final class RecordingObservabilityService implements ObservabilityServiceInterface
{
    /** @var array<string, mixed> */
    public array $attributes = [];
    /** @var list<string> */
    public array $events = [];

    public function isEnabled(): bool
    {
        return true;
    }

    public function trace(
        string $spanName,
        callable $callback,
        array $attributes = [],
        int $spanKind = 0,
    ): mixed {
        $this->attributes = array_merge($this->attributes, $attributes);
        return $callback();
    }

    public function addEvent(string $eventName, array $attributes = []): void
    {
        $this->events[] = $eventName;
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function setCurrentSpanAttributes(array $attributes): void
    {
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function currentTraceId(): ?string
    {
        return '0123456789abcdef0123456789abcdef';
    }

    /** @var list<array{name:string,value:float|int|string,dataType:string,traceId:?string,discriminator:?string}> */
    public array $scores = [];

    public function emitTraceScore(
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $traceId = null,
        ?string $discriminator = null,
    ): void {
        $this->scores[] = [
            'name' => $name,
            'value' => $value,
            'dataType' => $dataType,
            'traceId' => $traceId,
            'discriminator' => $discriminator,
        ];
    }
}
