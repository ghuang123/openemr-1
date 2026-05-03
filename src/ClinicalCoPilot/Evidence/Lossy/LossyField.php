<?php

/**
 * LossyField — value object for an entry in the KNOWN_FHIR_LOSSY_FIELDS registry.
 *
 * Each instance documents a single field path where the SQL-side and FHIR-side
 * adapter outputs are expected to differ, why, and where the mitigation lives.
 *
 * Track 1 deferred shipping the registry; Track 2 ships it together with the
 * first real consumer (`FhirEvidenceSource` + `DualAdapterParityTest`).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Lossy;

final readonly class LossyField
{
    /**
     * @param string $fieldPath    Dotted/bracket path inside the evidence bundle
     *                             (e.g. `allergies[*].severity`, `vitals.BMI`).
     * @param string $openEmrShape Concise human description of OpenEMR's native shape.
     * @param string $fhirShape    Concise human description of the FHIR R4 shape.
     * @param string $reasonLossy  One-line clinical/technical explanation of the mismatch.
     * @param string $mitigationRef Where the mitigation is documented (path, doc, or
     *                              `ACCEPTED v1: ...` for accepted variances).
     */
    public function __construct(
        public string $fieldPath,
        public string $openEmrShape,
        public string $fhirShape,
        public string $reasonLossy,
        public string $mitigationRef,
    ) {}
}
