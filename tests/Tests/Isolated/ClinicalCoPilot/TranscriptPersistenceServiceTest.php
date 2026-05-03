<?php

/**
 * TranscriptPersistenceServiceTest — covers UUID generation, input
 * sanitisation, and the event-type / status enums for the persistence service.
 *
 * These tests exercise logic that does NOT touch the database (UUID format,
 * truncation, enum validation). The full insert/select flow is verified
 * by the manual smoke-test procedure in sql/copilot_session.sql.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot;

use OpenEMR\ClinicalCoPilot\VisitCapture\TranscriptPersistenceService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class TranscriptPersistenceServiceTest extends TestCase
{
    private TranscriptPersistenceService $service;

    protected function setUp(): void
    {
        $this->service = new TranscriptPersistenceService(new NullLogger());
    }

    // ── UUID generation ───────────────────────────────────────────────────

    public function testGenerateUuidProducesRfc4122v4Format(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'generateUuid');
        $uuid = (string) $method->invoke($this->service);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid,
            'generateUuid must return a valid RFC-4122 v4 UUID'
        );
    }

    public function testGenerateUuidProducesUniqueValues(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'generateUuid');
        $a = (string) $method->invoke($this->service);
        $b = (string) $method->invoke($this->service);

        $this->assertNotSame($a, $b, 'Two consecutive UUIDs must differ');
    }

    // ── Content truncation ────────────────────────────────────────────────

    public function testTruncateContentAllowsUpTo5000Chars(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'truncateContent');
        $content = str_repeat('a', 5000);

        $result = (string) $method->invoke($this->service, $content);

        $this->assertSame(5000, mb_strlen($result));
    }

    public function testTruncateContentClipsAt5000Chars(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'truncateContent');
        $content = str_repeat('b', 5001);

        $result = (string) $method->invoke($this->service, $content);

        $this->assertSame(5000, mb_strlen($result));
    }

    public function testTruncateContentPreservesShortStrings(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'truncateContent');
        $content = 'Hello doctor.';

        $result = (string) $method->invoke($this->service, $content);

        $this->assertSame($content, $result);
    }

    // ── Event type validation ─────────────────────────────────────────────

    public function testAllowedEventTypesAreAccepted(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidEventType');

        foreach (['interim', 'final', 'injected_test'] as $type) {
            $this->assertTrue(
                (bool) $method->invoke($this->service, $type),
                "Event type '$type' must be valid"
            );
        }
    }

    public function testUnknownEventTypeIsRejected(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidEventType');

        $this->assertFalse(
            (bool) $method->invoke($this->service, 'unknown_type'),
        );
    }

    // ── Status validation ─────────────────────────────────────────────────

    public function testAllowedStatusesAreAccepted(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidStatus');

        foreach (['active', 'completed', 'abandoned'] as $status) {
            $this->assertTrue(
                (bool) $method->invoke($this->service, $status),
                "Status '$status' must be valid"
            );
        }
    }

    public function testUnknownStatusIsRejected(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidStatus');

        $this->assertFalse(
            (bool) $method->invoke($this->service, 'deleted'),
        );
    }

    // ── Mode validation ───────────────────────────────────────────────────

    public function testAllowedModesAreAccepted(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidMode');

        foreach (['transient', 'persisted'] as $mode) {
            $this->assertTrue(
                (bool) $method->invoke($this->service, $mode),
                "Mode '$mode' must be valid"
            );
        }
    }

    public function testUnknownModeIsRejected(): void
    {
        $method = new ReflectionMethod(TranscriptPersistenceService::class, 'isValidMode');

        $this->assertFalse(
            (bool) $method->invoke($this->service, 'ephemeral'),
        );
    }
}
