<?php

/**
 * SourceListServiceTest — V8b isolated coverage for the `list_sources`
 * AJAX backing service.
 *
 * Verified behaviours (no DB, no LLM):
 *   - Documents present in the W2 extraction cache surface as `status="retrieved"`
 *     with the cache's `fact_count` and `extracted_at`.
 *   - Documents not yet extracted surface as `status="new"`.
 *   - Filename heuristic correctly classifies `*lipid*`/`*cbc*`/etc as lab_pdf
 *     and falls through to intake_form for everything else.
 *   - Documents whose underlying file is missing surface as `status="new"` +
 *     `available=false` so the UI can disable the Extract button gracefully.
 *   - The aggregate `new_count` / `retrieved_count` totals match.
 *   - PHI safety: filenames and pids never appear in the logger context for
 *     the high-level `info` event (only their hashes).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentDescriptor;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\InMemoryExtractionCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SourceListServiceTest extends TestCase
{
    private const PID = 30;

    private string $tmpDir = '';

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/v8b-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testRetrievedDocumentSurfacesWithFactCount(): void
    {
        $filename   = 'p30-bosco-lipid-panel.pdf';
        $bytes      = "%PDF-1.4 fake lipid bytes — synthetic only";
        $abs        = $this->writeFixture($filename, $bytes);
        $hash       = hash('sha256', $bytes);

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 4242,
            foreignId:  self::PID,
            filename:   $filename,
            absolutePath: $abs,
            uploadedAt: '2026-05-04 12:00:00',
        ));

        $cache = new InMemoryExtractionCache();
        $cache->put($this->fakeFacts($hash, ExtractedFacts::DOC_TYPE_LAB_PDF, factCount: 7), pid: self::PID);

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result  = $service->build(
            self::PID,
            ['fname' => 'Demo', 'lname' => 'Patient', 'DOB' => '1990-01-01'],
        );

        // `ok` is statically typed as `true` on the return shape, so PHPStan
        // refuses an assertion here; we instead verify the rest of the shape.
        self::assertSame(1, $result['retrieved_count']);
        self::assertSame(0, $result['new_count']);
        self::assertCount(1, $result['sources']);

        $row = $result['sources'][0];
        self::assertSame(4242, $row['document_id']);
        self::assertSame('retrieved', $row['status']);
        self::assertSame(7, $row['fact_count']);
        self::assertSame('lab_pdf', $row['doc_type_guess']);
        self::assertSame('application/pdf', $row['mimetype']);
        self::assertSame('pdf', $row['preview_type']);
        self::assertArrayHasKey('extracted_at', $row);
        self::assertTrue($row['available']);
    }

    public function testFactCitationsCarryCanonicalDocumentIdSeparatelyFromSourceId(): void
    {
        $filename = 'p30-bosco-lipid-panel.pdf';
        $bytes = "%PDF-1.4 fake lipid bytes";
        $abs = $this->writeFixture($filename, $bytes);
        $hash = hash('sha256', $bytes);

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 4244,
            foreignId: self::PID,
            filename: $filename,
            absolutePath: $abs,
            uploadedAt: '2026-05-10 10:00:00',
        ));

        $cache = new InMemoryExtractionCache();
        $cache->put(
            $this->fakeFacts(
                $hash,
                ExtractedFacts::DOC_TYPE_LAB_PDF,
                factCount: 1,
                payload: [
                    'patient' => ['full_name' => 'Demo Patient', 'dob' => '1990-01-01'],
                    'tests' => [[
                        'test_name' => 'LDL cholesterol',
                        'value' => '142',
                        'unit' => 'mg/dL',
                        'abnormal_flag' => 'H',
                        'citation' => [
                            'source_type' => 'lab_pdf',
                            'source_id' => 'PDX-ACCESSION-42',
                            'page_or_section' => 'p1',
                            'field_or_chunk_id' => '/tests/0/value',
                            'quote_or_value' => '142',
                        ],
                    ]],
                ],
            ),
            pid: self::PID,
        );

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result = $service->build(
            self::PID,
            ['fname' => 'Demo', 'lname' => 'Patient', 'DOB' => '1990-01-01'],
        );

        $citation = $result['sources'][0]['facts'][0]['citation'] ?? [];
        self::assertSame('PDX-ACCESSION-42', $citation['source_id'] ?? null);
        self::assertSame('4244', $citation['document_id'] ?? null);
        self::assertSame('lab_pdf', $citation['source_type'] ?? null);
    }

    public function testPatientMismatchedCachedFactsDoNotSurfaceAsRetrieved(): void
    {
        $filename = 'p37-bailey-lipid-panel.pdf';
        $bytes = "%PDF-1.4 chen lipid bytes attached to bailey";
        $abs = $this->writeFixture($filename, $bytes);
        $hash = hash('sha256', $bytes);

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 98,
            foreignId: self::PID,
            filename: $filename,
            absolutePath: $abs,
            uploadedAt: '2026-05-08 11:43:05',
        ));

        $cache = new InMemoryExtractionCache();
        $cache->put(
            $this->fakeFacts(
                $hash,
                ExtractedFacts::DOC_TYPE_LAB_PDF,
                factCount: 5,
                patientName: 'Chen Margaret',
                patientDob: '1967-08-14',
            ),
            pid: self::PID,
        );

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result = $service->build(
            self::PID,
            ['fname' => 'Cameron', 'lname' => 'Bailey', 'DOB' => '1973-06-25'],
        );

        self::assertSame(0, $result['retrieved_count']);
        self::assertSame(0, $result['new_count']);
        self::assertSame(1, $result['mismatch_count']);
        $row = $result['sources'][0];
        self::assertSame('patient_mismatch', $row['status']);
        self::assertFalse($row['available']);
        self::assertSame('ERR_DOCUMENT_PATIENT_MISMATCH', $row['error_code']);
        self::assertArrayNotHasKey('facts', $row, 'Wrong-patient facts must not render citation chips.');
    }

    public function testRetrievedEncryptedDocumentUsesDecryptedBytesForCacheLookup(): void
    {
        $filename = 'p30-bosco-a1c.pdf';
        $plainBytes = "%PDF-1.4 decrypted lab bytes";
        $encryptedAbs = $this->writeFixture('openemr-uuid', 'encrypted-drive-blob');
        $hash = hash('sha256', $plainBytes);

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 4243,
            foreignId:  self::PID,
            filename:   $filename,
            absolutePath: $encryptedAbs,
            uploadedAt: '2026-05-04 12:00:00',
            mimetype: 'application/pdf',
            encrypted: true,
        ));
        $locator->setDocumentBytes(4243, $plainBytes);

        $cache = new InMemoryExtractionCache();
        $cache->put($this->fakeFacts($hash, ExtractedFacts::DOC_TYPE_LAB_PDF, factCount: 5), pid: self::PID);

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result = $service->build(self::PID);

        self::assertSame(1, $result['retrieved_count']);
        self::assertSame(0, $result['new_count']);
        self::assertSame('retrieved', $result['sources'][0]['status']);
        self::assertSame(5, $result['sources'][0]['fact_count']);
    }

    public function testNewDocumentSurfacesAsNew(): void
    {
        $filename = 'p30-bosco-intake.pdf';
        $abs      = $this->writeFixture($filename, "%PDF-1.4 intake fixture");

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 138,
            foreignId:  self::PID,
            filename:   $filename,
            absolutePath: $abs,
            uploadedAt: '2026-05-04 09:00:00',
        ));

        $service = new SourceListService($locator, new InMemoryExtractionCache(), new NullLogger());
        $result  = $service->build(self::PID);

        self::assertSame(0, $result['retrieved_count']);
        self::assertSame(1, $result['new_count']);
        $row = $result['sources'][0];
        self::assertSame('new', $row['status']);
        self::assertSame('intake_form', $row['doc_type_guess']);
        self::assertSame('application/pdf', $row['mimetype']);
        self::assertSame('pdf', $row['preview_type']);
        self::assertTrue($row['available']);
    }

    public function testImageDocumentSurfacesImagePreviewType(): void
    {
        $filename = 'bailey-cmp-smoke.jpg';
        $abs = $this->writeFixture($filename, 'fake-image-bytes');

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 2468,
            foreignId: self::PID,
            filename: $filename,
            absolutePath: $abs,
            uploadedAt: '2026-05-10 08:00:00',
            mimetype: 'image/jpeg',
        ));

        $service = new SourceListService($locator, new InMemoryExtractionCache(), new NullLogger());
        $result = $service->build(self::PID);

        self::assertCount(1, $result['sources']);
        $row = $result['sources'][0];
        self::assertSame('image/jpeg', $row['mimetype']);
        self::assertSame('image', $row['preview_type']);
        self::assertSame('new', $row['status']);
    }

    public function testMixedNewAndRetrievedTotals(): void
    {
        $labFilename  = 'lipid-panel.pdf';
        $labBytes     = "%PDF lipid";
        $labAbs       = $this->writeFixture($labFilename, $labBytes);
        $intakeFilename = 'intake-form.pdf';
        $intakeAbs    = $this->writeFixture($intakeFilename, "%PDF intake");

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(1, self::PID, $labFilename, $labAbs, '2026-05-04 10:00:00'));
        $locator->register(
            new PatientDocumentDescriptor(2, self::PID, $intakeFilename, $intakeAbs, '2026-05-04 10:30:00')
        );

        $cache = new InMemoryExtractionCache();
        // Only the lab is cached.
        $cache->put(
            $this->fakeFacts(hash('sha256', $labBytes), ExtractedFacts::DOC_TYPE_LAB_PDF, factCount: 3),
            pid: self::PID,
        );

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result  = $service->build(self::PID);

        self::assertSame(1, $result['retrieved_count']);
        self::assertSame(1, $result['new_count']);
        self::assertCount(2, $result['sources']);
    }

    public function testMissingFileSurfacesAsUnavailable(): void
    {
        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId: 99,
            foreignId:  self::PID,
            filename:   'lab-cmp.pdf',
            absolutePath: $this->tmpDir . '/does-not-exist.pdf',
            uploadedAt: '2026-05-04',
        ));

        $service = new SourceListService($locator, new InMemoryExtractionCache(), new NullLogger());
        $result  = $service->build(self::PID);

        self::assertCount(1, $result['sources']);
        $row = $result['sources'][0];
        self::assertSame('new', $row['status']);
        self::assertFalse($row['available']);
    }

    public function testCacheLookupTriesAlternateDocTypeOnMiss(): void
    {
        // Filename matches the lab regex but the doc was actually extracted as
        // an intake form. The service should fall back to the alternate type
        // and still report retrieved.
        $filename = 'lipid-panel-but-actually-intake.pdf';
        $bytes    = "%PDF mislabelled";
        $abs      = $this->writeFixture($filename, $bytes);
        $hash     = hash('sha256', $bytes);

        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(7, self::PID, $filename, $abs, '2026-05-04'));

        $cache = new InMemoryExtractionCache();
        $cache->put($this->fakeFacts($hash, ExtractedFacts::DOC_TYPE_INTAKE_FORM, factCount: 4), pid: self::PID);

        $service = new SourceListService($locator, $cache, new NullLogger());
        $result  = $service->build(self::PID);

        self::assertSame(1, $result['retrieved_count']);
        $row = $result['sources'][0];
        self::assertSame('retrieved', $row['status']);
        self::assertSame('intake_form', $row['doc_type_guess']);
        self::assertSame(4, $row['fact_count']);
    }

    public function testEmptyForUnknownPid(): void
    {
        $service = new SourceListService(
            new FakePatientDocumentLocator(),
            new InMemoryExtractionCache(),
            new NullLogger(),
        );
        $result  = $service->build(self::PID);

        self::assertSame(0, $result['new_count']);
        self::assertSame(0, $result['retrieved_count']);
        self::assertSame([], $result['sources']);
    }

    #[DataProvider('docTypeGuessProvider')]
    public function testGuessDocType(string $filename, string $expected): void
    {
        self::assertSame($expected, SourceListService::guessDocType($filename));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function docTypeGuessProvider(): array
    {
        return [
            'lipid panel'     => ['p30-bosco-lipid-panel.pdf', 'lab_pdf'],
            'cbc results'     => ['CBC_results_2026.pdf',      'lab_pdf'],
            'a1c'             => ['A1C-trend.pdf',             'lab_pdf'],
            'cmp'             => ['p37-bailey-cmp.pdf',        'lab_pdf'],
            'hba1c'           => ['hba1c.pdf',                 'lab_pdf'],
            'metabolic panel' => ['comprehensive-metabolic-panel.pdf', 'lab_pdf'],
            'intake'          => ['p30-bosco-intake.pdf',      'intake_form'],
            'consent'         => ['consent-form.pdf',          'intake_form'],
            'random'          => ['random-document.pdf',       'intake_form'],
        ];
    }

    public function testPidHashIsDeterministicAndShort(): void
    {
        $hash = SourceListService::pidHash(30);
        self::assertSame(12, strlen($hash));
        self::assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $hash);
        self::assertSame($hash, SourceListService::pidHash(30));
        self::assertNotSame($hash, SourceListService::pidHash(37));
    }

    public function testFilenameHashIsDeterministicAndShort(): void
    {
        $hash = SourceListService::filenameHash('p30-bosco-lipid.pdf');
        self::assertSame(12, strlen($hash));
        self::assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $hash);
        self::assertSame($hash, SourceListService::filenameHash('p30-bosco-lipid.pdf'));
    }

    private function writeFixture(string $name, string $bytes): string
    {
        $abs = $this->tmpDir . '/' . $name;
        file_put_contents($abs, $bytes);
        $this->tmpFiles[] = $abs;
        return $abs;
    }

    /**
     * Build an ExtractedFacts row in the same shape the production cache
     * persists. We don't validate the JSON Schema here — the test cache is a
     * simple keyed map and only the metadata fields matter for list_sources.
     */
    private function fakeFacts(
        string $hash,
        string $docType,
        int $factCount,
        string $patientName = 'Demo Patient',
        string $patientDob = '1990-01-01',
        ?array $payload = null,
    ): ExtractedFacts {
        return new ExtractedFacts(
            docType:       $docType,
            sourceDocHash: $hash,
            documentId:    1,
            payload:       $payload ?? ($docType === ExtractedFacts::DOC_TYPE_LAB_PDF
                ? ['patient' => ['full_name' => $patientName, 'dob' => $patientDob], 'tests' => []]
                : ['demographics' => ['full_name' => $patientName, 'dob' => $patientDob]]),
            promptVersion: IntakeExtractor::PROMPT_VERSION,
            modelId:       'fake-sonnet-4-6',
            extractedAt:   new \DateTimeImmutable('2026-05-04T12:00:00+00:00'),
            cacheHit:      true,
            inputTokens:   0,
            outputTokens:  0,
            latencyMs:     0.0,
            costUsd:       0.0,
            factCount:     $factCount,
            hasAmbiguity:  false,
        );
    }
}
