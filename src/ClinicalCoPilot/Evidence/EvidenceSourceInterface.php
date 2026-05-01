<?php

/**
 * EvidenceSourceInterface — pluggable read-side evidence source for Clinical Co-Pilot.
 *
 * Track 1 of the Co-Pilot FHIR hybrid plan introduces this seam so the read
 * path can be swapped between the legacy SQL assembler and a future FHIR
 * adapter (Track 2) without touching call sites. The interface is deliberately
 * narrow: only the two public methods Co-Pilot already consumes.
 *
 * The locked array shape on `assemble()` matches `EvidenceAssembler::assemble()`
 * verbatim. Any new implementation MUST honor the same shape so PHPStan
 * level 10 verifies callers without per-implementation narrowing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

interface EvidenceSourceInterface
{
    /**
     * Assemble a chart-evidence array for the patient.
     *
     * The returned shape is locked — see EvidenceAssembler::assemble() for the
     * canonical reference implementation. Implementations MUST return exactly
     * these keys with these types so call sites can rely on the shape without
     * implementation-specific narrowing.
     *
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
    public function assemble(int $pid): array;

    /**
     * Assemble a typed evidence bundle for the patient.
     */
    public function assembleForPatient(int $pid): EvidenceBundle;
}
