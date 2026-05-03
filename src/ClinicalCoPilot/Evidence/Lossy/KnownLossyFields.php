<?php

/**
 * KnownLossyFields — registry of acknowledged lossy mappings between OpenEMR's
 * SQL evidence shape and the FHIR R4 evidence shape produced by
 * FhirEvidenceSource (Track 2).
 *
 * The dual-adapter parity test (DualAdapterParityTest) consults this registry
 * before flagging a field-level mismatch as a regression. Any mismatch on a
 * field path NOT registered here fails the parity test with a
 * PARITY_REGRESSION error — forcing every new lossy mapping to be a
 * deliberate, reviewed decision rather than silently absorbed.
 *
 * Track 1 deferred shipping this registry to Track 2 because Track 2 is the
 * first real consumer. The five seed entries below come verbatim from Track 1
 * spec §6.4.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Lossy;

final class KnownLossyFields
{
    /**
     * Returns all registered lossy fields. Implemented as a method (rather
     * than a `public const ENTRIES = [...]` array of objects, which PHP does
     * not allow) so the registry stays a typed PHP construct fully checkable
     * by PHPStan level 10.
     *
     * @return list<LossyField>
     */
    public static function entries(): array
    {
        return [
            // 1. allergies[*].severity — canonical 8→3 collapse.
            new LossyField(
                fieldPath: 'allergies[*].severity',
                openEmrShape: '8 enum values: mild|mild_to_moderate|moderate|moderate_to_severe|severe|life_threatening_severity|fatal|unassigned',
                fhirShape: 'AllergyIntolerance.criticality: 3 values low|high|unable-to-assess',
                reasonLossy: 'FHIR R4 AllergyIntolerance.criticality does not encode severity gradations; six clinical severities collapse to two risk buckets.',
                mitigationRef: 'ACCEPTED v1: SQL adapter reads lists.severity_al verbatim; FHIR adapter surfaces the criticality bucket. v2: lobby for FHIR R5 severity coding.',
            ),
            // 2. reminders[*] — entire evidence type. Permanent gap.
            new LossyField(
                fieldPath: 'reminders[*]',
                openEmrShape: 'list<{category, item, due_status}> from test_rules_clinic() (library/clinical_rules.php)',
                fhirShape: 'No FHIR R4 resource mirrors the OpenEMR rules-engine output.',
                reasonLossy: 'Clinical reminders are computed by a procedural OpenEMR rules engine; there is no FHIR resource that mirrors this output.',
                mitigationRef: 'Track 5 (hybrid orchestrator) merges SQL-sourced reminders with FHIR-sourced everything-else; FhirEvidenceSource never owns reminders. Documented as "OpenEMR-only" in COPILOT_FHIR_CAPABILITY_MATRIX.md.',
            ),
            // 3. encounters[*].provider_id — int FK vs uuid reference.
            new LossyField(
                fieldPath: 'encounters[*].provider_id',
                openEmrShape: 'int user id from users.id',
                fhirShape: 'Encounter.participant.individual.reference is a Practitioner UUID',
                reasonLossy: 'integer FK vs uuid reference — not lossy in clinical content, but lossy as a join key (downstream code that joined on provider_id cannot use the FHIR shape directly).',
                mitigationRef: 'Track 2 v1 scope does NOT include Encounter — encounters slice ships empty from FHIR adapter. Tracked here for Track 6 (Phase 1 Encounter expansion).',
            ),
            // 4. notes[*].body — SOAP composite.
            new LossyField(
                fieldPath: 'notes[*].body',
                openEmrShape: '400-char concatenation of subjective | objective | assessment | plan',
                fhirShape: 'DocumentReference resources with separate sections; no SOAP-composite endpoint',
                reasonLossy: 'The briefing-window 400-char composite is an OpenEMR-Co-Pilot-specific shape; FHIR returns full sections, not the truncated composite.',
                mitigationRef: 'Track 2 v1 scope does NOT include DocumentReference — notes slice ships empty from FHIR adapter. Tracked here for Track 6 (Phase 1 notes expansion). Composite assembly is documented client-side.',
            ),
            // 5. vitals.BMI — derived field.
            new LossyField(
                fieldPath: 'vitals.BMI',
                openEmrShape: 'form_vitals.BMI column (may be NULL or stored value)',
                fhirShape: 'Observation with LOINC 39156-5; FHIR may compute BMI on the fly or return null where OpenEMR stored a value',
                reasonLossy: 'OpenEMR stores explicit BMI; FHIR may or may not return one depending on whether the upstream Observation was recorded.',
                mitigationRef: 'Track 2 v1 scope does NOT include Vitals Observation category — vitals slice ships null from FHIR adapter. Tracked here for Track 6 (Phase 1 vitals expansion).',
            ),
        ];
    }

    /**
     * Convenience for the parity rig: returns the registered field paths only.
     *
     * @return list<string>
     */
    public static function fieldPaths(): array
    {
        return array_map(static fn(LossyField $f): string => $f->fieldPath, self::entries());
    }

    /**
     * True if the given field path is registered as a known lossy field.
     */
    public static function isRegistered(string $fieldPath): bool
    {
        return in_array($fieldPath, self::fieldPaths(), true);
    }
}
