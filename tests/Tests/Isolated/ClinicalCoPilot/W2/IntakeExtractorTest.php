<?php

/**
 * IntakeExtractorTest — happy/sad path coverage for V3 Stage 1 ingestion.
 *
 * Verified behaviours (no API key required):
 *   - Lab PDF extraction round-trips through schema validation, cache, and
 *     FHIR projection.
 *   - Re-extracting the same fixture file returns a cache hit; the LLM is
 *     called exactly once.
 *   - The Chen intake form's deliberately ambiguous shellfish allergy entry
 *     surfaces as `hasAmbiguity = true`.
 *   - A schema-violating model output is rejected with CoPilotException.
 *   - FhirObservationProjector returns one Observation per lab test, each
 *     with derivedFrom → DocumentReference/{document_id}.
 *
 * The live E2E test (in tests/Tests/E2e/...) covers the real Anthropic API
 * path against the 8 committed fixtures; this isolated suite covers the
 * orchestration logic without burning Anthropic credits or requiring Docker.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Fhir\FhirObservationProjector;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class IntakeExtractorTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__ . '/../../../../eval/fixtures';

    public function testLabPdfExtractionPersistsAndProjectsToObservations(): void
    {
        $fixture = self::FIXTURES_DIR . '/lab_pdfs/p01-chen-lipid-panel.pdf';
        self::assertFileExists($fixture, 'Lipid-panel fixture must be committed');

        $payload   = $this->validLabPdfPayload();
        $fakeLlm   = new FakeDocumentExtractorClient(payload: $payload);
        $cache     = new InMemoryExtractionCache();
        $extractor = $this->makeExtractor($fakeLlm, $cache);

        $facts = $extractor->extract(
            filePath: $fixture,
            docType: ExtractedFacts::DOC_TYPE_LAB_PDF,
            documentId: 4242,
            pid: 1,
        );

        self::assertSame(ExtractedFacts::DOC_TYPE_LAB_PDF, $facts->docType);
        self::assertFalse($facts->cacheHit, 'First extraction must be a cache miss');
        self::assertSame(64, strlen($facts->sourceDocHash), 'sourceDocHash must be SHA-256 hex');
        self::assertSame(2, $facts->factCount, 'fact_count must equal number of tests in payload');
        self::assertFalse($facts->hasAmbiguity);
        self::assertSame(1, $cache->writes(), 'Cache must be written on miss');
        self::assertSame(1, $fakeLlm->getCallCount());

        // Server stamps trusted metadata, overwriting whatever the model said.
        $meta = $facts->payload['extraction_metadata'] ?? [];
        self::assertIsArray($meta);
        self::assertSame($facts->sourceDocHash, $meta['source_doc_hash']);
        self::assertSame(IntakeExtractor::PROMPT_VERSION, $meta['prompt_version']);

        // Project to FHIR Observations and verify the round-trip linkage.
        $observations = (new FhirObservationProjector())->project($facts);
        self::assertCount(2, $observations);
        foreach ($observations as $obs) {
            self::assertSame('DocumentReference/4242', $obs->derivedFrom);
            $arr = $obs->toArray();
            self::assertSame('Observation', $arr['resourceType']);
            self::assertSame([['reference' => 'DocumentReference/4242']], $arr['derivedFrom']);
        }
    }

    public function testReExtractionReturnsCacheHitWithoutCallingLlm(): void
    {
        $fixture = self::FIXTURES_DIR . '/lab_pdfs/p01-chen-lipid-panel.pdf';
        $payload = $this->validLabPdfPayload();
        $fakeLlm = new FakeDocumentExtractorClient(payload: $payload);
        $cache   = new InMemoryExtractionCache();
        $extractor = $this->makeExtractor($fakeLlm, $cache);

        $first  = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 1, 1);
        $second = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 99, 1);

        self::assertFalse($first->cacheHit);
        self::assertTrue($second->cacheHit, 'Second call with same hash must hit cache');
        self::assertSame(1, $fakeLlm->getCallCount(), 'LLM must NOT be re-invoked on cache hit');
        self::assertSame(1, $cache->size(), 'Cache must hold exactly one row (idempotent SHA-256 key)');
        self::assertSame($first->sourceDocHash, $second->sourceDocHash);

        // documentId is refreshed on cache hit so the FHIR projector points
        // at the *new* upload event, not the original one.
        self::assertSame(99, $second->documentId);
    }

    public function testIntakeFormAmbiguityFlagSurfaces(): void
    {
        $fixture = self::FIXTURES_DIR . '/intake_forms/p01-chen-intake-typed.pdf';
        self::assertFileExists($fixture, 'Chen intake fixture must be committed');

        $payload   = $this->validIntakeFormPayloadWithAmbiguousAllergy();
        $fakeLlm   = new FakeDocumentExtractorClient(payload: $payload);
        $cache     = new InMemoryExtractionCache();
        $extractor = $this->makeExtractor($fakeLlm, $cache);

        $facts = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_INTAKE_FORM, 7, 1);

        self::assertTrue(
            $facts->hasAmbiguity,
            'Chen shellfish allergy must surface as hasAmbiguity=true so the briefing flags it instead of auto-confirming'
        );
        // factCount should sum the four medically meaningful arrays.
        self::assertSame(2, $facts->factCount, '1 medication + 1 allergy in fixture payload');
    }

    public function testSchemaInvalidPayloadIsRejected(): void
    {
        $fixture = self::FIXTURES_DIR . '/lab_pdfs/p01-chen-lipid-panel.pdf';
        // Required `tests` array missing → schema rejection.
        $invalid = $this->validLabPdfPayload();
        unset($invalid['tests']);

        $fakeLlm   = new FakeDocumentExtractorClient(payload: $invalid);
        $cache     = new InMemoryExtractionCache();
        $extractor = $this->makeExtractor($fakeLlm, $cache);

        $this->expectException(CoPilotException::class);
        $this->expectExceptionMessageMatches('/JSON Schema validation/');

        $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 1, 1);
    }

    public function testKnownDemoFixtureFallsBackWhenProviderUnavailable(): void
    {
        $fixture = self::FIXTURES_DIR . '/demo/p37-bailey-cmp.pdf';
        self::assertFileExists($fixture, 'Bailey CMP demo fixture must be committed');

        $fakeLlm = new FakeDocumentExtractorClient(
            payload: $this->validLabPdfPayload(),
            shouldThrow: true,
        );
        $cache = new InMemoryExtractionCache();
        $extractor = $this->makeExtractor($fakeLlm, $cache);

        $facts = $extractor->extract($fixture, ExtractedFacts::DOC_TYPE_LAB_PDF, 30003, 37);

        self::assertSame('demo-fixture-fallback', $facts->modelId);
        self::assertSame(3, $facts->factCount);
        self::assertSame('Cameron Bailey', $facts->payload['patient']['full_name'] ?? null);
        self::assertSame('Glucose', $facts->payload['tests'][0]['test_name'] ?? null);
        self::assertSame(102, $facts->payload['tests'][0]['value'] ?? null);
        self::assertSame(1, $cache->writes(), 'Fallback extraction must still persist into the extraction cache');
    }

    private function makeExtractor(
        FakeDocumentExtractorClient $llm,
        InMemoryExtractionCache $cache,
    ): IntakeExtractor {
        return new IntakeExtractor(
            anthropic: $llm,
            schemaLoader: new SchemaLoader(self::repoSchemasDir()),
            validator: new JsonSchemaValidator(),
            cache: $cache,
            logger: new NullLogger(),
        );
    }

    private static function repoSchemasDir(): string
    {
        // tests/Tests/Isolated/ClinicalCoPilot/W2/IntakeExtractorTest.php
        // → repo root is 5 levels up.
        return dirname(__DIR__, 5) . '/schemas';
    }

    /**
     * @return array<string, mixed>
     */
    private function validLabPdfPayload(): array
    {
        return [
            'patient' => [
                'full_name' => 'Margaret Chen',
                'dob'       => '1968-04-15',
                'sex'       => 'F',
                'mrn'       => 'MRN-2026-04481',
                'phone'     => null,
                'address'   => null,
                'citation'  => $this->cite('lab_pdf', '4242', 'p1', '/patient', 'Margaret Chen'),
            ],
            'panel' => [
                'name'          => 'Lipid Panel with Direct LDL',
                'loinc_code'    => '57698-3',
                'lab_name'      => 'Pacific Diagnostics Lab',
                'accession_id'  => 'PD-12345',
                'report_status' => 'FINAL',
                'citation'      => $this->cite('lab_pdf', '4242', 'p1', '/panel', 'Lipid Panel'),
            ],
            'specimen' => [
                'type'           => 'Serum, SST',
                'fasting'        => true,
                'collected_date' => '2026-04-30T08:30:00+00:00',
                'received_date'  => null,
                'citation'       => $this->cite('lab_pdf', '4242', 'p1', '/specimen', '2026-04-30'),
            ],
            'tests' => [
                [
                    'test_name'              => 'LDL Cholesterol',
                    'loinc_code'             => '13457-7',
                    'value'                  => 142,
                    'unit'                   => 'mg/dL',
                    'reference_range'        => 'Optimal <100',
                    'abnormal_flag'          => 'H',
                    'method'                 => 'Friedewald',
                    'extraction_confidence'  => 0.98,
                    'citation'               => $this->cite('lab_pdf', '4242', 'p1', '/tests/0/value', '142'),
                ],
                [
                    'test_name'              => 'HDL Cholesterol',
                    'loinc_code'             => '2085-9',
                    'value'                  => 48,
                    'unit'                   => 'mg/dL',
                    'reference_range'        => 'Female ≥50',
                    'abnormal_flag'          => 'L',
                    'method'                 => 'Direct',
                    'extraction_confidence'  => 0.97,
                    'citation'               => $this->cite('lab_pdf', '4242', 'p1', '/tests/1/value', '48'),
                ],
            ],
            'interpretive_comments' => null,
            // server-stamped fields are required by the schema; the extractor
            // overwrites them, but we put placeholders so the model output
            // we feed in is a valid lab_pdf shape if used standalone.
            'extraction_metadata' => [
                'model'            => 'claude-sonnet-4-6',
                'prompt_version'   => 'v1',
                'extracted_at'     => '2026-05-04T20:00:00+00:00',
                'source_doc_hash'  => str_repeat('a', 64),
                'ocr_crosscheck_status' => null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validIntakeFormPayloadWithAmbiguousAllergy(): array
    {
        return [
            'demographics' => [
                'full_name' => 'Margaret Chen',
                'dob'       => '1968-04-15',
                'sex'       => 'F',
                'citation'  => $this->cite('intake_form', '7', 'p1', '/demographics', 'Margaret Chen'),
            ],
            'chief_concern' => [
                'text'     => 'Annual checkup, follow-up on cholesterol',
                'citation' => $this->cite('intake_form', '7', 'p1', '/chief_concern', 'Annual checkup'),
            ],
            'current_medications' => [
                [
                    'name'             => 'Atorvastatin',
                    'dose'             => '20mg',
                    'route_frequency'  => 'PO daily',
                    'rxnorm_code'      => '83367',
                    'citation'         => $this->cite('intake_form', '7', 'p1', '/current_medications/0', 'Atorvastatin 20mg'),
                ],
            ],
            'allergies' => [
                [
                    'substance'       => 'shellfish',
                    'reaction'        => 'itchy?',
                    'severity'        => 'Unknown',
                    'ambiguity_flag'  => true,
                    'citation'        => $this->cite('intake_form', '7', 'p1', '/allergies/0', 'shellfish?? maybe iodine — itchy?'),
                ],
            ],
            'family_history'      => [],
            'extraction_metadata' => [
                'model'            => 'claude-sonnet-4-6',
                'prompt_version'   => 'v1',
                'extracted_at'     => '2026-05-04T20:00:00+00:00',
                'source_doc_hash'  => str_repeat('b', 64),
                'ocr_crosscheck_status' => null,
            ],
        ];
    }

    /**
     * @return array{
     *     source_type: string,
     *     source_id: string,
     *     page_or_section: string,
     *     field_or_chunk_id: string,
     *     quote_or_value: string,
     * }
     */
    private function cite(string $type, string $id, string $page, string $field, string $quote): array
    {
        return [
            'source_type'       => $type,
            'source_id'         => $id,
            'page_or_section'   => $page,
            'field_or_chunk_id' => $field,
            'quote_or_value'    => $quote,
        ];
    }
}
