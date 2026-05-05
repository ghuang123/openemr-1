<?php

/**
 * EvidenceBundle — minimal structured evidence keyed to one pid.
 *
 * This is a read-only value object. The evidence assembler populates it;
 * the verification layer annotates it; the LLM synthesis layer consumes it.
 * It must never leave the OpenEMR trust boundary with direct patient identifiers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

/**
 * @phpstan-type ExtractedMeta array{
 *     source: string,
 *     doc_type: string,
 *     document_id: int,
 *     pdf_hash: string,
 *     citation: array<string, mixed>|null,
 *     ambiguity_flag?: bool
 * }
 *
 * @phpstan-type MedicationRecord array{
 *     id: int,
 *     title: string,
 *     begdate: string|null,
 *     enddate: string|null,
 *     dosage: string|null,
 *     route: string|null,
 *     size: string|null,
 *     interval: string|null,
 *     drug_id: int|null,
 *     active: int|null,
 *     _extracted_meta?: ExtractedMeta
 * }
 *
 * @phpstan-type AllergyRecord array{
 *     id: int,
 *     title: string,
 *     begdate: string|null,
 *     enddate: string|null,
 *     reaction: string|null,
 *     reaction_title: string|null,
 *     severity: string|null,
 *     verification_status: string|null,
 *     _extracted_meta?: ExtractedMeta
 * }
 *
 * @phpstan-type EncounterRecord array{
 *     id: int,
 *     date: string|null,
 *     reason: string|null,
 *     facility: string|null,
 *     provider_id: int|null
 * }
 *
 * @phpstan-type NoteRecord array{
 *     id: int,
 *     date: string|null,
 *     body: string,
 *     encounter_id: int|null
 * }
 *
 * @phpstan-type ProblemRecord array{
 *     id: int,
 *     title: string,
 *     begdate: string|null,
 *     enddate: string|null,
 *     diagnosis: string|null,
 *     activity: int|null,
 *     _extracted_meta?: ExtractedMeta
 * }
 *
 * @phpstan-type VitalsSeriesPoint array{date: string|null, value: float|int|null}
 *
 * @phpstan-type VitalsTrends array{
 *     bp: 'up'|'down'|'stable'|'insufficient_data',
 *     weight: 'up'|'down'|'stable'|'insufficient_data',
 *     bmi: 'up'|'down'|'stable'|'insufficient_data',
 *     pulse: 'up'|'down'|'stable'|'insufficient_data',
 *     temperature: 'up'|'down'|'stable'|'insufficient_data'
 * }
 *
 * @phpstan-type VitalsRecord array{
 *     date: string|null,
 *     bps: int|null,
 *     bpd: int|null,
 *     weight: float|null,
 *     BMI: float|null,
 *     pulse: int|null,
 *     temperature: float|null,
 *     bps_series: list<VitalsSeriesPoint>,
 *     bpd_series: list<VitalsSeriesPoint>,
 *     weight_series: list<VitalsSeriesPoint>,
 *     bmi_series: list<VitalsSeriesPoint>,
 *     pulse_series: list<VitalsSeriesPoint>,
 *     temperature_series: list<VitalsSeriesPoint>,
 *     trend: VitalsTrends
 * }
 *
 * @phpstan-type ReminderRecord array{
 *     category: string,
 *     item: string,
 *     due_status: string
 * }
 *
 * @phpstan-type LabRecord array{
 *     name: string,
 *     value: string,
 *     units: string,
 *     range: string|null,
 *     abnormal: string|null,
 *     date: string|null,
 *     _extracted_meta?: ExtractedMeta
 * }
 *
 * @phpstan-type ImmunizationRecord array{
 *     id: int,
 *     cvx: string|null,
 *     name: string,
 *     date: string|null,
 *     note: string|null
 * }
 *
 * @phpstan-type FamilyHistoryRecord array{
 *     relation: string,
 *     condition: string,
 *     age_of_onset: string|null,
 *     deceased_age: string|null,
 *     _extracted_meta?: ExtractedMeta
 * }
 *
 * @phpstan-type SocialHistoryRecord array{
 *     tobacco_status: string|null,
 *     alcohol_status: string|null,
 *     drugs_status: string|null,
 *     occupation: string|null,
 *     exercise: string|null,
 *     last_updated: string|null
 * }
 *
 * @phpstan-type ProcedureRecord array{
 *     procedure_name: string,
 *     ordered_date: string|null,
 *     result_status: string|null,
 *     report_date: string|null
 * }
 */
final readonly class EvidenceBundle
{
    /**
     * @param int                          $pid             Patient ID (stays inside the trust boundary).
     * @param list<MedicationRecord>       $medications
     * @param list<AllergyRecord>          $allergies
     * @param list<EncounterRecord>        $encounters      Most recent visible encounters (newest first).
     * @param list<NoteRecord>             $notes           Notes associated with the encounters above.
     * @param list<ProblemRecord>          $problems        Active medical problem list (diagnoses).
     * @param VitalsRecord|null            $vitals          Most recent vitals record, or null if none recorded.
     * @param list<ReminderRecord>         $reminders       Active/past-due clinical reminders from the rules engine.
     * @param list<LabRecord>              $labs            Recent lab results (newest first, max 10).
     * @param \DateTimeImmutable           $assembledAt     UTC timestamp of assembly.
     * @param list<ImmunizationRecord>     $immunizations   Phase 1: most-recent immunization per CVX (older summarized).
     * @param list<FamilyHistoryRecord>    $familyHistory   Phase 1: structured family-history rows (empty when sparse).
     * @param SocialHistoryRecord|null     $socialHistory   Phase 1: latest social-history snapshot, or null if none.
     * @param list<ProcedureRecord>        $procedures      Phase 1: last 10 procedure orders + result status.
     * @param ?int                         $patientAgeYears Age in whole years at time of assembly, or null if not resolved.
     * @param ?string                      $patientSex      Sex as stored in patient_data.sex (e.g. "Male", "Female"), or null if not resolved.
     */
    public function __construct(
        public int $pid,
        public array $medications,
        public array $allergies,
        public array $encounters,
        public array $notes,
        public array $problems,
        public ?array $vitals,
        public array $reminders,
        public array $labs,
        public \DateTimeImmutable $assembledAt,
        public array $immunizations = [],
        public array $familyHistory = [],
        public ?array $socialHistory = null,
        public array $procedures = [],
        public ?int $patientAgeYears = null,
        public ?string $patientSex = null,
    ) {}

    /**
     * SHA-256 of clinically relevant fields. Changes when any medication,
     * allergy, problem, vitals, reminder, encounter, or note changes —
     * triggering cache invalidation automatically.
     *
     * Notes are included as (id, date) keys so that a nurse adding a note
     * mid-visit invalidates the cache, preventing the doctor from reading a
     * stale briefing that pre-dates the update.
     */
    public function evidenceHash(): string
    {
        $encounterKeys = array_map(
            static fn(array $enc): array => ['id' => $enc['id'], 'date' => $enc['date']],
            $this->encounters,
        );
        $noteKeys = array_map(
            static fn(array $note): array => ['id' => $note['id'], 'date' => $note['date']],
            $this->notes,
        );
        return hash('sha256', (string) json_encode([
            'pid'            => $this->pid,
            'medications'    => $this->medications,
            'allergies'      => $this->allergies,
            'encounters'     => $encounterKeys,
            'notes'          => $noteKeys,
            'problems'       => $this->problems,
            'vitals'         => $this->vitals,
            'reminders'      => $this->reminders,
            'labs'           => $this->labs,
            'immunizations'  => $this->immunizations,
            'family_history' => $this->familyHistory,
            'social_history' => $this->socialHistory,
            'procedures'     => $this->procedures,
            'patient_age'    => $this->patientAgeYears,
            'patient_sex'    => $this->patientSex,
        ]));
    }
}
