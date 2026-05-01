<?php

/**
 * FhirEvidenceSourceTest — locks the public adapter behavior of the Track 2
 * FhirEvidenceSource: shape parity with EvidenceSourceInterface, reminders
 * always empty, malformed-row skip semantics.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence\Fhir\FhirEvidenceSourceTestBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;

/**
 * Captures log entries for assertions without polluting stdout.
 */
final class CapturingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $entries = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = [
            'level'   => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final class FhirEvidenceSourceTest extends TestCase
{
    private function fixedClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-05-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    /**
     * @param list<array<string, mixed>> $resources
     */
    private function searchBundle(array $resources): string
    {
        $entries = [];
        foreach ($resources as $resource) {
            $entries[] = ['resource' => $resource];
        }
        return json_encode([
            'resourceType' => 'Bundle',
            'type'         => 'searchset',
            'entry'        => $entries,
        ], JSON_THROW_ON_ERROR);
    }

    public function testEmptyResolverReturnsEmptyBundleWithoutHttp(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
            $this->fixedClock(),
            new NullLogger(),
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertSame(9001, $bundle->pid);
        self::assertSame([], $bundle->medications);
        self::assertSame([], $bundle->problems);
        self::assertSame([], $bundle->reminders);
    }

    public function testRemindersAlwaysEmptyEvenWithLiveResources(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithResponses(
            $this->fixedClock(),
            new NullLogger(),
            [
                new Response(200, [], json_encode([
                    'resourceType' => 'Patient',
                    'id'           => FhirEvidenceSourceTestBuilder::PATIENT_FHIR_ID,
                ], JSON_THROW_ON_ERROR)),
                new Response(200, [], $this->searchBundle([
                    ['resourceType' => 'Condition', 'id' => '1', 'code' => ['text' => 'HTN']],
                ])),
                new Response(200, [], $this->searchBundle([
                    ['resourceType' => 'AllergyIntolerance', 'id' => '50', 'code' => ['text' => 'Penicillin']],
                ])),
                new Response(200, [], $this->searchBundle([])),
            ],
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertSame([], $bundle->reminders, 'FHIR source must NEVER emit reminders.');
    }

    public function testProblemsArePopulatedFromConditionResources(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithResponses(
            $this->fixedClock(),
            new NullLogger(),
            [
                new Response(200, [], json_encode([
                    'resourceType' => 'Patient',
                    'id'           => FhirEvidenceSourceTestBuilder::PATIENT_FHIR_ID,
                ], JSON_THROW_ON_ERROR)),
                new Response(200, [], $this->searchBundle([
                    [
                        'resourceType' => 'Condition',
                        'id'           => '11',
                        'code'         => ['text' => 'Type 2 diabetes mellitus'],
                        'clinicalStatus' => ['coding' => [['code' => 'active']]],
                    ],
                ])),
                new Response(200, [], $this->searchBundle([])),
                new Response(200, [], $this->searchBundle([])),
            ],
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertCount(1, $bundle->problems);
        self::assertSame(11, $bundle->problems[0]['id']);
        self::assertSame('Type 2 diabetes mellitus', $bundle->problems[0]['title']);
        self::assertSame(1, $bundle->problems[0]['activity']);
    }

    public function testMalformedRowIsSkippedWithWarning(): void
    {
        $logger = new CapturingLogger();
        $source = FhirEvidenceSourceTestBuilder::buildWithResponses(
            $this->fixedClock(),
            $logger,
            [
                new Response(200, [], json_encode([
                    'resourceType' => 'Patient',
                    'id'           => FhirEvidenceSourceTestBuilder::PATIENT_FHIR_ID,
                ], JSON_THROW_ON_ERROR)),
                new Response(200, [], $this->searchBundle([
                    ['resourceType' => 'Condition', 'id' => '11', 'code' => ['text' => 'HTN']],
                    // Missing required code text — should be skipped.
                    ['resourceType' => 'Condition', 'id' => '12', 'code' => []],
                ])),
                new Response(200, [], $this->searchBundle([])),
                new Response(200, [], $this->searchBundle([])),
            ],
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertCount(1, $bundle->problems, 'Malformed row must be skipped, not abort the bundle.');
        $warnings = array_filter(
            $logger->entries,
            static fn(array $e): bool => $e['level'] === 'warning'
        );
        $skipMessages = array_filter(
            $warnings,
            static fn(array $e): bool => str_contains($e['message'], 'skipping malformed resource'),
        );
        self::assertNotEmpty($skipMessages);
    }

    public function testAllergyCriticalityFlowsThroughAsLossy(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithResponses(
            $this->fixedClock(),
            new NullLogger(),
            [
                new Response(200, [], json_encode([
                    'resourceType' => 'Patient',
                    'id'           => FhirEvidenceSourceTestBuilder::PATIENT_FHIR_ID,
                ], JSON_THROW_ON_ERROR)),
                new Response(200, [], $this->searchBundle([])),
                new Response(200, [], $this->searchBundle([
                    [
                        'resourceType' => 'AllergyIntolerance',
                        'id'           => '50',
                        'code'         => ['text' => 'Penicillin'],
                        'criticality'  => 'high',
                    ],
                ])),
                new Response(200, [], $this->searchBundle([])),
            ],
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertCount(1, $bundle->allergies);
        self::assertSame('high', $bundle->allergies[0]['severity']);
    }

    public function testAssembleArrayShapeMatchesInterfaceContract(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
            $this->fixedClock(),
            new NullLogger(),
        );

        $result = $source->assemble(9001);

        $expected = [
            'pid', 'medications', 'allergies', 'encounters', 'notes',
            'problems', 'vitals', 'reminders', 'labs', 'assembled_at',
        ];
        self::assertEqualsCanonicalizing($expected, array_keys($result));
        self::assertSame(9001, $result['pid']);
    }

    public function testAssembleForPatientReturnsBundleWithFixedAssembledAt(): void
    {
        $source = FhirEvidenceSourceTestBuilder::buildWithEmptyResolver(
            $this->fixedClock(),
            new NullLogger(),
        );

        $bundle = $source->assembleForPatient(9001);

        self::assertSame('2026-05-01 12:00:00', $bundle->assembledAt->format('Y-m-d H:i:s'));
    }
}
