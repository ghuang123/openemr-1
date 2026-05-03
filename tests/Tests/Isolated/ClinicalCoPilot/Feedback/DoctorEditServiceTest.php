<?php

/**
 * DoctorEditServiceTest — isolated unit tests for DoctorEditService.
 *
 * All DB interaction is intercepted by FakeDoctorEditService, which overrides
 * the protected insertEditRow() method. No real database connection is
 * required. Crypto and the score emitter are also fakes — see end of file.
 *
 * Cases:
 *   - testEncryptsAndPersists       — ai_draft + doctor_final round-trip via crypto.
 *   - testEmitsLangfuseScoresWithDiscriminator — both score names emitted, draft_id discriminator.
 *   - testDiscardOutcomeAllowsNullDoctorFinal  — non-null final on Discarded is normalized to null.
 *   - testRejects32KOversizedInput  — distance metric drops to null on oversized inputs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Feedback;

use OpenEMR\ClinicalCoPilot\Feedback\DoctorEditOutcome;
use OpenEMR\ClinicalCoPilot\Feedback\DoctorEditService;
use OpenEMR\ClinicalCoPilot\Feedback\DoctorEditSurface;
use OpenEMR\ClinicalCoPilot\Observability\LangfuseScoreEmitterInterface;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Crypto\KeySource;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;

final class DoctorEditServiceTest extends TestCase
{
    private const TRACE_ID  = 'aabbccddeeff00112233445566778899';
    private const DRAFT_ID  = '550e8400-e29b-41d4-a716-446655440000';

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function buildClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01T12:00:00Z');
            }
        };
    }

    private function makeService(
        ?FakeCryptoGenForFeedback $crypto = null,
        ?FakeLangfuseScoreEmitter $emitter = null,
        ?BufferLoggerForFeedback $logger = null,
    ): FakeDoctorEditService {
        return new FakeDoctorEditService(
            $crypto  ?? new FakeCryptoGenForFeedback(),
            $emitter ?? new FakeLangfuseScoreEmitter(),
            $this->buildClock(),
            $logger  ?? new BufferLoggerForFeedback(),
        );
    }

    // -----------------------------------------------------------------------
    // testEncryptsAndPersists
    // -----------------------------------------------------------------------

    public function testEncryptsAndPersists(): void
    {
        $crypto  = new FakeCryptoGenForFeedback();
        $emitter = new FakeLangfuseScoreEmitter();
        $svc     = $this->makeService($crypto, $emitter);

        $svc->recordEdit(
            traceId: self::TRACE_ID,
            surface: DoctorEditSurface::ClinicianAction,
            fieldPath: 'actions[2]',
            draftId: self::DRAFT_ID,
            aiDraft: 'Order LDL panel within 4 weeks',
            doctorFinal: 'Order LDL panel within 2 weeks',
            outcome: DoctorEditOutcome::AcceptedEdited,
            userId: 1,
            pid: 7,
        );

        $row = $svc->getLastInsertedRow();
        $this->assertNotNull($row, 'A row must be persisted');

        // Plaintext must NOT appear in the row — only ciphertext.
        $this->assertNotSame('Order LDL panel within 4 weeks', $row['ai_draft']);
        $this->assertNotSame('Order LDL panel within 2 weeks', $row['doctor_final']);

        // Decrypting must recover the original wrapped JSON.
        $aiDraft     = $row['ai_draft'];
        $doctorFinal = $row['doctor_final'];
        $this->assertIsString($aiDraft);
        $this->assertIsString($doctorFinal);
        $this->assertSame(
            json_encode(['v' => 'Order LDL panel within 4 weeks']),
            $crypto->decryptStandard($aiDraft),
        );
        $this->assertSame(
            json_encode(['v' => 'Order LDL panel within 2 weeks']),
            $crypto->decryptStandard($doctorFinal),
        );

        // Static columns surface unchanged.
        $this->assertSame(self::TRACE_ID, $row['trace_id']);
        $this->assertSame(self::DRAFT_ID, $row['draft_id']);
        $this->assertSame('clinician_action', $row['surface']);
        $this->assertSame('actions[2]', $row['field_path']);
        $this->assertSame('accepted_edited', $row['outcome']);
        $this->assertSame(1, $row['user_id']);
        $this->assertSame(7, $row['pid']);
        // levenshtein('Order LDL panel within 4 weeks', '...within 2 weeks') == 1.
        $this->assertSame(1, $row['levenshtein']);
    }

    // -----------------------------------------------------------------------
    // testEmitsLangfuseScoresWithDiscriminator
    // -----------------------------------------------------------------------

    public function testEmitsLangfuseScoresWithDiscriminator(): void
    {
        $emitter = new FakeLangfuseScoreEmitter();
        $svc     = $this->makeService(null, $emitter);

        $svc->recordEdit(
            traceId: self::TRACE_ID,
            surface: DoctorEditSurface::ClinicianAction,
            fieldPath: 'actions[0]',
            draftId: self::DRAFT_ID,
            aiDraft: 'AAAA',
            doctorFinal: 'AABB',
            outcome: DoctorEditOutcome::AcceptedEdited,
            userId: 1,
            pid: 7,
        );

        // Two scores were emitted, both bound to the same trace_id and the
        // same discriminator (draft_id). Different names give independent rows.
        $this->assertCount(2, $emitter->calls, 'Both outcome and distance scores must be emitted');

        $names = array_column($emitter->calls, 'name');
        $this->assertContains('copilot_doctor_edit_outcome',  $names);
        $this->assertContains('copilot_doctor_edit_distance', $names);

        foreach ($emitter->calls as $call) {
            $this->assertSame(self::TRACE_ID, $call['traceId']);
            $this->assertSame(self::DRAFT_ID, $call['discriminator']);
        }

        // Outcome is CATEGORICAL with the enum value as the score's value.
        $outcomeCall = $emitter->calls[0]['name'] === 'copilot_doctor_edit_outcome'
            ? $emitter->calls[0] : $emitter->calls[1];
        $this->assertSame('CATEGORICAL', $outcomeCall['dataType']);
        $this->assertSame('accepted_edited', $outcomeCall['value']);

        // Distance is NUMERIC and normalized 0..1.
        $distanceCall = $emitter->calls[0]['name'] === 'copilot_doctor_edit_distance'
            ? $emitter->calls[0] : $emitter->calls[1];
        $this->assertSame('NUMERIC', $distanceCall['dataType']);
        $this->assertIsFloat($distanceCall['value']);
        $this->assertGreaterThanOrEqual(0.0, $distanceCall['value']);
        $this->assertLessThanOrEqual(1.0, $distanceCall['value']);
        // levenshtein('AAAA','AABB') = 2, max length 4 → 0.5
        $this->assertSame(0.5, $distanceCall['value']);
    }

    // -----------------------------------------------------------------------
    // testDiscardOutcomeAllowsNullDoctorFinal
    // -----------------------------------------------------------------------

    public function testDiscardOutcomeAllowsNullDoctorFinal(): void
    {
        $crypto = new FakeCryptoGenForFeedback();
        $svc    = $this->makeService($crypto);

        // Pass a non-null doctor_final intentionally — the service must
        // normalize it to null on Discarded so plaintext cannot leak via
        // a misuse of the API.
        $svc->recordEdit(
            traceId: self::TRACE_ID,
            surface: DoctorEditSurface::ClinicianAction,
            fieldPath: 'actions[0]',
            draftId: self::DRAFT_ID,
            aiDraft: 'AI draft text',
            doctorFinal: 'leaked-doctor-text-that-must-not-persist',
            outcome: DoctorEditOutcome::Discarded,
            userId: 1,
            pid: 7,
        );

        $row = $svc->getLastInsertedRow();
        $this->assertNotNull($row);
        $this->assertSame('discarded', $row['outcome']);
        $this->assertNull(
            $row['doctor_final'],
            'doctor_final MUST be NULL when outcome=discarded — even if caller passed text',
        );
        // Distance for a discard is the length of the AI draft (entire deletion).
        $this->assertSame(strlen('AI draft text'), $row['levenshtein']);
        // ai_draft is still encrypted, not the plaintext.
        $this->assertNotNull($row['ai_draft']);
        $this->assertNotSame('AI draft text', $row['ai_draft']);
    }

    // -----------------------------------------------------------------------
    // testRejects32KOversizedInput
    // -----------------------------------------------------------------------

    public function testRejects32KOversizedInput(): void
    {
        $emitter = new FakeLangfuseScoreEmitter();
        $logger  = new BufferLoggerForFeedback();
        $svc     = $this->makeService(null, $emitter, $logger);

        $oversized = str_repeat('a', DoctorEditService::LEVENSHTEIN_MAX_BYTES + 1);
        $tweaked   = $oversized . 'X';

        $svc->recordEdit(
            traceId: self::TRACE_ID,
            surface: DoctorEditSurface::ClinicianAction,
            fieldPath: 'actions[0]',
            draftId: self::DRAFT_ID,
            aiDraft: $oversized,
            doctorFinal: $tweaked,
            outcome: DoctorEditOutcome::AcceptedEdited,
            userId: 1,
            pid: 7,
        );

        $row = $svc->getLastInsertedRow();
        $this->assertNotNull($row);

        // Row was still persisted (outcome is real signal even when distance is unknown)
        // but the levenshtein column was set to NULL to avoid the O(n*m) cost.
        $this->assertNull($row['levenshtein'], 'levenshtein must be NULL on oversized input');
        $this->assertSame('accepted_edited', $row['outcome']);

        // PSR-3 warning logged with byte counts (no plaintext).
        $this->assertTrue(
            $logger->hasWarningContaining('input too large'),
            'A "input too large" warning must be logged when distance is skipped',
        );

        // Outcome score still emits — distance score does NOT.
        $names = array_column($emitter->calls, 'name');
        $this->assertContains('copilot_doctor_edit_outcome', $names);
        $this->assertNotContains(
            'copilot_doctor_edit_distance',
            $names,
            'Distance score must be skipped when distance metric was skipped',
        );
    }
}

// ---------------------------------------------------------------------------
// Test double: FakeDoctorEditService — captures row writes.
// ---------------------------------------------------------------------------

final class FakeDoctorEditService extends DoctorEditService
{
    /** @var array<string, mixed>|null */
    private ?array $lastRow = null;
    private int $nextId = 1;

    /** @return array<string, mixed>|null */
    public function getLastInsertedRow(): ?array
    {
        return $this->lastRow;
    }

    #[\Override]
    protected function insertEditRow(array $row): int
    {
        $this->lastRow = $row;
        return $this->nextId++;
    }
}

// ---------------------------------------------------------------------------
// Test double: FakeCryptoGenForFeedback — same shape as the one in
// ChartWriteAuditServiceTest, but namespaced to avoid class collisions when
// PHPUnit loads both files in the same process.
// ---------------------------------------------------------------------------

final class FakeCryptoGenForFeedback implements CryptoInterface
{
    private const CIPHER = 'aes-256-cbc';
    private const KEY    = 'fedcba9876543210fedcba9876543210';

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

// ---------------------------------------------------------------------------
// Test double: FakeLangfuseScoreEmitter — captures all emit calls.
// ---------------------------------------------------------------------------

final class FakeLangfuseScoreEmitter implements LangfuseScoreEmitterInterface
{
    /** @var list<array{traceId: string, name: string, value: float|int|string, dataType: string, comment: ?string, discriminator: ?string}> */
    public array $calls = [];

    public function emitTraceScore(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $discriminator = null,
    ): void {
        $this->calls[] = [
            'traceId'       => $traceId,
            'name'          => $name,
            'value'         => $value,
            'dataType'      => $dataType,
            'comment'       => $comment,
            'discriminator' => $discriminator,
        ];
    }
}

// ---------------------------------------------------------------------------
// Test double: BufferLoggerForFeedback — captures log records for assertions.
// Kept namespaced to this file to avoid clashing with BufferLogger doubles in
// sibling tests when PHPUnit loads them in the same process.
// ---------------------------------------------------------------------------

final class BufferLoggerForFeedback extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * PSR-3 LoggerInterface signature: $level is mixed (string|Stringable|int)
     * and $message is string|\Stringable. We narrow at the call boundary so
     * the public records array carries clean types.
     *
     * @param mixed                 $level
     * @param string|\Stringable    $message
     * @param array<mixed>          $context
     */
    public function log($level, $message, array $context = []): void
    {
        $levelString = is_scalar($level) ? (string) $level : '';
        $messageString = is_string($message) ? $message : (string) $message;
        $this->records[] = [
            'level'   => $levelString,
            'message' => $messageString,
            'context' => $context,
        ];
    }

    public function hasWarningContaining(string $needle): bool
    {
        foreach ($this->records as $record) {
            if ($record['level'] === 'warning' && str_contains($record['message'], $needle)) {
                return true;
            }
        }
        return false;
    }
}
