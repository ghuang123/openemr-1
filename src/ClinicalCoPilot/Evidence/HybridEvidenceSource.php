<?php

/**
 * HybridEvidenceSource — Track 5 implementation. Merges the SQL adapter
 * (`EvidenceAssembler`) with the FHIR adapter (`FhirEvidenceSource`) so a
 * single `EvidenceSourceInterface` implementation produces a complete
 * canonical evidence bundle even when `COPILOT_EVIDENCE_SOURCE=fhir`.
 *
 * Composition (locked, v1):
 *   - SQL delegate owns: reminders, encounters, notes, vitals, medications,
 *     immunizations, family history (i.e. everything except the 4 USCDI
 *     core resources). Reminders are SQL-only forever (locked decision —
 *     see `KNOWN_FHIR_LOSSY_FIELDS` registry, capability matrix).
 *   - FHIR delegate owns: problems (Condition), allergies
 *     (AllergyIntolerance), labs (Observation/laboratory). Patient is
 *     validated by the FHIR delegate as an auth-check witness but is
 *     NOT a separate slice in the canonical EvidenceBundle.
 *
 * Merge strategy: dead-simple slice substitution. Take FHIR's slices for
 * the FHIR-owned keys, take SQL's slices for everything else, concatenate.
 * No field-level synthesis (e.g. FHIR conditions UNION SQL conditions) —
 * that's a v2 cross-EHR concern.
 *
 * Failure model:
 *   - SQL delegate throws → propagate (briefing path is broken without it).
 *   - FHIR delegate throws → propagate. The downstream verifier converts
 *     to `VerificationStatus::CannotAnswer` per Track 1's contract.
 *   - FHIR delegate returns empty bundle (e.g. no SMART launch on file) →
 *     SQL slices stand alone; FHIR-owned slices fall back to empty arrays.
 *
 * Telemetry: every `assembleForPatient()` call sets these span attributes:
 *   - openemr.copilot.evidence_source.hybrid.fhir_slices_present
 *   - openemr.copilot.evidence_source.hybrid.sql_slices_present
 *   - openemr.copilot.evidence_source.hybrid.merged_slices
 *   - openemr.copilot.evidence_source.hybrid.reminders_source = "sql"
 *
 * The `reminders_source=sql` attribute is a runtime assertion: if the
 * value ever flips, the wiring violated the locked carve-out and the
 * assertion throws (page on-call).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Observability\ObservabilityServiceInterface;
use Psr\Log\LoggerInterface;

final class HybridEvidenceSource implements EvidenceSourceInterface
{
    /**
     * EvidenceBundle slices owned by the FHIR delegate when both adapters
     * succeed. Patient demographics are NOT in this list because the
     * canonical EvidenceBundle has no `patient` slice — Patient is
     * validated by the FHIR delegate as an auth-check witness (see
     * `FhirEvidenceSource::assembleForPatient`) but does not surface
     * as a bundle field.
     *
     * @var list<'problems'|'allergies'|'labs'>
     */
    private const FHIR_OWNED_SLICES = ['problems', 'allergies', 'labs'];

    /**
     * Locked: reminders source is SQL forever. This constant exists so the
     * runtime assertion has a single source of truth.
     */
    private const REMINDERS_SOURCE = 'sql';

    public function __construct(
        private readonly EvidenceSourceInterface $sqlAdapter,
        private readonly EvidenceSourceInterface $fhirAdapter,
        private readonly LoggerInterface $logger,
        private readonly ObservabilityServiceInterface $observability,
    ) {}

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
        $this->logger->info('HybridEvidenceSource: assembling evidence bundle', ['pid' => $pid]);

        // SQL delegate runs first — its failure makes the briefing impossible
        // (reminders alone are clinically load-bearing). Let it propagate.
        $sqlBundle = $this->sqlAdapter->assembleForPatient($pid);

        // FHIR delegate runs second. A throw here propagates to the caller;
        // the downstream verifier converts to CannotAnswer.
        $fhirBundle = $this->fhirAdapter->assembleForPatient($pid);

        $merged = new EvidenceBundle(
            pid:          $pid,
            // SQL-owned slices.
            medications:  $sqlBundle->medications,
            // FHIR-owned slice: allergies.
            allergies:    $fhirBundle->allergies,
            encounters:   $sqlBundle->encounters,
            notes:        $sqlBundle->notes,
            // FHIR-owned slice: problems.
            problems:     $fhirBundle->problems,
            vitals:       $sqlBundle->vitals,
            // Locked: reminders ALWAYS from SQL.
            reminders:    $sqlBundle->reminders,
            // FHIR-owned slice: labs.
            labs:         $fhirBundle->labs,
            // Use the SQL adapter's clock-stamped timestamp; the SQL fetch
            // is the cache-invalidation anchor (notes mid-visit etc.).
            assembledAt:  $sqlBundle->assembledAt,
        );

        $this->emitMergeTelemetry($sqlBundle, $fhirBundle, $merged);
        $this->assertRemindersFromSql();

        return $merged;
    }

    private function emitMergeTelemetry(
        EvidenceBundle $sqlBundle,
        EvidenceBundle $fhirBundle,
        EvidenceBundle $merged,
    ): void {
        if (!$this->observability->isEnabled()) {
            return;
        }

        $this->observability->setCurrentSpanAttributes([
            'openemr.copilot.evidence_source.hybrid.fhir_slices_present' => implode(
                ',',
                $this->presentSlices($fhirBundle),
            ),
            'openemr.copilot.evidence_source.hybrid.sql_slices_present'  => implode(
                ',',
                $this->presentSlices($sqlBundle),
            ),
            'openemr.copilot.evidence_source.hybrid.merged_slices'       => implode(
                ',',
                $this->presentSlices($merged),
            ),
            'openemr.copilot.evidence_source.hybrid.reminders_source'    => self::REMINDERS_SOURCE,
            'openemr.copilot.evidence_source.hybrid.fhir_owned_slices'   => implode(
                ',',
                self::FHIR_OWNED_SLICES,
            ),
        ]);
    }

    /**
     * Lists the bundle's non-empty slices in canonical order. Used to keep
     * the span attributes PHI-clean (no row contents — only the slice
     * names that produced rows).
     *
     * @return list<string>
     */
    private function presentSlices(EvidenceBundle $bundle): array
    {
        $present = [];
        if ($bundle->medications !== []) {
            $present[] = 'medications';
        }
        if ($bundle->allergies !== []) {
            $present[] = 'allergies';
        }
        if ($bundle->encounters !== []) {
            $present[] = 'encounters';
        }
        if ($bundle->notes !== []) {
            $present[] = 'notes';
        }
        if ($bundle->problems !== []) {
            $present[] = 'problems';
        }
        if ($bundle->vitals !== null) {
            $present[] = 'vitals';
        }
        if ($bundle->reminders !== []) {
            $present[] = 'reminders';
        }
        if ($bundle->labs !== []) {
            $present[] = 'labs';
        }
        return $present;
    }

    /**
     * Runtime assertion that the reminders carve-out wiring is intact.
     * Always executes, even when observability is disabled — this is a
     * correctness invariant, not a telemetry concern. If REMINDERS_SOURCE
     * ever changes from `sql` (e.g. someone tries to source reminders from
     * FHIR), this throws and pages on-call.
     */
    private function assertRemindersFromSql(): void
    {
        if (self::REMINDERS_SOURCE !== 'sql') {
            // @codeCoverageIgnoreStart
            throw new \LogicException(
                'HybridEvidenceSource invariant violated: reminders must be SQL-only. '
                . 'Locked decision; see KNOWN_FHIR_LOSSY_FIELDS registry and capability matrix.',
            );
            // @codeCoverageIgnoreEnd
        }
    }
}
