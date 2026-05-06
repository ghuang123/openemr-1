<?php

/**
 * CriticAdapterTest — isolated coverage for CriticAdapter.
 *
 * Three cases:
 *   1. Pass-through — synthesis with no validation issues, verdict.passed=true.
 *   2. Fabrication blocked — synthesis with a FabricatedVitalOrLab violation,
 *      verdict.passed=false, code present, fallback non-empty.
 *   3. Missing VerifiedBundle — supervisor context without bundle, asserts
 *      pass-through + WARNING in the logger.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Critic;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Validation\ViolationKind;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use OpenEMR\ClinicalCoPilot\W2\Critic\CriticAdapter;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\DocumentToExtract;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\SupervisorContext;
use OpenEMR\ClinicalCoPilot\W2\Synthesis\SynthesisResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class CriticAdapterTest extends TestCase
{
    private PostGenerationValidator $validator;
    private VerificationLayer $verificationLayer;

    protected function setUp(): void
    {
        $this->validator         = new PostGenerationValidator(new NullLogger());
        $this->verificationLayer = new VerificationLayer(new NullLogger());
    }

    /**
     * Case 1: synthesis text passes all validator rules → verdict.passed=true,
     * no violation codes, no fallback text.
     */
    public function testPassThroughVerdict_CleanSynthesisPassesValidation(): void
    {
        $adapter = new CriticAdapter($this->validator, new NullLogger());
        $bundle  = $this->makeBundle(
            medications: [$this->med('Lisinopril', '2020-01-01', null)],
        );
        $context = $this->makeContext(bundle: $bundle);

        // Clean output — no rule violations expected.
        $synthesis = $this->makeSynthesis(
            'Lisinopril is listed in the chart since 2020-01-01. No date gaps noted.',
        );

        $verdict = $adapter->inspect($synthesis, $context);

        self::assertTrue($verdict->passed, 'Clean synthesis must yield a passing verdict');
        self::assertSame([], $verdict->violationCodes, 'No violation codes on pass');
        self::assertNull($verdict->deterministicFallbackText, 'No fallback text on pass');
    }

    /**
     * Case 2: synthesis text contains a fabricated vital value absent from the
     * evidence bundle → verdict.passed=false, FabricatedVitalOrLab code present,
     * fallback text is non-empty.
     */
    public function testFabricationBlocked_FabricatedVitalYieldsFailVerdict(): void
    {
        $adapter = new CriticAdapter($this->validator, new NullLogger());
        // Bundle has no vitals — so any BP value in the output is fabricated.
        $bundle  = $this->makeBundle();
        $context = $this->makeContext(bundle: $bundle);

        // Synthesis output contains a blood-pressure value not in evidence.
        $synthesis = $this->makeSynthesis(
            'Patient BP 145/90 today, slightly elevated. Recommend follow-up.',
        );

        $verdict = $adapter->inspect($synthesis, $context);

        self::assertFalse($verdict->passed, 'Fabricated vital must yield a failing verdict');
        self::assertContains(
            ViolationKind::FabricatedVitalOrLab->value,
            $verdict->violationCodes,
            'FabricatedVitalOrLab code must appear in violationCodes',
        );
        self::assertNotNull($verdict->deterministicFallbackText, 'Fallback text must be non-null on fail');
        self::assertNotEmpty($verdict->deterministicFallbackText, 'Fallback text must be non-empty on fail');
    }

    /**
     * Case 3: SupervisorContext has no VerifiedBundle → critic returns a
     * pass-through verdict (passed=true) and emits a WARNING to the logger.
     *
     * D12 assertion: the log context must contain `pid_hash` (SHA-256 prefix)
     * and must NOT contain the raw `pid` key — per D12 PHI discipline.
     */
    public function testMissingBundle_PassThroughWithWarningLog(): void
    {
        $captureLogger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /** @var list<array<string, mixed>> */
            public array $warningContexts = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[]        = (string) $message;
                    $this->warningContexts[] = $context;
                }
            }
        };

        $adapter  = new CriticAdapter($this->validator, $captureLogger);
        // Context has no VerifiedBundle (default null). pid=42 per makeContext().
        $context  = $this->makeContext(bundle: null);
        $synthesis = $this->makeSynthesis('BP 145/90 today — this would fail if bundle were present.');

        $verdict = $adapter->inspect($synthesis, $context);

        self::assertTrue($verdict->passed, 'No bundle → pass-through verdict');
        self::assertSame([], $verdict->violationCodes, 'No codes on pass-through');
        self::assertNull($verdict->deterministicFallbackText, 'No fallback on pass-through');

        self::assertNotEmpty($captureLogger->warnings, 'A WARNING must be logged when bundle is absent');
        $warnText = implode(' ', $captureLogger->warnings);
        self::assertStringContainsStringIgnoringCase('VerifiedBundle', $warnText, 'Warning must mention VerifiedBundle');

        // D12: log context must contain pid_hash, NOT raw pid.
        self::assertNotEmpty($captureLogger->warningContexts, 'Warning context must be captured');
        $logCtx = $captureLogger->warningContexts[0];

        self::assertArrayHasKey('pid_hash', $logCtx, 'D12: log context must contain pid_hash');
        self::assertArrayNotHasKey('pid', $logCtx, 'D12: raw pid must NOT appear in log context');

        // pid=42, SHA-256 of "42" prefix (first 12 hex chars).
        $expectedHash = SourceListService::pidHash(42);
        self::assertSame($expectedHash, $logCtx['pid_hash'], 'pid_hash must match SourceListService::pidHash(42)');

        // Sanity-check: the hash is a 12-char hex string (48-bit prefix).
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $logCtx['pid_hash'], 'pid_hash must be 12 hex chars');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeContext(?VerifiedBundle $bundle): SupervisorContext
    {
        return new SupervisorContext(
            pid: 42,
            doctorQuestion: null,
            justUploadedDocId: null,
            unextractedDocuments: [],
            hasAbnormalChartLabs: false,
            verifiedBundle: $bundle,
        );
    }

    private function makeSynthesis(string $text): SynthesisResult
    {
        return new SynthesisResult(
            briefingText: $text,
            modelId:      'fake-sonnet-4-6',
            latencyMs:    100.0,
            inputTokens:  1000,
            outputTokens: 200,
            costUsd:      0.005,
            usedFallback: false,
        );
    }

    /**
     * @param list<array<string, mixed>> $medications
     * @param list<array<string, mixed>> $allergies
     */
    private function makeBundle(
        array $medications = [],
        array $allergies   = [],
    ): VerifiedBundle {
        $evidence = new EvidenceBundle(
            pid: 42,
            medications: $medications,
            allergies: $allergies,
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-01-01T00:00:00Z'),
        );

        return $this->verificationLayer->verify($evidence);
    }

    /**
     * @return array<string, mixed>
     */
    private function med(string $title, ?string $begdate, ?string $enddate, int $id = 1): array
    {
        return [
            'id'       => $id,
            'title'    => $title,
            'begdate'  => $begdate,
            'enddate'  => $enddate,
            'dosage'   => null,
            'route'    => null,
            'size'     => null,
            'interval' => null,
            'drug_id'  => null,
            'active'   => null,
        ];
    }
}
