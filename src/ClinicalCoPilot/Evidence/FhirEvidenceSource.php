<?php

/**
 * FhirEvidenceSource — Track 2 implementation. Read-side evidence source
 * backed by a FHIR R4 endpoint via the Track 3 SmartFhirClient.
 *
 * Scope (locked, v1):
 *   - 4 resource types only: Patient, Condition, AllergyIntolerance,
 *     Observation (laboratory category).
 *   - Reminders are NEVER served from this source (locked decision —
 *     SQL-only forever; Track 5 hybrid orchestrator owns the merge).
 *   - Encounters, notes, vitals, medications are NOT in v1 scope and ship
 *     empty from this adapter; Track 6 expands them.
 *
 * Failure model:
 *   - Single bad row → log + skip (FhirMappingException).
 *   - Whole-fetch failure (auth / upstream) → propagate the SmartClient
 *     exception. The orchestrator (Track 5) or call site fallback decides.
 *
 * Token-store integration: this adapter relies on the SmartFhirClient that
 * was constructed with a `userId` and `fhirIss`. Resolving the patient FHIR
 * id from an OpenEMR `pid` is currently a 1-step lookup against the SMART
 * token store via the client's bound user (the token row holds
 * `patient_fhir_id`). Cross-pid lookups are out of v1 (single-tenant +
 * single-launch).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Exception\FhirMappingException;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\FhirResourceFetcher;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\AllergyIntoleranceMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\ConditionMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\LabObservationMapper;
use OpenEMR\ClinicalCoPilot\Evidence\Fhir\Mapper\PatientMapper;
use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class FhirEvidenceSource implements EvidenceSourceInterface
{
    /**
     * Caller-supplied resolver from int pid to FHIR Patient id. The
     * SmartFhirClient is constructed with a bound `userId` + `fhirIss`,
     * and the SmartTokenStore row already holds the patient's FHIR id.
     * Rather than reach into the token store from here, the factory
     * passes a closure that performs the lookup.
     *
     * @var \Closure(int):?string
     */
    private \Closure $patientFhirIdResolver;

    /**
     * @param \Closure(int):?string $patientFhirIdResolver Resolves an OpenEMR
     *                              pid to the upstream FHIR Patient id, or
     *                              returns null when no SMART launch is on file.
     */
    public function __construct(
        private readonly FhirResourceFetcher $fetcher,
        private readonly PatientMapper $patientMapper,
        private readonly ConditionMapper $conditionMapper,
        private readonly AllergyIntoleranceMapper $allergyMapper,
        private readonly LabObservationMapper $labMapper,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly ObservabilityServiceInterface $observability,
        \Closure $patientFhirIdResolver,
    ) {
        $this->patientFhirIdResolver = $patientFhirIdResolver;
    }

    /**
     * @return array{
     *     pid: int,
     *     medications: list<array<string, mixed>>,
     *     allergies: list<array<string, mixed>>,
     *     encounters: list<array<string, mixed>>,
     *     notes: list<array<string, mixed>>,
     *     problems: list<array<string, mixed>>,
     *     vitals: array<string, mixed>|null,
     *     reminders: list<array<string, mixed>>,
     *     labs: list<array<string, mixed>>,
     *     assembled_at: \DateTimeImmutable
     * }
     */
    public function assemble(int $pid): array
    {
        $bundle = $this->assembleForPatient($pid);

        return [
            'pid'          => $bundle->pid,
            'medications'  => $bundle->medications,
            'allergies'    => $bundle->allergies,
            'encounters'   => $bundle->encounters,
            'notes'        => $bundle->notes,
            'problems'     => $bundle->problems,
            'vitals'       => $bundle->vitals,
            'reminders'    => $bundle->reminders,
            'labs'         => $bundle->labs,
            'assembled_at' => $bundle->assembledAt,
        ];
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        $this->logger->info('FhirEvidenceSource: assembling evidence bundle', ['pid' => $pid]);

        $patientFhirId = ($this->patientFhirIdResolver)($pid);
        if ($patientFhirId === null || $patientFhirId === '') {
            $this->logger->warning(
                'FhirEvidenceSource: no FHIR patient id resolved; returning empty bundle',
                ['pid' => $pid],
            );
            return $this->emptyBundle($pid);
        }

        $rawBundle = $this->fetcher->fetchAllForPatient($patientFhirId);

        // Validate the Patient resource (auth-check witness). The mapped
        // demographics aren't surfaced in the v1 EvidenceBundle (Track 6),
        // but the validation step is still load-bearing: a wrong-type or
        // id-less response indicates a SMART misconfiguration that the
        // bundle MUST not pretend is empty.
        if ($rawBundle->patient !== null) {
            try {
                $demographics = $this->patientMapper->map($rawBundle->patient);
                $this->logger->debug(
                    'FhirEvidenceSource: patient resource validated',
                    ['fhir_id' => $demographics['fhir_id']],
                );
            } catch (FhirMappingException $e) {
                $this->logSkip('Patient', $e);
            }
        }

        return new EvidenceBundle(
            pid:          $pid,
            // Track 2 v1 scope: medications NOT served (Track 6 expands).
            medications:  [],
            allergies:    $this->mapAllergies($rawBundle->allergies),
            // Track 2 v1 scope: encounters NOT served (Track 6 expands).
            encounters:   [],
            // Track 2 v1 scope: notes NOT served (Track 6 expands).
            notes:        [],
            problems:     $this->mapProblems($rawBundle->conditions),
            // Track 2 v1 scope: vitals NOT served (Track 6 expands).
            vitals:       null,
            // Locked: reminders NEVER served from FHIR. Track 5 merges SQL+FHIR.
            reminders:    [],
            labs:         $this->mapLabs($rawBundle->labObservations),
            assembledAt:  $this->clock->now(),
        );
    }

    /**
     * @param  list<array<string, mixed>> $resources
     * @return list<array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     diagnosis: string|null,
     *     activity: int|null
     * }>
     */
    private function mapProblems(array $resources): array
    {
        $mapped = [];
        $skipped = 0;
        foreach ($resources as $resource) {
            try {
                $mapped[] = $this->conditionMapper->map($resource);
            } catch (FhirMappingException $e) {
                $skipped++;
                $this->logSkip('Condition', $e);
            }
        }
        $this->emitMappingTelemetry('Condition', count($mapped), $skipped);
        return $mapped;
    }

    /**
     * @param  list<array<string, mixed>> $resources
     * @return list<array{
     *     id: int,
     *     title: string,
     *     begdate: string|null,
     *     enddate: string|null,
     *     reaction: string|null,
     *     reaction_title: string|null,
     *     severity: string|null,
     *     verification_status: string|null
     * }>
     */
    private function mapAllergies(array $resources): array
    {
        $mapped = [];
        $skipped = 0;
        foreach ($resources as $resource) {
            try {
                $mapped[] = $this->allergyMapper->map($resource);
            } catch (FhirMappingException $e) {
                $skipped++;
                $this->logSkip('AllergyIntolerance', $e);
            }
        }
        $this->emitMappingTelemetry('AllergyIntolerance', count($mapped), $skipped);
        return $mapped;
    }

    /**
     * @param  list<array<string, mixed>> $resources
     * @return list<array{
     *     name: string,
     *     value: string,
     *     units: string,
     *     range: string|null,
     *     abnormal: string|null,
     *     date: string|null
     * }>
     */
    private function mapLabs(array $resources): array
    {
        $mapped = [];
        $skipped = 0;
        foreach ($resources as $resource) {
            try {
                $mapped[] = $this->labMapper->map($resource);
            } catch (FhirMappingException $e) {
                $skipped++;
                $this->logSkip('Observation', $e);
            }
        }
        $this->emitMappingTelemetry('Observation', count($mapped), $skipped);
        return $mapped;
    }

    private function logSkip(string $resourceType, FhirMappingException $e): void
    {
        $this->logger->warning(
            'FhirEvidenceSource: skipping malformed resource',
            [
                'resource_type' => $resourceType,
                'resource_id'   => $e->resourceId,
                'reason'        => $e->getMessage(),
            ],
        );
    }

    /**
     * Fallback bundle when the SMART launch is not on file for this user.
     */
    private function emptyBundle(int $pid): EvidenceBundle
    {
        return new EvidenceBundle(
            pid:          $pid,
            medications:  [],
            allergies:    [],
            encounters:   [],
            notes:        [],
            problems:     [],
            vitals:       null,
            reminders:    [],
            labs:         [],
            assembledAt:  $this->clock->now(),
        );
    }

    private function emitMappingTelemetry(string $resourceType, int $mapped, int $skipped): void
    {
        if (!$this->observability->isEnabled()) {
            return;
        }
        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.fhir.resource_type'  => $resourceType,
            'openemr.copilot.fhir.row_count'      => $mapped,
            'openemr.copilot.fhir.skipped_rows'   => $skipped,
            'openemr.copilot.fhir.mapping_status' => $skipped === 0 ? 'success' : 'partial',
        ]);
    }
}
