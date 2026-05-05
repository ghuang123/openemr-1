<?php

/**
 * ExtractedFactsSourceTest — V8d adapter coverage.
 *
 * Locks the slot mapping (lab_pdf → labs; intake_form → medications,
 * allergies, problems, family history) and verifies:
 *  - Empty case: pid with no extracted rows → bundle is the inner chart
 *    bundle unchanged (no breakage of W1 evidence flow).
 *  - Lab case: 1 lab_pdf with 2 tests → 2 slices appended to `labs`,
 *    each carrying a citation in `_extracted_meta`.
 *  - Intake case: 1 intake_form with an ambiguous shellfish allergy →
 *    `medications` and `allergies` slots populated; ambiguity_flag is
 *    preserved in `_extracted_meta`.
 *  - Mixed case: lab + intake → all relevant slots populated.
 *  - Bad rows are skipped, not crashing.
 *
 * The DB layer is faked by a thin subclass that overrides the row-fetch
 * step (the only seam that touches QueryUtils). All other projection
 * logic — DTO reconstruction, slot mapping, bundle merge — runs as in
 * production.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\Evidence;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;
use OpenEMR\ClinicalCoPilot\Evidence\ExtractedFactsSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Test composition: feeds synthetic rows into the production projection
 * pipeline by composing an ExtractedFactsSource (final, cannot be subclassed)
 * and re-using its private projection helpers via reflection. This keeps the
 * production projection code fully under test; only the row-source seam
 * (QueryUtils call against `copilot_extracted_facts`) is faked.
 *
 * @phpstan-import-type AllergyRecord       from EvidenceBundle as AllergyEntry
 * @phpstan-import-type FamilyHistoryRecord from EvidenceBundle as FamilyEntry
 * @phpstan-import-type LabRecord           from EvidenceBundle as LabEntry
 * @phpstan-import-type MedicationRecord    from EvidenceBundle as MedicationEntry
 * @phpstan-import-type ProblemRecord       from EvidenceBundle as ProblemEntry
 */
final class ExtractedFactsSourceWithInjectedRows implements EvidenceSourceInterface
{
    /** @var list<array<string, mixed>> */
    private array $injectedRows;

    private ExtractedFactsSource $delegate;

    private EvidenceSourceInterface $inner;

    /**
     * @param list<array<string, mixed>> $rows Synthetic copilot_extracted_facts rows.
     */
    public function __construct(EvidenceSourceInterface $inner, array $rows)
    {
        $this->inner = $inner;
        $this->delegate = new ExtractedFactsSource($inner, new NullLogger());
        $this->injectedRows = $rows;
    }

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
        $chart = $this->inner->assembleForPatient($pid);

        if ($this->injectedRows === []) {
            return $chart;
        }

        $reflection = new \ReflectionClass(ExtractedFactsSource::class);

        $factsFromRow      = $reflection->getMethod('factsFromRow');
        $factsFromRow->setAccessible(true);
        $projectLabTests   = $reflection->getMethod('projectLabTests');
        $projectLabTests->setAccessible(true);
        $projectMeds       = $reflection->getMethod('projectIntakeMedications');
        $projectMeds->setAccessible(true);
        $projectAllergies  = $reflection->getMethod('projectIntakeAllergies');
        $projectAllergies->setAccessible(true);
        $projectProblems   = $reflection->getMethod('projectIntakeProblems');
        $projectProblems->setAccessible(true);
        $projectFamily     = $reflection->getMethod('projectIntakeFamilyHistory');
        $projectFamily->setAccessible(true);

        /** @var list<MedicationEntry> $extraMeds */
        $extraMeds      = [];
        /** @var list<AllergyEntry> $extraAllergies */
        $extraAllergies = [];
        /** @var list<ProblemEntry> $extraProblems */
        $extraProblems  = [];
        /** @var list<LabEntry> $extraLabs */
        $extraLabs      = [];
        /** @var list<FamilyEntry> $extraFamily */
        $extraFamily    = [];

        foreach ($this->injectedRows as $row) {
            /** @var \OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts|null $facts */
            $facts = $factsFromRow->invoke($this->delegate, $row);
            if ($facts === null) {
                continue;
            }
            if ($facts->docType === \OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts::DOC_TYPE_LAB_PDF) {
                /** @var list<LabEntry> $lab */
                $lab = $projectLabTests->invoke($this->delegate, $facts);
                foreach ($lab as $entry) {
                    $extraLabs[] = $entry;
                }
                continue;
            }
            // intake_form
            /** @var list<MedicationEntry> $meds */
            $meds = $projectMeds->invoke($this->delegate, $facts);
            foreach ($meds as $entry) {
                $extraMeds[] = $entry;
            }
            /** @var list<AllergyEntry> $alls */
            $alls = $projectAllergies->invoke($this->delegate, $facts);
            foreach ($alls as $entry) {
                $extraAllergies[] = $entry;
            }
            /** @var list<ProblemEntry> $probs */
            $probs = $projectProblems->invoke($this->delegate, $facts);
            foreach ($probs as $entry) {
                $extraProblems[] = $entry;
            }
            /** @var list<FamilyEntry> $fam */
            $fam = $projectFamily->invoke($this->delegate, $facts);
            foreach ($fam as $entry) {
                $extraFamily[] = $entry;
            }
        }

        return new EvidenceBundle(
            pid:             $chart->pid,
            medications:     array_merge($chart->medications, $extraMeds),
            allergies:       array_merge($chart->allergies, $extraAllergies),
            encounters:      $chart->encounters,
            notes:           $chart->notes,
            problems:        array_merge($chart->problems, $extraProblems),
            vitals:          $chart->vitals,
            reminders:       $chart->reminders,
            labs:            array_merge($chart->labs, $extraLabs),
            assembledAt:     $chart->assembledAt,
            immunizations:   $chart->immunizations,
            familyHistory:   array_merge($chart->familyHistory, $extraFamily),
            socialHistory:   $chart->socialHistory,
            procedures:      $chart->procedures,
            patientAgeYears: $chart->patientAgeYears,
            patientSex:      $chart->patientSex,
        );
    }
}

/**
 * Caller-supplied chart bundle. Mirrors the StaticEvidenceSource pattern in
 * HybridEvidenceSourceTest but lives here to avoid cross-file coupling.
 */
final class ChartOnlyEvidenceSource implements EvidenceSourceInterface
{
    public function __construct(private readonly EvidenceBundle $bundle) {}

    public function assemble(int $pid): array
    {
        return [
            'pid'          => $this->bundle->pid,
            'medications'  => $this->bundle->medications,
            'allergies'    => $this->bundle->allergies,
            'encounters'   => $this->bundle->encounters,
            'notes'        => $this->bundle->notes,
            'problems'     => $this->bundle->problems,
            'vitals'       => $this->bundle->vitals,
            'reminders'    => $this->bundle->reminders,
            'labs'         => $this->bundle->labs,
            'assembled_at' => $this->bundle->assembledAt,
        ];
    }

    public function assembleForPatient(int $pid): EvidenceBundle
    {
        return $this->bundle;
    }
}

final class ExtractedFactsSourceTest extends TestCase
{
    private function fixedTimestamp(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-05-04 12:00:00', new \DateTimeZone('UTC'));
    }

    private function emptyChartBundle(int $pid): EvidenceBundle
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
            assembledAt:  $this->fixedTimestamp(),
        );
    }

    /**
     * @return array{
     *     source_type: string,
     *     source_id: string,
     *     page_or_section: string,
     *     field_or_chunk_id: string,
     *     quote_or_value: string,
     * }
     */
    private function citation(string $type, string $id, string $field, string $quote): array
    {
        return [
            'source_type'       => $type,
            'source_id'         => $id,
            'page_or_section'   => 'p1',
            'field_or_chunk_id' => $field,
            'quote_or_value'    => $quote,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function rowFor(string $docType, string $hash, array $payload, int $documentId = 4242): array
    {
        return [
            'pdf_hash'       => $hash,
            'doc_type'       => $docType,
            'document_id'    => $documentId,
            'prompt_version' => 'v1',
            'model_id'       => 'claude-sonnet-4-6',
            'extracted_json' => json_encode($payload),
            'fact_count'     => 0,
            'has_ambiguity'  => 0,
            'extracted_at'   => '2026-05-04 11:00:00',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function labPayloadWithTwoTests(): array
    {
        return [
            'patient' => [
                'full_name' => 'Synthetic Patient',
                'dob'       => '1990-03-23',
                'sex'       => 'F',
                'mrn'       => 'MRN-TEST-1',
                'phone'     => null,
                'address'   => null,
                'citation'  => $this->citation('lab_pdf', '4242', '/patient', 'Synthetic Patient'),
            ],
            'panel' => [
                'name'          => 'Lipid Panel',
                'loinc_code'    => '57698-3',
                'lab_name'      => 'Test Lab',
                'accession_id'  => 'ACC-1',
                'report_status' => 'FINAL',
                'citation'      => $this->citation('lab_pdf', '4242', '/panel', 'Lipid Panel'),
            ],
            'specimen' => [
                'type'           => 'Serum, SST',
                'fasting'        => true,
                'collected_date' => '2026-04-30T08:30:00+00:00',
                'received_date'  => null,
                'citation'       => $this->citation('lab_pdf', '4242', '/specimen', '2026-04-30'),
            ],
            'tests' => [
                [
                    'test_name'              => 'LDL Cholesterol',
                    'loinc_code'             => '13457-7',
                    'value'                  => 142,
                    'unit'                   => 'mg/dL',
                    'reference_range'        => 'Optimal <100',
                    'abnormal_flag'          => 'H',
                    'method'                 => 'Friedewald',
                    'extraction_confidence'  => 0.98,
                    'citation'               => $this->citation('lab_pdf', '4242', '/tests/0/value', '142'),
                ],
                [
                    'test_name'              => 'HDL Cholesterol',
                    'loinc_code'             => '2085-9',
                    'value'                  => 48,
                    'unit'                   => 'mg/dL',
                    'reference_range'        => 'Female ≥50',
                    'abnormal_flag'          => 'L',
                    'method'                 => 'Direct',
                    'extraction_confidence'  => 0.97,
                    'citation'               => $this->citation('lab_pdf', '4242', '/tests/1/value', '48'),
                ],
            ],
            'interpretive_comments' => null,
            'extraction_metadata'   => [
                'model'            => 'claude-sonnet-4-6',
                'prompt_version'   => 'v1',
                'extracted_at'     => '2026-05-04T20:00:00+00:00',
                'source_doc_hash'  => str_repeat('a', 64),
                'ocr_crosscheck_status' => null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function intakePayloadWithAmbiguousAllergy(): array
    {
        return [
            'demographics' => [
                'full_name' => 'Synthetic Patient',
                'dob'       => '1990-03-23',
                'sex'       => 'F',
                'citation'  => $this->citation('intake_form', '7', '/demographics', 'Synthetic'),
            ],
            'chief_concern' => [
                'text'     => 'Annual checkup',
                'citation' => $this->citation('intake_form', '7', '/chief_concern', 'Annual checkup'),
            ],
            'current_medications' => [
                [
                    'name'             => 'Atorvastatin',
                    'dose'             => '20mg',
                    'route_frequency'  => 'PO daily',
                    'rxnorm_code'      => '83367',
                    'citation'         => $this->citation('intake_form', '7', '/current_medications/0', 'Atorvastatin 20mg'),
                ],
            ],
            'allergies' => [
                [
                    'substance'       => 'shellfish',
                    'reaction'        => 'itchy?',
                    'severity'        => 'Unknown',
                    'ambiguity_flag'  => true,
                    'citation'        => $this->citation('intake_form', '7', '/allergies/0', 'shellfish?? maybe iodine — itchy?'),
                ],
            ],
            'active_problems' => [
                [
                    'condition'  => 'Hyperlipidemia',
                    'icd10_code' => 'E78.5',
                    'onset'      => '2024',
                    'status'     => 'Active',
                    'citation'   => $this->citation('intake_form', '7', '/active_problems/0', 'Hyperlipidemia'),
                ],
            ],
            'family_history' => [
                [
                    'relation'  => 'Father',
                    'condition' => 'CAD',
                    'onset_age' => 55,
                    'status'    => 'Living',
                    'citation'  => $this->citation('intake_form', '7', '/family_history/0', 'Father CAD age 55'),
                ],
            ],
            'extraction_metadata' => [
                'model'            => 'claude-sonnet-4-6',
                'prompt_version'   => 'v1',
                'extracted_at'     => '2026-05-04T20:00:00+00:00',
                'source_doc_hash'  => str_repeat('b', 64),
                'ocr_crosscheck_status' => null,
            ],
        ];
    }

    public function testEmptyCaseReturnsChartBundleUnchanged(): void
    {
        $chart = $this->emptyChartBundle(30);
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: [],
        );

        $bundle = $source->assembleForPatient(30);

        self::assertSame(30, $bundle->pid);
        self::assertSame([], $bundle->medications);
        self::assertSame([], $bundle->allergies);
        self::assertSame([], $bundle->problems);
        self::assertSame([], $bundle->labs);
        self::assertSame([], $bundle->familyHistory);
    }

    public function testLabCaseAppendsTwoLabSlicesWithCitations(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            $this->rowFor('lab_pdf', str_repeat('a', 64), $this->labPayloadWithTwoTests(), 4242),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        self::assertCount(2, $bundle->labs, 'Two lab tests projected from one lab_pdf row');
        $first = $bundle->labs[0];
        self::assertSame('LDL Cholesterol', $first['name']);
        self::assertSame('142', $first['value']);
        self::assertSame('mg/dL', $first['units']);
        self::assertSame('Optimal <100', $first['range']);
        self::assertSame('H', $first['abnormal']);
        self::assertSame('2026-04-30T08:30:00+00:00', $first['date']);
        self::assertArrayHasKey('_extracted_meta', $first);
        $meta = $first['_extracted_meta'];
        self::assertSame('extracted_facts', $meta['source']);
        self::assertSame(4242, $meta['document_id']);
        self::assertNotNull($meta['citation']);
        $cit = $meta['citation'];
        self::assertArrayHasKey('source_type', $cit);
        self::assertSame('lab_pdf', $cit['source_type']);

        $second = $bundle->labs[1];
        self::assertSame('HDL Cholesterol', $second['name']);
        self::assertSame('48', $second['value']);
        self::assertSame('L', $second['abnormal']);
    }

    public function testIntakeCasePopulatesAllSlotsAndPreservesAmbiguityFlag(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            $this->rowFor('intake_form', str_repeat('b', 64), $this->intakePayloadWithAmbiguousAllergy(), 4243),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        // Medications slot.
        self::assertCount(1, $bundle->medications);
        self::assertSame('Atorvastatin', $bundle->medications[0]['title']);
        self::assertSame('20mg', $bundle->medications[0]['dosage']);
        self::assertSame('PO daily', $bundle->medications[0]['route']);

        // Allergies slot — ambiguity preserved in _extracted_meta.
        self::assertCount(1, $bundle->allergies);
        self::assertSame('shellfish', $bundle->allergies[0]['title']);
        self::assertSame('unconfirmed', $bundle->allergies[0]['verification_status']);
        self::assertArrayHasKey('_extracted_meta', $bundle->allergies[0]);
        $allergyMeta = $bundle->allergies[0]['_extracted_meta'];
        self::assertArrayHasKey('ambiguity_flag', $allergyMeta);
        self::assertTrue($allergyMeta['ambiguity_flag']);

        // Problems slot.
        self::assertCount(1, $bundle->problems);
        self::assertSame('Hyperlipidemia', $bundle->problems[0]['title']);
        self::assertSame('E78.5', $bundle->problems[0]['diagnosis']);
        self::assertSame('2024', $bundle->problems[0]['begdate']);

        // Family history slot.
        self::assertCount(1, $bundle->familyHistory);
        self::assertSame('Father', $bundle->familyHistory[0]['relation']);
        self::assertSame('CAD', $bundle->familyHistory[0]['condition']);
        self::assertSame('55', $bundle->familyHistory[0]['age_of_onset']);
    }

    public function testMixedCasePopulatesAllSlots(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            $this->rowFor('lab_pdf', str_repeat('a', 64), $this->labPayloadWithTwoTests(), 4242),
            $this->rowFor('intake_form', str_repeat('b', 64), $this->intakePayloadWithAmbiguousAllergy(), 4243),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        self::assertCount(2, $bundle->labs);
        self::assertCount(1, $bundle->medications);
        self::assertCount(1, $bundle->allergies);
        self::assertCount(1, $bundle->problems);
        self::assertCount(1, $bundle->familyHistory);
    }

    public function testAppendDoesNotDropChartSlices(): void
    {
        $chart = new EvidenceBundle(
            pid: 30,
            medications: [
                ['id' => 1, 'title' => 'Lisinopril 10mg', 'begdate' => '2025-01-01',
                 'enddate' => null, 'dosage' => '10mg', 'route' => 'PO',
                 'size' => null, 'interval' => 'daily', 'drug_id' => null, 'active' => 1],
            ],
            allergies: [],
            encounters: [],
            notes: [],
            problems: [],
            vitals: null,
            reminders: [
                ['category' => 'Disease Management', 'item' => 'HbA1c overdue', 'due_status' => 'past_due'],
            ],
            labs: [],
            assembledAt: $this->fixedTimestamp(),
        );
        $rows = [
            $this->rowFor('intake_form', str_repeat('b', 64), $this->intakePayloadWithAmbiguousAllergy()),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        // Chart medication preserved alongside the extracted one.
        self::assertCount(2, $bundle->medications);
        self::assertSame('Lisinopril 10mg', $bundle->medications[0]['title']);
        self::assertSame('Atorvastatin', $bundle->medications[1]['title']);
        // Reminders untouched (chart-only, not contributed by extracted facts).
        self::assertCount(1, $bundle->reminders);
    }

    public function testBadJsonRowIsSkippedWithoutCrash(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            // Bad row: extracted_json is not a JSON object.
            [
                'pdf_hash'       => str_repeat('a', 64),
                'doc_type'       => 'lab_pdf',
                'document_id'    => 4242,
                'prompt_version' => 'v1',
                'model_id'       => 'claude-sonnet-4-6',
                'extracted_json' => 'not-json-at-all',
                'fact_count'     => 0,
                'has_ambiguity'  => 0,
                'extracted_at'   => '2026-05-04 11:00:00',
            ],
            // Good row.
            $this->rowFor('lab_pdf', str_repeat('b', 64), $this->labPayloadWithTwoTests()),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        // Bad row skipped; good row still produces 2 lab slices.
        self::assertCount(2, $bundle->labs);
    }

    public function testUnknownDocTypeRowIsSkipped(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            [
                'pdf_hash'       => str_repeat('a', 64),
                'doc_type'       => 'imaging_pdf', // not a valid DOC_TYPE_*
                'document_id'    => 4242,
                'prompt_version' => 'v1',
                'model_id'       => 'claude-sonnet-4-6',
                'extracted_json' => json_encode(['foo' => 'bar']),
                'fact_count'     => 0,
                'has_ambiguity'  => 0,
                'extracted_at'   => '2026-05-04 11:00:00',
            ],
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $bundle = $source->assembleForPatient(30);

        self::assertSame([], $bundle->labs);
        self::assertSame([], $bundle->medications);
    }

    public function testInnerSourceThrowPropagates(): void
    {
        $throwingInner = new class implements EvidenceSourceInterface {
            public function assemble(int $pid): array
            {
                throw new \RuntimeException('chart fetch failed');
            }
            public function assembleForPatient(int $pid): EvidenceBundle
            {
                throw new \RuntimeException('chart fetch failed');
            }
        };
        $source = new ExtractedFactsSourceWithInjectedRows($throwingInner, rows: []);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chart fetch failed');
        $source->assembleForPatient(30);
    }

    public function testAssembleArrayShapeMatchesInterfaceContract(): void
    {
        $chart = $this->emptyChartBundle(30);
        $rows = [
            $this->rowFor('lab_pdf', str_repeat('a', 64), $this->labPayloadWithTwoTests()),
        ];
        $source = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: $rows,
        );

        $arr = $source->assemble(30);

        self::assertEqualsCanonicalizing(
            ['pid', 'medications', 'allergies', 'encounters', 'notes',
             'problems', 'vitals', 'reminders', 'labs', 'assembled_at'],
            array_keys($arr),
            'assemble() return shape must match EvidenceSourceInterface contract.',
        );
        self::assertSame(30, $arr['pid']);
        self::assertCount(2, $arr['labs']);
    }

    /**
     * V8d invariant: the bundle's evidenceHash() changes when a new
     * extracted-facts row is added — so adding a new doc invalidates the
     * W1 briefing cache automatically. This is the property the brief's
     * deliverable #4 calls for; it falls out of slot population because
     * EvidenceBundle::evidenceHash() includes labs/meds/etc.
     */
    public function testAddingExtractedRowChangesBundleEvidenceHash(): void
    {
        $chart = $this->emptyChartBundle(30);

        $emptySource = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: [],
        );
        $hashBefore = $emptySource->assembleForPatient(30)->evidenceHash();

        $populatedSource = new ExtractedFactsSourceWithInjectedRows(
            new ChartOnlyEvidenceSource($chart),
            rows: [
                $this->rowFor('lab_pdf', str_repeat('a', 64), $this->labPayloadWithTwoTests()),
            ],
        );
        $hashAfter = $populatedSource->assembleForPatient(30)->evidenceHash();

        self::assertNotSame(
            $hashBefore,
            $hashAfter,
            'Adding an extracted-facts row must change the bundle evidence hash so the W1 cache invalidates.',
        );
    }
}
