<?php

/**
 * IntakeExtractorTest (live) — drives the W2 Stage 1 pipeline against the
 * real Anthropic Messages API across all 8 committed fixtures:
 *
 *   tests/eval/fixtures/lab_pdfs/p01–p04 (4 files, mix of PDF + PNG)
 *   tests/eval/fixtures/intake_forms/p01–p04 (4 files, mix of PDF + PNG)
 *
 * Cost: ~$0.20 for one full pass of all 8 fixtures (cache miss path).
 * The D14 cache makes re-runs free.
 *
 * Skipped when:
 *   - ANTHROPIC_API_KEY is missing or "mock-key"
 *   - The W2_LIVE_TEST=1 gate is not set (default: skip)
 *
 * The skip-by-default is intentional: this test exists to PROVE the V3
 * deliverable and is run on demand by the developer / orchestrator. It is
 * not a CI gate — that role belongs to the V6 eval harness.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Llm\AnthropicClient;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Fhir\FhirObservationProjector;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\InMemoryExtractionCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class IntakeExtractorTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__ . '/../../../eval/fixtures';

    protected function setUp(): void
    {
        $apiKey = getenv('ANTHROPIC_API_KEY');
        if (!is_string($apiKey) || $apiKey === '' || $apiKey === 'mock-key') {
            self::markTestSkipped('ANTHROPIC_API_KEY not set; live extraction test skipped.');
        }
        if (getenv('W2_LIVE_TEST') !== '1') {
            self::markTestSkipped('W2_LIVE_TEST=1 not set; live extraction test skipped (cost gate).');
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fixtureProvider(): iterable
    {
        // Identity-check substring is the family name only — labs and intake
        // forms commonly print "LAST, FIRST" and the lab boundary check just
        // needs the surname to match the originating fixture.
        yield 'p01-chen-lipid-panel.pdf'  => ['lab_pdfs/p01-chen-lipid-panel.pdf',  ExtractedFacts::DOC_TYPE_LAB_PDF,     'Chen'];
        yield 'p02-whitaker-cbc.pdf'      => ['lab_pdfs/p02-whitaker-cbc.pdf',      ExtractedFacts::DOC_TYPE_LAB_PDF,     'Whitaker'];
        yield 'p03-reyes-hba1c.png'       => ['lab_pdfs/p03-reyes-hba1c.png',       ExtractedFacts::DOC_TYPE_LAB_PDF,     'Reyes'];
        yield 'p04-kowalski-cmp.pdf'      => ['lab_pdfs/p04-kowalski-cmp.pdf',      ExtractedFacts::DOC_TYPE_LAB_PDF,     'Kowalski'];
        yield 'p01-chen-intake-typed.pdf' => ['intake_forms/p01-chen-intake-typed.pdf', ExtractedFacts::DOC_TYPE_INTAKE_FORM, 'Chen'];
        yield 'p02-whitaker-intake.pdf'   => ['intake_forms/p02-whitaker-intake.pdf',   ExtractedFacts::DOC_TYPE_INTAKE_FORM, 'Whitaker'];
        yield 'p03-reyes-intake.png'      => ['intake_forms/p03-reyes-intake.png',      ExtractedFacts::DOC_TYPE_INTAKE_FORM, 'Reyes'];
        yield 'p04-kowalski-intake.png'   => ['intake_forms/p04-kowalski-intake.png',   ExtractedFacts::DOC_TYPE_INTAKE_FORM, 'Kowalski'];
    }

    #[DataProvider('fixtureProvider')]
    public function testExtractsFixtureAgainstRealApi(string $relativePath, string $docType, string $expectedNameSubstring): void
    {
        $fixture = self::FIXTURES_DIR . '/' . $relativePath;
        self::assertFileExists($fixture, "Fixture must be committed: $relativePath");

        $extractor = $this->makeRealExtractor();

        $facts = $extractor->extract(
            filePath: $fixture,
            docType: $docType,
            documentId: 1000 + abs(crc32($relativePath)),
            pid: 1,
        );

        self::assertSame($docType, $facts->docType);
        self::assertSame(64, strlen($facts->sourceDocHash));
        self::assertNotEmpty($facts->payload, "Payload must be non-empty for $relativePath");
        self::assertSame(IntakeExtractor::PROMPT_VERSION, $facts->promptVersion);

        $patient = $facts->patient();
        self::assertIsArray($patient, "Patient/demographics block must extract for $relativePath");
        $name = is_string($patient['full_name'] ?? null) ? (string) $patient['full_name'] : '';
        self::assertNotSame('', $name, "Patient name must extract for $relativePath");
        self::assertStringContainsStringIgnoringCase(
            $expectedNameSubstring,
            $name,
            "Extracted name '$name' must mention '$expectedNameSubstring' (fixture identity check)"
        );

        if ($docType === ExtractedFacts::DOC_TYPE_LAB_PDF) {
            self::assertGreaterThanOrEqual(1, $facts->factCount, 'Lab PDF must yield at least one test row');
            $observations = (new FhirObservationProjector())->project($facts);
            self::assertCount($facts->factCount, $observations);
            foreach ($observations as $obs) {
                self::assertNotSame('', $obs->derivedFrom);
                self::assertStringStartsWith('DocumentReference/', $obs->derivedFrom);
            }
        }

        // Specific Chen-shellfish ambiguity assertion is the canonical V3 sad-path:
        // the model must NOT auto-confirm the ambiguous allergy.
        if ($relativePath === 'intake_forms/p01-chen-intake-typed.pdf') {
            self::assertTrue(
                $facts->hasAmbiguity,
                'Chen intake form must surface ambiguity_flag=true for the shellfish allergy entry'
            );
        }
    }

    public function testIdempotency(): void
    {
        $fixture = self::FIXTURES_DIR . '/lab_pdfs/p01-chen-lipid-panel.pdf';
        self::assertFileExists($fixture);

        $cache = new InMemoryExtractionCache();
        $extractor = $this->makeRealExtractor($cache);

        $first  = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 4242, 1);
        $second = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 5555, 1);

        self::assertFalse($first->cacheHit);
        self::assertTrue($second->cacheHit, 'Same PDF bytes must hit cache on second call');
        self::assertSame(1, $cache->size(), 'No duplicate cache rows');
        self::assertSame($first->sourceDocHash, $second->sourceDocHash);
    }

    private function makeRealExtractor(?InMemoryExtractionCache $cache = null): IntakeExtractor
    {
        $apiKey = (string) getenv('ANTHROPIC_API_KEY');
        $client = new AnthropicClient($apiKey, new NullLogger());
        return new IntakeExtractor(
            anthropic: $client,
            schemaLoader: new SchemaLoader(self::repoSchemasDir()),
            validator: new JsonSchemaValidator(),
            cache: $cache ?? new InMemoryExtractionCache(),
            logger: new NullLogger(),
        );
    }

    private static function repoSchemasDir(): string
    {
        // tests/Tests/E2e/ClinicalCoPilot/IntakeExtractorTest.php
        // → repo root is 4 levels up.
        return dirname(__DIR__, 4) . '/schemas';
    }
}
