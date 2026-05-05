<?php

/**
 * ExtractedFacts — typed result of an IntakeExtractor run.
 *
 * Wraps the schema-validated JSON payload (lab_pdf or intake_form) plus the
 * provenance metadata needed by downstream consumers (FHIR persistence,
 * EvidenceAssembler, eval gate). Holding the JSON as `array<string, mixed>`
 * is intentional: the JSON Schema is the authoritative type definition; PHP
 * type narrowing on a 100+ field schema would balloon this class for no
 * runtime safety benefit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Dto;

final readonly class ExtractedFacts
{
    public const DOC_TYPE_LAB_PDF     = 'lab_pdf';
    public const DOC_TYPE_INTAKE_FORM = 'intake_form';

    private const ALLOWED_DOC_TYPES = [
        self::DOC_TYPE_LAB_PDF,
        self::DOC_TYPE_INTAKE_FORM,
    ];

    /**
     * @param string                $docType        One of DOC_TYPE_*.
     * @param string                $sourceDocHash  SHA-256 hex digest of the source bytes.
     * @param int                   $documentId     OpenEMR `documents` table row id, or 0 if not yet persisted.
     * @param array<string, mixed>  $payload        Schema-validated extraction payload.
     * @param string                $promptVersion  Bumping invalidates the D14 cache.
     * @param string                $modelId        e.g. "claude-sonnet-4-6".
     * @param \DateTimeImmutable    $extractedAt    UTC timestamp of the extraction.
     * @param bool                  $cacheHit       True if loaded from D14 cache.
     * @param int                   $inputTokens    LLM input tokens (0 on cache hit).
     * @param int                   $outputTokens   LLM output tokens (0 on cache hit).
     * @param float                 $latencyMs      End-to-end latency for THIS call (cache lookup or live LLM).
     * @param float                 $costUsd        USD cost (0 on cache hit).
     * @param int                   $factCount      Convenience: number of clinical facts extracted.
     * @param bool                  $hasAmbiguity   Convenience: true if any allergy/finding has ambiguity_flag=true.
     */
    public function __construct(
        public string $docType,
        public string $sourceDocHash,
        public int $documentId,
        public array $payload,
        public string $promptVersion,
        public string $modelId,
        public \DateTimeImmutable $extractedAt,
        public bool $cacheHit,
        public int $inputTokens,
        public int $outputTokens,
        public float $latencyMs,
        public float $costUsd,
        public int $factCount,
        public bool $hasAmbiguity,
    ) {
        if (!in_array($docType, self::ALLOWED_DOC_TYPES, true)) {
            throw new \DomainException('ExtractedFacts: invalid docType ' . $docType);
        }
        if ($sourceDocHash === '' || strlen($sourceDocHash) !== 64) {
            throw new \DomainException('ExtractedFacts: sourceDocHash must be a 64-char hex SHA-256');
        }
    }

    /**
     * Returns the patient block from the payload, or null if absent.
     *
     * @return array<string, mixed>|null
     */
    public function patient(): ?array
    {
        $key = $this->docType === self::DOC_TYPE_LAB_PDF ? 'patient' : 'demographics';
        $block = $this->payload[$key] ?? null;
        if (!is_array($block)) {
            return null;
        }
        $out = [];
        foreach ($block as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /**
     * Returns the lab tests array (lab_pdf only), or [] otherwise.
     *
     * @return list<array<string, mixed>>
     */
    public function labTests(): array
    {
        if ($this->docType !== self::DOC_TYPE_LAB_PDF) {
            return [];
        }
        $tests = $this->payload['tests'] ?? [];
        if (!is_array($tests)) {
            return [];
        }
        $out = [];
        foreach ($tests as $t) {
            if (!is_array($t)) {
                continue;
            }
            $row = [];
            foreach ($t as $k => $v) {
                $row[(string) $k] = $v;
            }
            $out[] = $row;
        }
        return $out;
    }
}
