<?php

/**
 * JsonSchemaValidatorTest — covers the structured-shape validator (S12).
 *
 * The validator is the second line of defense behind the Anthropic Messages
 * API tool-forcing envelope. The tool input_schema constrains what the model
 * emits; this validator catches malformed payloads when (a) the model doesn't
 * honour the schema, (b) decoding fails, or (c) downstream code mutates the
 * payload.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Validation;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Llm\PromptRegistry;
use OpenEMR\ClinicalCoPilot\Validation\PostGenerationValidator;
use OpenEMR\ClinicalCoPilot\Validation\ViolationKind;
use OpenEMR\ClinicalCoPilot\Verification\VerificationLayer;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class JsonSchemaValidatorTest extends TestCase
{
    private PostGenerationValidator $validator;
    private VerifiedBundle $bundle;

    protected function setUp(): void
    {
        $this->validator = new PostGenerationValidator(new NullLogger());
        $this->bundle = (new VerificationLayer(new NullLogger()))->verify(new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [],
            labs: [],
            assembledAt: new \DateTimeImmutable('2026-05-01T00:00:00+00:00'),
        ));
    }

    public function testWellFormedPayloadPasses(): void
    {
        $payload = $this->validPayload();

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        self::assertCount(0, $violations);
    }

    public function testRejectsNonArrayPayload(): void
    {
        $violations = $this->validator->validateStructured('not an object', $this->bundle);

        self::assertGreaterThan(0, count($violations));
        self::assertSame(ViolationKind::OutOfScopeClinicalClaim, $violations[0]->kind);
    }

    public function testRejectsMissingTopLevelKeys(): void
    {
        $payload = ['today' => []];   // missing attention + key_context

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        self::assertGreaterThanOrEqual(2, count($violations));
        $descriptions = array_map(static fn ($v) => $v->description, $violations);
        $combined = implode(' | ', $descriptions);
        self::assertStringContainsString('attention', $combined);
        self::assertStringContainsString('key_context', $combined);
    }

    public function testRejectsBadTier(): void
    {
        $payload = $this->validPayload();
        $payload['today'][] = [
            'tier' => 'extreme', // not in enum
            'text' => 'Some text',
            'source_flag_kind' => 'CriticalVitalSign',
        ];

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        self::assertGreaterThan(0, count($violations));
        $descriptions = implode(' | ', array_map(static fn ($v) => $v->description, $violations));
        self::assertStringContainsString('tier', $descriptions);
    }

    public function testRejectsOversizeTodayArray(): void
    {
        $payload = $this->validPayload();
        for ($i = 0; $i < PromptRegistry::TODAY_MAX_ITEMS + 1; $i++) {
            $payload['today'][] = [
                'tier' => 'critical',
                'text' => 'Item ' . $i,
                'source_flag_kind' => 'CriticalVitalSign',
            ];
        }

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        $descriptions = implode(' | ', array_map(static fn ($v) => $v->description, $violations));
        self::assertStringContainsString('today exceeds max', $descriptions);
    }

    public function testRejectsOversizeTextField(): void
    {
        $payload = $this->validPayload();
        $payload['today'][] = [
            'tier' => 'critical',
            'text' => str_repeat('x', PromptRegistry::TEXT_MAX_LENGTH + 1),
            'source_flag_kind' => 'CriticalVitalSign',
        ];

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        $descriptions = implode(' | ', array_map(static fn ($v) => $v->description, $violations));
        self::assertStringContainsString('text exceeds', $descriptions);
    }

    public function testRejectsMissingItemKeys(): void
    {
        $payload = $this->validPayload();
        $payload['today'][] = [
            // missing tier, text, source_flag_kind
            'id' => 't1',
        ];

        $violations = $this->validator->validateStructured($payload, $this->bundle);

        self::assertGreaterThan(0, count($violations));
    }

    public function testStructuredStatsAcceptEvidenceBackedLabValues(): void
    {
        $bundle = $this->bundleWithLabs();
        $payload = $this->validPayload();
        $payload['today'][] = [
            'tier' => 'urgent',
            'text' => 'Prediabetic pattern flagged in recent labs.',
            'source_flag_kind' => 'Manual',
            'stats' => [
                [
                    'label' => 'Fasting glucose',
                    'value' => '108',
                    'unit' => 'mg/dL',
                    'flag' => 'high',
                    'source_record_id' => null,
                ],
                [
                    'label' => 'A1c',
                    'value' => '5.9',
                    'unit' => '%',
                    'flag' => 'high',
                    'source_record_id' => null,
                ],
            ],
        ];

        $violations = $this->validator->validateStructured($payload, $bundle);

        self::assertCount(0, $violations);
    }

    public function testStructuredStatsRejectFabricatedValue(): void
    {
        $bundle = $this->bundleWithLabs();
        $payload = $this->validPayload();
        $payload['attention'][] = [
            'tier' => 'standard',
            'text' => 'Recent A1c is noted for visit review.',
            'source_flag_kind' => 'Manual',
            'stats' => [
                [
                    'label' => 'A1c',
                    'value' => '9.9',
                    'unit' => '%',
                    'flag' => 'critical',
                ],
            ],
        ];

        $violations = $this->validator->validateStructured($payload, $bundle);

        $kinds = array_map(static fn ($v) => $v->kind, $violations);
        self::assertContains(ViolationKind::FabricatedStatValue, $kinds);
    }

    public function testStructuredStatsRejectTooManyRows(): void
    {
        $payload = $this->validPayload();
        $payload['today'][] = [
            'tier' => 'standard',
            'text' => 'Many values should be collapsed by the renderer.',
            'source_flag_kind' => 'Manual',
            'stats' => [],
        ];
        for ($i = 0; $i < PromptRegistry::STAT_MAX_ITEMS + 1; $i++) {
            $payload['today'][0]['stats'][] = [
                'label' => 'Glucose ' . $i,
                'value' => '108',
            ];
        }

        $violations = $this->validator->validateStructured($payload, $this->bundleWithLabs());

        $descriptions = implode(' | ', array_map(static fn ($v) => $v->description, $violations));
        self::assertStringContainsString('exceeds max', $descriptions);
    }

    /**
     * Schema definition self-test — guards against accidental drift in
     * required keys / max-items, which the JSON-schema mode would silently
     * accept on the provider side.
     */
    public function testSchemaDefinesRequiredTopLevelKeys(): void
    {
        $schema = PromptRegistry::getBriefingSchema();

        self::assertSame('openemr_clinical_briefing', $schema['name']);
        self::assertTrue($schema['strict']);
        self::assertSame(['today', 'attention', 'key_context'], $schema['schema']['required']);
        self::assertSame(PromptRegistry::TODAY_MAX_ITEMS, $schema['schema']['properties']['today']['maxItems']);
        self::assertSame(PromptRegistry::ATTENTION_MAX_ITEMS, $schema['schema']['properties']['attention']['maxItems']);
    }

    public function testStatsSchemaIsGated(): void
    {
        $plain = PromptRegistry::getBriefingSchema(false);
        $withStats = PromptRegistry::getBriefingSchema(true);

        self::assertArrayNotHasKey('stats', $plain['schema']['properties']['today']['items']['properties']);
        self::assertArrayHasKey('stats', $withStats['schema']['properties']['today']['items']['properties']);
        self::assertSame(PromptRegistry::STAT_MAX_ITEMS, $withStats['schema']['properties']['today']['items']['properties']['stats']['maxItems']);
        self::assertSame('1.7.0', PromptRegistry::getVersion());
        self::assertSame('1.7.0+stats', PromptRegistry::getVersion(true));
    }

    public function testBriefingJsonSchemaFileIsValidJson(): void
    {
        $path = dirname(__DIR__, 5) . '/schemas/briefing.json';
        $raw = file_get_contents($path);

        self::assertIsString($raw);
        $schema = json_decode($raw, true);

        self::assertIsArray($schema);
        self::assertSame('openemr_clinical_briefing', $schema['name']);
        self::assertSame(PromptRegistry::STAT_MAX_ITEMS, $schema['schema']['$defs']['briefing_item']['properties']['stats']['maxItems']);
    }

    /**
     * @return array{
     *   today: list<array<string, mixed>>,
     *   attention: list<array<string, mixed>>,
     *   key_context: array<string, mixed>
     * }
     */
    private function validPayload(): array
    {
        return [
            'today' => [],
            'attention' => [],
            'key_context' => [
                'active_problems' => [],
                'active_meds' => [],
                'allergies' => [],
                'last_vitals' => null,
                'last_encounter_date' => null,
            ],
        ];
    }

    private function bundleWithLabs(): VerifiedBundle
    {
        return (new VerificationLayer(new NullLogger()))->verify(new EvidenceBundle(
            pid: 1,
            medications: [],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: [
                'date' => '2026-05-01 00:00:00',
                'bps' => 124,
                'bpd' => 76,
                'weight' => null,
                'BMI' => null,
                'pulse' => null,
                'temperature' => null,
                'bps_series' => [],
                'bpd_series' => [],
                'weight_series' => [],
                'bmi_series' => [],
                'pulse_series' => [],
                'temperature_series' => [],
                'trend' => [
                    'bp' => 'insufficient_data',
                    'weight' => 'insufficient_data',
                    'bmi' => 'insufficient_data',
                    'pulse' => 'insufficient_data',
                    'temperature' => 'insufficient_data',
                ],
            ],
            reminders: [],
            labs: [
                [
                    'name' => 'Fasting glucose',
                    'value' => '108',
                    'units' => 'mg/dL',
                    'range' => '70-99',
                    'abnormal' => 'H',
                    'date' => '2026-05-01',
                ],
                [
                    'name' => 'A1c',
                    'value' => '5.9',
                    'units' => '%',
                    'range' => '4.0-5.6',
                    'abnormal' => 'H',
                    'date' => '2026-05-01',
                ],
            ],
            assembledAt: new \DateTimeImmutable('2026-05-01T00:00:00+00:00'),
        ));
    }
}
