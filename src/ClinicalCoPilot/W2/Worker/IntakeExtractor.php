<?php

/**
 * IntakeExtractor — Stage 1 worker: lab PDF + intake form ingestion.
 *
 * Pipeline:
 *   1. Hash the source bytes (SHA-256) — used as the cache key (D14).
 *   2. ExtractionCache lookup. Hit → return persisted ExtractedFacts.
 *   3. Cache miss → call AnthropicClient::extractFromDocument with the
 *      authoritative JSON Schema as the tool input_schema.
 *   4. JsonSchemaValidator validates the model output. Invalid → throw.
 *   5. Stamp metadata (model_id, prompt_version, extracted_at, hash).
 *   6. Detect ambiguity (any allergy/finding with `ambiguity_flag: true`).
 *   7. ExtractionCache store.
 *   8. Return ExtractedFacts.
 *
 * The projection to FHIR Observations happens in {@see FhirObservationProjector}
 * — a pure transformation invoked by callers that need the FHIR shape.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Worker;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;
use OpenEMR\ClinicalCoPilot\Llm\DocumentExtractorClient;
use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCacheInterface;
use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator;
use OpenEMR\ClinicalCoPilot\W2\Schema\SchemaLoader;
use Psr\Log\LoggerInterface;

final class IntakeExtractor
{
    /**
     * Bumping this constant cleanly invalidates the D14 cache.
     * v1.1 — added explicit per-object field-list rules to prevent the model
     *        from borrowing rxnorm_code/snomed_code across object types
     *        (intake form, observed on scanned PNGs).
     */
    public const PROMPT_VERSION = 'v1.1';

    private const TOOL_NAME_LAB_PDF     = 'submit_lab_extraction';
    private const TOOL_NAME_INTAKE_FORM = 'submit_intake_extraction';

    private const PROMPT_LAB_PDF =
        "You are a clinical data extraction assistant. Extract structured facts from this lab report.\n\n"
        . "RULES (in priority order):\n"
        . "1. TRUTH: only emit values that appear verbatim in the document. Do not infer, normalise, or compute.\n"
        . "2. CITATIONS: every required citation field must point to the exact location in the source. The\n"
        . "   `quote_or_value` must be the unmodified text from the document.\n"
        . "3. SCHEMA: conform exactly to the tool input_schema. Required fields are required.\n"
        . "4. AMBIGUITY: if a value is unclear, ambiguous, or partially obscured, mark it with the most\n"
        . "   conservative interpretation and explain in `interpretive_comments`.\n\n"
        . "Submit the result by calling the tool. Do not write a free-text reply.";

    private const PROMPT_INTAKE_FORM =
        "You are a clinical data extraction assistant. Extract structured facts from this intake form.\n\n"
        . "RULES (in priority order):\n"
        . "1. TRUTH: only emit values that appear verbatim. Do not infer.\n"
        . "2. CITATIONS: every required citation must point to the exact field. `quote_or_value` is the\n"
        . "   unmodified text as written.\n"
        . "3. AMBIGUITY: when an entry contains uncertainty markers (\"shellfish?? maybe iodine\", \"itchy?\",\n"
        . "   \"unsure\"), set `ambiguity_flag: true` on that allergy/finding row. NEVER auto-confirm.\n"
        . "4. NKDA: if the patient explicitly states no known drug allergies, return ONE allergy row with\n"
        . "   substance=\"NKDA\" and snomed_code=\"409137002\". An empty allergies array means \"not asked\".\n"
        . "5. SCHEMA STRICTNESS: each object must contain ONLY the fields listed for THAT object in the\n"
        . "   tool input_schema. Do NOT borrow fields from sibling objects. Common mistakes to avoid:\n"
        . "   - Allergies have `substance`, `reaction`, `severity`, `onset`, `snomed_code`, `ambiguity_flag`,\n"
        . "     `citation` — and ONLY those. Do NOT add `rxnorm_code` to an allergy.\n"
        . "   - Medications have `name`, `dose`, `route_frequency`, `started`, `rxnorm_code`, `reason`,\n"
        . "     `citation`. Do NOT add `snomed_code` to a medication.\n"
        . "   - Family history has `relation`, `condition`, `snomed_code`, `onset_age`, `status`, `citation`.\n"
        . "   - Active problems have `condition`, `icd10_code`, `snomed_code`, `onset`, `status`, `citation`.\n"
        . "   When in doubt, OMIT the field rather than add an unlisted one.\n\n"
        . "Submit the result by calling the tool. Do not write a free-text reply.";

    public function __construct(
        private readonly DocumentExtractorClient $anthropic,
        private readonly SchemaLoader $schemaLoader,
        private readonly JsonSchemaValidator $validator,
        private readonly ExtractionCacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Detects the document type from the file extension and contents (heuristic
     * MVP: caller passes docType explicitly to remove ambiguity).
     *
     * @throws CoPilotException
     */
    public function extract(string $filePath, string $docType, int $documentId, int $pid): ExtractedFacts
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new CoPilotException('IntakeExtractor: file not readable: ' . $filePath);
        }

        $hash = $this->hashFile($filePath);

        $cached = $this->cache->get($hash, self::PROMPT_VERSION, $docType);
        if ($cached !== null) {
            $this->logger->info('W2: extraction.cache_hit', [
                'doc_type'        => $docType,
                'pdf_hash_prefix' => substr($hash, 0, 12),
                'document_id'     => $documentId,
                'fact_count'      => $cached->factCount,
            ]);
            // Refresh document_id in case the cached row was written for a
            // different DocumentReference (same bytes, re-uploaded).
            return $this->withDocumentId($cached, $documentId);
        }

        $this->logger->info('W2: extraction.cache_miss', [
            'doc_type'        => $docType,
            'pdf_hash_prefix' => substr($hash, 0, 12),
            'document_id'     => $documentId,
        ]);

        $schema   = $this->schemaLoader->loadFor($docType);
        $toolName = $this->toolNameFor($docType);
        $prompt   = $this->promptFor($docType);

        $result = $this->anthropic->extractFromDocument(
            filePath: $filePath,
            responseSchema: [
                'name'   => $toolName,
                'strict' => true,
                'schema' => $schema,
            ],
            extractionPrompt: $prompt,
        );

        $payload = $this->stampMetadata($result->payload, $hash, $result->modelId);

        $validation = $this->validator->validate($payload, $schema);
        if (!$validation->valid) {
            // Schema error messages are JSON Schema paths + Opis error text — no
            // PHI (no extracted values). Safe to log and surface in the exception
            // for debuggability.
            $this->logger->error('W2: extraction.schema_invalid', [
                'doc_type'        => $docType,
                'pdf_hash_prefix' => substr($hash, 0, 12),
                'error_count'     => count($validation->errors),
                'errors'          => $validation->errors,
            ]);
            throw new CoPilotException(
                'IntakeExtractor: model output failed JSON Schema validation ('
                . count($validation->errors) . ' error' . (count($validation->errors) === 1 ? '' : 's') . '): '
                . implode(' | ', array_slice($validation->errors, 0, 5))
            );
        }

        $facts = new ExtractedFacts(
            docType:       $docType,
            sourceDocHash: $hash,
            documentId:    $documentId,
            payload:       $payload,
            promptVersion: self::PROMPT_VERSION,
            modelId:       $result->modelId,
            extractedAt:   new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            cacheHit:      false,
            inputTokens:   $result->inputTokens,
            outputTokens:  $result->outputTokens,
            latencyMs:     $result->latencyMs,
            costUsd:       $result->costUsd,
            factCount:     $this->countFacts($payload, $docType),
            hasAmbiguity:  $this->detectAmbiguity($payload),
        );

        $this->cache->put($facts, $pid);

        $this->logger->info('W2: extraction.persisted', [
            'doc_type'        => $docType,
            'pdf_hash_prefix' => substr($hash, 0, 12),
            'document_id'     => $documentId,
            'fact_count'      => $facts->factCount,
            'has_ambiguity'   => $facts->hasAmbiguity,
            'cost_usd'        => round($facts->costUsd, 6),
        ]);

        return $facts;
    }

    /**
     * Computes the SHA-256 hex digest of the source file.
     */
    private function hashFile(string $filePath): string
    {
        $hash = hash_file('sha256', $filePath);
        if ($hash === false) {
            throw new CoPilotException('IntakeExtractor: failed to hash file: ' . $filePath);
        }
        return $hash;
    }

    private function toolNameFor(string $docType): string
    {
        return match ($docType) {
            ExtractedFacts::DOC_TYPE_LAB_PDF     => self::TOOL_NAME_LAB_PDF,
            ExtractedFacts::DOC_TYPE_INTAKE_FORM => self::TOOL_NAME_INTAKE_FORM,
            default                              => throw new CoPilotException('IntakeExtractor: unsupported docType ' . $docType),
        };
    }

    private function promptFor(string $docType): string
    {
        return match ($docType) {
            ExtractedFacts::DOC_TYPE_LAB_PDF     => self::PROMPT_LAB_PDF,
            ExtractedFacts::DOC_TYPE_INTAKE_FORM => self::PROMPT_INTAKE_FORM,
            default                              => throw new CoPilotException('IntakeExtractor: unsupported docType ' . $docType),
        };
    }

    /**
     * Ensures `extraction_metadata` is present and stamped with our trusted
     * server-side values. The model is asked to fill these in but we
     * overwrite — never trust the model for cache key or audit metadata.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function stampMetadata(array $payload, string $hash, string $modelId): array
    {
        $existing = $payload['extraction_metadata'] ?? [];
        $existing = is_array($existing) ? $existing : [];

        $existing['model']           = $modelId;
        $existing['prompt_version']  = self::PROMPT_VERSION;
        $existing['extracted_at']    = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::ATOM);
        $existing['source_doc_hash'] = $hash;
        if (!array_key_exists('ocr_crosscheck_status', $existing)) {
            $existing['ocr_crosscheck_status'] = null;
        }

        $payload['extraction_metadata'] = $existing;
        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function countFacts(array $payload, string $docType): int
    {
        if ($docType === ExtractedFacts::DOC_TYPE_LAB_PDF) {
            $tests = $payload['tests'] ?? [];
            return is_array($tests) ? count($tests) : 0;
        }
        // Intake form: sum the medically meaningful array sections.
        $count = 0;
        foreach (['active_problems', 'current_medications', 'allergies', 'family_history'] as $key) {
            $bucket = $payload[$key] ?? [];
            if (is_array($bucket)) {
                $count += count($bucket);
            }
        }
        return $count;
    }

    /**
     * Detects an ambiguity_flag=true on any allergy or finding — the Chen
     * shellfish edge case is the canonical example.
     *
     * @param array<string, mixed> $payload
     */
    private function detectAmbiguity(array $payload): bool
    {
        $allergies = $payload['allergies'] ?? [];
        if (!is_array($allergies)) {
            return false;
        }
        foreach ($allergies as $a) {
            if (is_array($a) && ($a['ambiguity_flag'] ?? false) === true) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns a copy of $facts with the documentId field set to $documentId.
     * Used after a cache hit so the downstream FHIR projector points at the
     * correct DocumentReference for this upload event.
     */
    private function withDocumentId(ExtractedFacts $facts, int $documentId): ExtractedFacts
    {
        if ($facts->documentId === $documentId) {
            return $facts;
        }
        return new ExtractedFacts(
            docType:       $facts->docType,
            sourceDocHash: $facts->sourceDocHash,
            documentId:    $documentId,
            payload:       $facts->payload,
            promptVersion: $facts->promptVersion,
            modelId:       $facts->modelId,
            extractedAt:   $facts->extractedAt,
            cacheHit:      true,
            inputTokens:   $facts->inputTokens,
            outputTokens:  $facts->outputTokens,
            latencyMs:     $facts->latencyMs,
            costUsd:       $facts->costUsd,
            factCount:     $facts->factCount,
            hasAmbiguity:  $facts->hasAmbiguity,
        );
    }
}
