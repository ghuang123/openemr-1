<?php

/**
 * ChartWriteAuditServiceTest — isolated unit tests for ChartWriteAuditService.
 *
 * All DB interaction is intercepted by FakeChartWriteAuditService, which
 * overrides the protected insertAuditRow() and beginTransaction() family of
 * methods. No real database connection is required.
 *
 * Tests follow the TDD spec from W6 audit-hardening workstream:
 *   - Encryption roundtrip (encryptStandard → DB → decrypt → original)
 *   - Null before/after values are not passed to crypto
 *   - recordWrite success path: callback return value captured, outcome='success'
 *   - recordWrite failure path: transaction rolls back, outcome='failure' with message
 *   - Failure recording is best-effort: inner insert failure does not propagate
 *   - NullChartWriteAuditService: invokes callback, does not write to DB
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\Audit\ApprovedChartWrite;
use OpenEMR\ClinicalCoPilot\Audit\ChartWriteAuditService;
use OpenEMR\ClinicalCoPilot\Audit\ChartWriteResult;
use OpenEMR\ClinicalCoPilot\Audit\NullChartWriteAuditService;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Crypto\KeySource;
use PHPUnit\Framework\TestCase;

final class ChartWriteAuditServiceTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function makeWrite(
        string $proposalId = 'prop-001',
        ?string $beforeValue = 'before',
        ?string $afterValue = 'after',
        string $approvalAction = 'approved',
    ): ApprovedChartWrite {
        return new ApprovedChartWrite(
            proposalId: $proposalId,
            pid: 7,
            userId: 1,
            section: 'medication',
            field: 'dosage',
            beforeValue: $beforeValue,
            afterValue: $afterValue,
            approvalAction: $approvalAction,
            traceId: 'trace-abc123',
        );
    }

    private function makeFakeService(): FakeChartWriteAuditService
    {
        return new FakeChartWriteAuditService(new FakeCryptoGen());
    }

    // -----------------------------------------------------------------------
    // Encryption tests
    // -----------------------------------------------------------------------

    public function testRecordProposalEncryptsBeforeAndAfter(): void
    {
        $svc = $this->makeFakeService();
        $write = $this->makeWrite(beforeValue: 'original-before', afterValue: 'original-after');

        $auditId = $svc->recordProposal($write);

        $this->assertGreaterThan(0, $auditId, 'recordProposal should return a positive insert id');

        // Retrieve the raw stored values from our in-memory "DB".
        $row = $svc->getLastInsertedRow();
        $this->assertNotNull($row, 'A row should have been inserted');

        // before_value must NOT be plaintext.
        $this->assertNotSame('original-before', $row['before_value'], 'before_value should be encrypted, not plaintext');
        $this->assertNotSame('original-after', $row['after_value'], 'after_value should be encrypted, not plaintext');

        // Decryption must recover the original wrapped JSON.
        $decryptedBefore = $svc->decrypt((string) $row['before_value']);
        $decryptedAfter  = $svc->decrypt((string) $row['after_value']);

        $this->assertSame(json_encode(['v' => 'original-before']), $decryptedBefore);
        $this->assertSame(json_encode(['v' => 'original-after']), $decryptedAfter);
    }

    public function testNullBeforeValueStaysNull(): void
    {
        $svc = $this->makeFakeService();
        $write = $this->makeWrite(beforeValue: null, afterValue: null);

        $svc->recordProposal($write);

        $row = $svc->getLastInsertedRow();
        $this->assertNull($row['before_value'], 'null beforeValue must be stored as NULL, not encrypted');
        $this->assertNull($row['after_value'], 'null afterValue must be stored as NULL, not encrypted');

        // Verify crypto was NOT called for null values.
        $this->assertSame(0, $svc->encryptCallCount, 'encryptStandard should not be called when value is null');
    }

    // -----------------------------------------------------------------------
    // recordWrite success path
    // -----------------------------------------------------------------------

    public function testRecordWriteSuccessPath(): void
    {
        $svc = $this->makeFakeService();
        $write = $this->makeWrite();

        $result = $svc->recordWrite($write, fn() => 42);

        $this->assertInstanceOf(ChartWriteResult::class, $result);
        $this->assertSame('success', $result->outcome);
        $this->assertSame(42, $result->chartRowId);
        $this->assertNull($result->failureReason);
        $this->assertGreaterThan(0, $result->auditEventId);

        // A 'write' event row must exist.
        $row = $svc->getLastInsertedRow();
        $this->assertSame('write', $row['event_type']);
        $this->assertSame('success', $row['outcome']);

        // Transaction must have been committed.
        $this->assertSame(1, $svc->commitCount);
        $this->assertSame(0, $svc->rollbackCount);
    }

    // -----------------------------------------------------------------------
    // recordWrite failure path
    // -----------------------------------------------------------------------

    public function testRecordWriteFailurePath(): void
    {
        $svc = $this->makeFakeService();
        $write = $this->makeWrite();

        $result = $svc->recordWrite($write, function (): never {
            throw new \RuntimeException('simulated write failure');
        });

        $this->assertSame('failure', $result->outcome);
        $this->assertSame('simulated write failure', $result->failureReason);
        $this->assertNull($result->chartRowId);

        // Transaction must have been rolled back.
        $this->assertSame(0, $svc->commitCount);
        $this->assertSame(1, $svc->rollbackCount);
    }

    // -----------------------------------------------------------------------
    // Failure recording is best-effort
    // -----------------------------------------------------------------------

    public function testRecordWriteFailureRecordingIsBestEffort(): void
    {
        $svc = $this->makeFakeService();
        // After rollback, the second insert (failure-event row) also throws.
        $svc->throwOnSecondInsert = true;

        $write = $this->makeWrite();

        // Must NOT throw even when the failure-event insert also fails.
        $result = $svc->recordWrite($write, function (): never {
            throw new \RuntimeException('primary failure');
        });

        $this->assertSame('failure', $result->outcome);
        $this->assertSame('primary failure', $result->failureReason);
    }

    // -----------------------------------------------------------------------
    // NullChartWriteAuditService: callback invoked, no DB writes
    // -----------------------------------------------------------------------

    public function testNullImplementationDoesNotWriteToDb(): void
    {
        $svc = new NullChartWriteAuditService();
        $write = $this->makeWrite();

        $callbackInvoked = false;
        $result = $svc->recordWrite($write, function () use (&$callbackInvoked): int {
            $callbackInvoked = true;
            return 99;
        });

        $this->assertTrue($callbackInvoked, 'NullService must invoke the callback');
        $this->assertSame('success', $result->outcome);
        $this->assertSame(99, $result->chartRowId);
        $this->assertNull($result->auditEventId, 'NullService must not write an audit row');
    }
}

// ---------------------------------------------------------------------------
// Test double: FakeChartWriteAuditService
// Overrides all protected DB and transaction methods so no real database is
// needed. Exposes inserted rows and call counts for assertions.
// ---------------------------------------------------------------------------

final class FakeChartWriteAuditService extends ChartWriteAuditService
{
    /** @var array<string, mixed>|null  The last row that was "inserted". */
    private ?array $lastRow = null;

    /** Incremented each time encryptStandard is actually called. */
    public int $encryptCallCount = 0;

    public int $commitCount   = 0;
    public int $rollbackCount = 0;

    /** When true, the SECOND call to insertAuditRow throws (simulates failure-event insert failing). */
    public bool $throwOnSecondInsert = false;
    private int $insertCallCount = 0;

    private int $nextId = 1;

    /** @return array<string, mixed>|null */
    public function getLastInsertedRow(): ?array
    {
        return $this->lastRow;
    }

    // Override: capture the row instead of writing to DB.
    protected function insertAuditRow(array $row): int
    {
        $this->insertCallCount++;

        if ($this->throwOnSecondInsert && $this->insertCallCount >= 2) {
            throw new \RuntimeException('simulated failure-event insert failure');
        }

        $this->lastRow = $row;
        return $this->nextId++;
    }

    protected function beginTransaction(): void
    {
        // no-op in tests
    }

    protected function commitTransaction(): void
    {
        $this->commitCount++;
    }

    protected function rollbackTransaction(): void
    {
        $this->rollbackCount++;
    }

    // Wrap the parent encrypt call so we can count invocations.
    protected function encryptValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $this->encryptCallCount++;
        return parent::encryptValue($value);
    }
}

// ---------------------------------------------------------------------------
// Test double: FakeCryptoGen
// Implements CryptoInterface using simple AES-256-CBC with a fixed test key
// so that no database or filesystem access is required during isolated tests.
// ---------------------------------------------------------------------------

final class FakeCryptoGen implements CryptoInterface
{
    private const CIPHER = 'aes-256-cbc';
    private const KEY    = '0123456789abcdef0123456789abcdef'; // 32-byte fixed test key

    public function encryptStandard(?string $value, KeySource $keySource = KeySource::Drive): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $iv         = random_bytes(16);
        $ciphertext = openssl_encrypt($value, self::CIPHER, self::KEY, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $ciphertext);
    }

    public function decryptStandard(?string $value, KeySource $keySource = KeySource::Drive, ?int $minimumVersion = null): false|string
    {
        if ($value === null || $value === '') {
            return false;
        }
        $raw = base64_decode($value, strict: true);
        if ($raw === false || strlen($raw) <= 16) {
            return false;
        }
        $iv         = substr($raw, 0, 16);
        $ciphertext = substr($raw, 16);
        $plaintext  = openssl_decrypt($ciphertext, self::CIPHER, self::KEY, OPENSSL_RAW_DATA, $iv);
        return $plaintext === false ? false : $plaintext;
    }

    public function cryptCheckStandard(?string $value): bool
    {
        return $this->decryptStandard($value) !== false;
    }

    public function encryptForDatabase(?string $value): string
    {
        return $this->encryptStandard($value);
    }

    public function decryptFromDatabase(?string $value, ?int $minimumVersion = null): string
    {
        $result = $this->decryptStandard($value);
        return $result === false ? (string) $value : $result;
    }
}
