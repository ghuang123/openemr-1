<?php

/**
 * JsonSchemaValidatorTest — covers the structured-shape validator (S12).
 *
 * The validator is the second line of defense behind the OpenRouter
 * `response_format: {type: "json_schema"}` envelope. The schema constrains
 * what providers emit; this validator catches malformed payloads when (a)
 * the provider doesn't honour structured output, (b) decoding fails, or
 * (c) downstream code mutates the payload.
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
}
