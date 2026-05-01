<?php

/**
 * FhirEvidenceSource — v1 stub. Track 2 fills these methods in.
 *
 * This file ships in Track 1 only as the gate Track 2 unblocks: the
 * EvidenceSourceFactory can already route to it, but invocation throws
 * until the FHIR adapter lands.
 *
 * Reminders (clinical_rules.php) are NEVER served from the FHIR source.
 * Track 5 (hybrid orchestrator) is responsible for merging SQL-reminders
 * with FHIR-other when COPILOT_EVIDENCE_SOURCE=fhir.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence;

final class FhirEvidenceSource implements EvidenceSourceInterface
{
    public function assemble(int $pid): array
    {
        throw new \LogicException('FHIR evidence source not yet implemented (Track 2)');
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        throw new \LogicException('FHIR evidence source not yet implemented (Track 2)');
    }
}
