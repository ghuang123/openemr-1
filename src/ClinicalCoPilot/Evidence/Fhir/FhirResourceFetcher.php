<?php

/**
 * FhirResourceFetcher — fetches the 4 FHIR R4 resource types that
 * FhirEvidenceSource consumes (Patient, Condition, AllergyIntolerance,
 * Observation/lab) sequentially via the Track 3 SmartFhirClient.
 *
 * Per the orchestrator simplifications: no bulk export, no batch, no
 * `_include`, no `_revinclude`, no `_lastUpdated` filtering, no Track-2-level
 * retry (SmartFhirClient already owns 401/429/5xx). 404 on a search becomes
 * an empty collection because some patient charts legitimately have no
 * entries in some categories.
 *
 * Telemetry: emits one span attribute set per resource fetch under the
 * `openemr.copilot.fhir.*` prefix (already covered by the Co-Pilot allowlist).
 *
 * Reminders are SQL-only forever. The fetcher is therefore unaware of any
 * "reminder" resource type.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Fhir;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use OpenEMR\ClinicalCoPilot\Smart\Exception\SmartUpstreamException;
use OpenEMR\ClinicalCoPilot\Smart\SmartFhirClient;
use Psr\Log\LoggerInterface;

final class FhirResourceFetcher
{
    public function __construct(
        private readonly SmartFhirClient $client,
        private readonly LoggerInterface $logger,
        private readonly ObservabilityServiceInterface $observability,
    ) {}

    /**
     * Fetch all 4 resource types for the given FHIR patient id.
     *
     * Propagates SmartReauthRequiredException / SmartUpstreamException /
     * SmartRateLimitException unchanged — the orchestrator (or call site
     * fallback) decides whether to fall back to SQL or surface the error.
     */
    public function fetchAllForPatient(string $patientFhirId): FhirBundle
    {
        if ($patientFhirId === '') {
            $this->logger->warning('FhirResourceFetcher: empty patientFhirId; returning empty bundle');
            return new FhirBundle(patient: null, conditions: [], allergies: [], labObservations: []);
        }

        $patient = $this->fetchPatient($patientFhirId);
        $conditions = $this->fetchConditions($patientFhirId);
        $allergies = $this->fetchAllergies($patientFhirId);
        $labs = $this->fetchLabObservations($patientFhirId);

        return new FhirBundle(
            patient: $patient,
            conditions: $conditions,
            allergies: $allergies,
            labObservations: $labs,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPatient(string $patientFhirId): ?array
    {
        $startedAt = microtime(true);
        try {
            $resource = $this->client->getResource('Patient', $patientFhirId);
            $this->emitTelemetry('Patient', 1, $startedAt, 'success');
            return $resource;
        } catch (SmartUpstreamException $e) {
            if ($e->httpStatus === 404) {
                $this->emitTelemetry('Patient', 0, $startedAt, 'success');
                return null;
            }
            $this->emitTelemetry('Patient', 0, $startedAt, 'failed');
            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchConditions(string $patientFhirId): array
    {
        return $this->fetchSearch(
            resourceType: 'Condition',
            query: [
                'patient'         => $patientFhirId,
                'clinical-status' => 'active,recurrence,relapse',
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAllergies(string $patientFhirId): array
    {
        return $this->fetchSearch(
            resourceType: 'AllergyIntolerance',
            query: ['patient' => $patientFhirId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchLabObservations(string $patientFhirId): array
    {
        return $this->fetchSearch(
            resourceType: 'Observation',
            query: [
                'patient'  => $patientFhirId,
                'category' => 'laboratory',
                '_count'   => 100,
            ],
        );
    }

    /**
     * @param  array<string, scalar|null> $query
     * @return list<array<string, mixed>>
     */
    private function fetchSearch(string $resourceType, array $query): array
    {
        $startedAt = microtime(true);
        try {
            $bundle = $this->client->search($resourceType, $query);
        } catch (SmartUpstreamException $e) {
            if ($e->httpStatus === 404) {
                $this->emitTelemetry($resourceType, 0, $startedAt, 'success');
                return [];
            }
            $this->emitTelemetry($resourceType, 0, $startedAt, 'failed');
            throw $e;
        }

        $resources = $this->extractEntries($bundle);
        $this->emitTelemetry($resourceType, count($resources), $startedAt, 'success');
        return $resources;
    }

    /**
     * Pull `entry[*].resource` out of a FHIR searchset Bundle. Skips entries
     * whose resource is missing or non-array; never throws.
     *
     * @param  array<string, mixed> $bundle
     * @return list<array<string, mixed>>
     */
    private function extractEntries(array $bundle): array
    {
        $entry = $bundle['entry'] ?? null;
        if (!is_array($entry)) {
            return [];
        }
        $resources = [];
        foreach ($entry as $row) {
            if (!is_array($row)) {
                continue;
            }
            $resource = $row['resource'] ?? null;
            if (!is_array($resource)) {
                continue;
            }
            /** @var array<string, mixed> $resource */
            $resources[] = $resource;
        }
        return $resources;
    }

    private function emitTelemetry(
        string $resourceType,
        int $rowCount,
        float $startedAt,
        string $mappingStatus,
    ): void {
        if (!$this->observability->isEnabled()) {
            return;
        }
        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.fhir.resource_type'     => $resourceType,
            'openemr.copilot.fhir.fetch_duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            'openemr.copilot.fhir.row_count'         => $rowCount,
            'openemr.copilot.fhir.mapping_status'    => $mappingStatus,
        ]);
    }
}
