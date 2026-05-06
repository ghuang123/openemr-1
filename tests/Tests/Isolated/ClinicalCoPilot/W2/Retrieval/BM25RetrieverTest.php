<?php

/**
 * BM25RetrieverTest — pure-PHP BM25 over a tiny clinical corpus.
 *
 * Verified behaviours (no API key required):
 *   - "diabetes A1c" hits the ADA chunk first.
 *   - Score is strictly positive for matched chunks; non-matched omitted.
 *   - Empty corpus and empty query are handled gracefully ([] returned).
 *   - Top-K clamps to corpus size.
 *   - Latency on a 50-chunk corpus is well under the 100ms isolated bound.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Retrieval\BM25Retriever;
use PHPUnit\Framework\TestCase;

final class BM25RetrieverTest extends TestCase
{
    public function testDiabetesA1cQueryReturnsAdaChunkFirst(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());
        $results   = $retriever->retrieve('diabetes A1c target type 2', topK: 3);

        self::assertNotEmpty($results, 'BM25 must return at least one result for a matching query');
        self::assertSame(1, $results[0]->chunkId, 'ADA HbA1c chunk must rank first');
        self::assertGreaterThan(0.0, $results[0]->score, 'BM25 score must be strictly positive');
        self::assertSame('ADA Standards of Care 2024', $results[0]->sourceDoc);
    }

    public function testRanksMostRelevantHigherThanIncidentalOverlap(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());
        $results   = $retriever->retrieve('asthma reliever inhaler', topK: 3);

        self::assertNotEmpty($results);
        self::assertSame(7, $results[0]->chunkId, 'GINA Track-1 chunk must rank first for asthma+reliever');
    }

    public function testEmptyCorpusReturnsEmpty(): void
    {
        $retriever = new BM25Retriever([]);
        $results   = $retriever->retrieve('anything', topK: 5);

        self::assertSame([], $results);
        self::assertSame(0, $retriever->corpusSize());
    }

    public function testEmptyQueryReturnsEmpty(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());

        self::assertSame([], $retriever->retrieve('', topK: 5));
        self::assertSame([], $retriever->retrieve('   ', topK: 5));
    }

    public function testNonPositiveTopKReturnsEmpty(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());

        self::assertSame([], $retriever->retrieve('diabetes', topK: 0));
        self::assertSame([], $retriever->retrieve('diabetes', topK: -1));
    }

    public function testTopKClampsToCorpusSize(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());
        $results   = $retriever->retrieve('asthma diabetes copd hypertension', topK: 100);

        self::assertLessThanOrEqual(10, count($results));
    }

    public function testStopWordsAreIgnored(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());
        $results   = $retriever->retrieve('the of and is', topK: 5);

        self::assertSame([], $results, 'A query of only stop-words must yield no results');
    }

    public function testPunctuationSplitsTokens(): void
    {
        $retriever = new BM25Retriever(self::tinyCorpus());
        // A hyphenated query and a space-separated query should tokenize
        // identically and produce the same ranking. "Type 2 diabetes A1c"
        // matches the HbA1c target chunk in either spelling.
        $hyphenated = $retriever->retrieve('type-2 diabetes A1c', topK: 3);
        $spaced     = $retriever->retrieve('type 2 diabetes A1c', topK: 3);

        self::assertNotEmpty($hyphenated);
        self::assertNotEmpty($spaced);
        self::assertSame($spaced[0]->chunkId, $hyphenated[0]->chunkId);
    }

    public function testLatencyOnFiftyChunkCorpusIsUnderHundredMs(): void
    {
        $corpus = self::syntheticFiftyChunkCorpus();

        $retriever = new BM25Retriever($corpus);

        $start = microtime(true);
        $retriever->retrieve('diabetes A1c hypertension blood pressure asthma reliever', topK: 50);
        $elapsedMs = (microtime(true) - $start) * 1000.0;

        self::assertLessThan(
            100.0,
            $elapsedMs,
            sprintf('BM25 retrieve on 50-chunk corpus took %.2fms (target: <100ms isolated)', $elapsedMs),
        );
    }

    public function testIdfPenalisesCommonTerms(): void
    {
        // "diabetes" appears in 3 of the 10 chunks; "tuning fork" in 1.
        // The chunk that uniquely contains "monofilament tuning fork" should
        // outrank chunks that match only common terms.
        $retriever = new BM25Retriever(self::tinyCorpus());
        $results   = $retriever->retrieve('monofilament tuning fork', topK: 3);

        self::assertNotEmpty($results);
        self::assertSame(4, $results[0]->chunkId, 'Foot-exam chunk must dominate on rare-term match');
    }

    public function testBadConstructorParamsThrow(): void
    {
        $this->expectException(\DomainException::class);
        new BM25Retriever([], k1: -0.1);
    }

    public function testBadBParamThrows(): void
    {
        $this->expectException(\DomainException::class);
        new BM25Retriever([], b: 1.5);
    }

    /**
     * Verifies that the DB row shape (id BIGINT cast to int, chunk_text,
     * source_doc, page_or_section) that the AJAX wiring produces is accepted
     * without errors and yields correct retrieval results.
     *
     * This mirrors the array_map() projection in clinical_copilot_ajax.php that
     * loads rows from copilot_guideline_chunks into BM25Retriever.
     */
    public function testGuidelineChunkDbRowShapeIsAccepted(): void
    {
        // Simulate the projection from QueryUtils::fetchRecords() rows.
        // DB returns strings for all columns (ADODB surface); the AJAX site
        // casts id to int and the others to string before passing here.
        $dbRows = [
            [
                'id'              => '1',
                'chunk_text'      => 'For most adults with type 2 diabetes an HbA1c target below 7 percent is recommended.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p47 §6.2',
            ],
            [
                'id'              => '2',
                'chunk_text'      => 'GINA recommends as-needed low-dose ICS-formoterol as preferred reliever for asthma.',
                'source_doc'      => 'GINA Asthma Strategy 2024',
                'page_or_section' => 'ch3_track1',
            ],
        ];

        // Apply the same projection the AJAX wiring uses.
        $corpus = array_map(
            static fn (array $row): array => [
                'id'              => (int) $row['id'],
                'chunk_text'      => (string) $row['chunk_text'],
                'source_doc'      => (string) $row['source_doc'],
                'page_or_section' => (string) $row['page_or_section'],
            ],
            $dbRows,
        );

        $retriever = new BM25Retriever($corpus);

        self::assertSame(2, $retriever->corpusSize(), 'Both DB rows must be indexed');

        $results = $retriever->retrieve('diabetes A1c target', topK: 2);

        self::assertNotEmpty($results, 'BM25 must return results for a matching query');
        self::assertSame(1, $results[0]->chunkId, 'ADA chunk must rank first for diabetes query');
        self::assertSame('ADA Standards of Care 2024', $results[0]->sourceDoc);
    }

    /**
     * Verifies the defensive branch: when the DB returns no rows the AJAX
     * wiring logs a warning and passes [] to BM25Retriever. The retriever must
     * handle this gracefully (same as testEmptyCorpusReturnsEmpty, but here we
     * assert corpus size and empty retrieval explicitly as a regression guard
     * for the wiring path).
     */
    public function testEmptyCorpusFromDbFallbackIsHandledGracefully(): void
    {
        // AJAX wiring sets $bm25Corpus = [] when $guidelineRows is empty.
        $retriever = new BM25Retriever([]);

        self::assertSame(0, $retriever->corpusSize(), 'Empty corpus must report size 0');
        self::assertSame([], $retriever->retrieve('diabetes', topK: 5), 'Empty corpus must return []');
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private static function tinyCorpus(): array
    {
        return [
            [
                'id'              => 1,
                'chunk_text'      => 'For most non-pregnant adults with type 2 diabetes a hemoglobin A1c (HbA1c) target of less than 7 percent is recommended. Stricter targets such as below 6.5 percent may be appropriate for selected patients with short disease duration.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p47 §6.2',
            ],
            [
                'id'              => 2,
                'chunk_text'      => 'Metformin is the preferred initial pharmacologic agent for type 2 diabetes management in most adults. Continue while tolerated. Contraindicated in patients with eGFR below 30.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p82 §9.1',
            ],
            [
                'id'              => 3,
                'chunk_text'      => 'Statins are recommended for primary prevention of cardiovascular disease in adults aged 40 to 75 with cardiovascular risk factors and a 10-year ASCVD risk of 10 percent or higher.',
                'source_doc'      => 'USPSTF Preventive Recommendations 2024',
                'page_or_section' => 'statin_primary_prevention',
            ],
            [
                'id'              => 4,
                'chunk_text'      => 'Comprehensive foot evaluation in diabetes should test for loss of protective sensation using a 10-g monofilament plus a tuning fork at 128 Hz. Vibration perception threshold is acceptable.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p150 §11.3',
            ],
            [
                'id'              => 5,
                'chunk_text'      => 'In adults aged 60 and older, JNC8 recommends pharmacologic treatment to lower blood pressure at systolic 150 mmHg or higher with a goal below 150/90 mmHg.',
                'source_doc'      => 'JNC8 Hypertension Panel Report',
                'page_or_section' => 'recommendation_1',
            ],
            [
                'id'              => 6,
                'chunk_text'      => 'COPD diagnosis requires post-bronchodilator FEV1/FVC less than 0.70 confirming persistent airflow limitation. Spirometry is mandatory.',
                'source_doc'      => 'GOLD COPD Report 2024',
                'page_or_section' => 'ch1_definition',
            ],
            [
                'id'              => 7,
                'chunk_text'      => 'GINA recommends as-needed low-dose ICS-formoterol as the preferred reliever for asthma in Track 1. SABA alone reliever use is no longer preferred because of exacerbation risk.',
                'source_doc'      => 'GINA Asthma Strategy 2024',
                'page_or_section' => 'ch3_track1',
            ],
            [
                'id'              => 8,
                'chunk_text'      => 'Cervical cancer screening is recommended in women aged 21 to 65 with cytology every 3 years from 21 to 29 and either cytology, hrHPV, or cotesting from 30 to 65.',
                'source_doc'      => 'USPSTF Preventive Recommendations 2024',
                'page_or_section' => 'cervical_cancer_screening',
            ],
            [
                'id'              => 9,
                'chunk_text'      => 'Lipid panel measurement annually is recommended for all adults with diabetes with more frequent measurements after starting or changing lipid-lowering therapy.',
                'source_doc'      => 'ADA Standards of Care 2024',
                'page_or_section' => 'p128 §10.3',
            ],
            [
                'id'              => 10,
                'chunk_text'      => 'Adults aged 50 to 80 with a 20 pack-year smoking history should be screened annually for lung cancer with low-dose CT.',
                'source_doc'      => 'USPSTF Preventive Recommendations 2024',
                'page_or_section' => 'lung_cancer_screening',
            ],
        ];
    }

    /**
     * @return list<array{id: int, chunk_text: string, source_doc: string, page_or_section: string}>
     */
    private static function syntheticFiftyChunkCorpus(): array
    {
        $base = self::tinyCorpus();
        $out  = [];
        // Five copies of the 10-chunk base to reach exactly 50 entries with
        // unique ids — sufficient for a deterministic latency probe.
        for ($i = 0; $i < 5; $i++) {
            foreach ($base as $row) {
                $out[] = [
                    'id'              => $row['id'] + $i * 100,
                    'chunk_text'      => $row['chunk_text'],
                    'source_doc'      => $row['source_doc'],
                    'page_or_section' => $row['page_or_section'] . '#' . $i,
                ];
            }
        }
        return $out;
    }
}
