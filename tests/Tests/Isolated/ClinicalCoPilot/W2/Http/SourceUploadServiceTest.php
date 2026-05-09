<?php

/**
 * SourceUploadServiceTest — isolated coverage for Co-Pilot drawer source uploads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Http;

use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentDescriptor;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceUploadService;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceUploadValidationException;
use PHPUnit\Framework\TestCase;

final class SourceUploadServiceTest extends TestCase
{
    private const PID = 37;

    private string $tmpDir = '';

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/w2-upload-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testValidatePdfUploadReturnsSanitizedMetadataAndHash(): void
    {
        $path = $this->writePdf('Bailey CMP.pdf');
        $service = new SourceUploadService(new FakePatientDocumentLocator());

        $result = $service->validateSourceUpload([
            'name'     => '../Bailey CMP.pdf',
            'type'     => 'application/pdf',
            'tmp_name' => $path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($path),
        ]);

        self::assertSame('Bailey CMP.pdf', $result['name']);
        self::assertSame('application/pdf', $result['type']);
        self::assertSame($path, $result['tmp_name']);
        self::assertSame(hash_file('sha256', $path), $result['sha256']);
    }

    public function testValidateSourceUploadAcceptsPng(): void
    {
        $path = $this->writePng('reyes-hba1c.png');
        $service = new SourceUploadService(new FakePatientDocumentLocator());

        $result = $service->validateSourceUpload([
            'name'     => 'reyes-hba1c.png',
            'type'     => 'image/png',
            'tmp_name' => $path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($path),
        ]);

        self::assertSame('reyes-hba1c.png', $result['name']);
        self::assertSame('image/png', $result['type']);
        self::assertSame(hash_file('sha256', $path), $result['sha256']);
    }

    public function testValidateSourceUploadAcceptsJpeg(): void
    {
        $path = $this->writeJpeg('kowalski-intake.jpg');
        $service = new SourceUploadService(new FakePatientDocumentLocator());

        $result = $service->validateSourceUpload([
            'name'     => 'kowalski-intake.jpg',
            'type'     => 'image/jpeg',
            'tmp_name' => $path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($path),
        ]);

        self::assertSame('kowalski-intake.jpg', $result['name']);
        self::assertSame('image/jpeg', $result['type']);
        self::assertSame(hash_file('sha256', $path), $result['sha256']);
    }

    public function testRejectsNonPdfUploadWithSpecificErrorCode(): void
    {
        $path = $this->writeText('not-a-pdf.txt', 'plain text');
        $service = new SourceUploadService(new FakePatientDocumentLocator());

        try {
            $service->validateSourceUpload([
                'name'     => 'not-a-pdf.txt',
                'type'     => 'text/plain',
                'tmp_name' => $path,
                'error'    => UPLOAD_ERR_OK,
                'size'     => filesize($path),
            ]);
            self::fail('Expected SourceUploadValidationException');
        } catch (SourceUploadValidationException $e) {
            self::assertSame('ERR_INVALID_UPLOAD_TYPE', $e->errorCode());
            self::assertSame(415, $e->httpStatus());
        }
    }

    public function testFindDuplicateDocumentMatchesReadablePatientDocumentByHash(): void
    {
        $path = $this->writePdf('existing.pdf');
        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId:   30003,
            foreignId:    self::PID,
            filename:     'existing.pdf',
            absolutePath: $path,
            uploadedAt:   '2026-05-07 08:00:00',
        ));

        $service = new SourceUploadService($locator);
        $duplicate = $service->findDuplicateDocument(self::PID, (string) hash_file('sha256', $path));

        self::assertNotNull($duplicate);
        self::assertSame(30003, $duplicate->documentId);
    }

    public function testDuplicateDetectionUsesDecryptedDocumentBytes(): void
    {
        $plainBytes = "%PDF-1.4\nexisting plaintext PDF\n%%EOF\n";
        $encryptedPath = $this->writeText('openemr-uuid', 'encrypted-drive-blob');
        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId:   30003,
            foreignId:    self::PID,
            filename:     'existing.pdf',
            absolutePath: $encryptedPath,
            uploadedAt:   '2026-05-07 08:00:00',
            mimetype:     'application/pdf',
            encrypted:    true,
        ));
        $locator->setDocumentBytes(30003, $plainBytes);

        $service = new SourceUploadService($locator);
        $duplicate = $service->findDuplicateDocument(self::PID, hash('sha256', $plainBytes));

        self::assertNotNull($duplicate);
        self::assertSame(30003, $duplicate->documentId);
    }

    public function testDuplicateDetectionSkipsUnavailableDocumentsSoReuploadCanRepair(): void
    {
        $path = $this->writePdf('new-copy.pdf');
        $locator = new FakePatientDocumentLocator();
        $locator->register(new PatientDocumentDescriptor(
            documentId:   55,
            foreignId:    self::PID,
            filename:     'missing.pdf',
            absolutePath: $this->tmpDir . '/missing.pdf',
            uploadedAt:   '2026-05-07 08:00:00',
        ));

        $service = new SourceUploadService($locator);
        $duplicate = $service->findDuplicateDocument(self::PID, (string) hash_file('sha256', $path));

        self::assertNull($duplicate);
    }

    private function writePdf(string $name): string
    {
        return $this->writeText(
            $name,
            "%PDF-1.4\n"
            . "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            . "2 0 obj << /Type /Pages /Count 0 >> endobj\n"
            . "trailer << /Root 1 0 R >>\n"
            . "%%EOF\n"
        );
    }

    private function writePng(string $name): string
    {
        return $this->writeText(
            $name,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAAC0lEQVR4nGP4zwAAAgEBAC3v7XQAAAAASUVORK5CYII=',
                true
            ) ?: ''
        );
    }

    private function writeJpeg(string $name): string
    {
        return $this->writeText(
            $name,
            base64_decode(
                '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABAP/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPxB//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k=',
                true
            ) ?: ''
        );
    }

    private function writeText(string $name, string $bytes): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $bytes);
        $this->tmpFiles[] = $path;
        return $path;
    }
}
