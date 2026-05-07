<?php

/**
 * BM25Retriever — pure-PHP BM25 over a small clinical-guideline corpus.
 *
 * Corpus shape (each entry):
 *   ['id' => int, 'chunk_text' => string, 'source_doc' => string,
 *    'page_or_section' => string]
 *
 * The retriever pre-tokenizes once at construction time so query-time
 * scoring touches only ints and floats. For a 50-chunk corpus this stays
 * comfortably under the 30ms target on commodity hardware.
 *
 * Scoring (Robertson-Sparck-Jones / Okapi BM25):
 *
 *   score(q, d) = sum over t in q of:
 *       IDF(t) * ((tf(t,d) * (k1 + 1)) /
 *                 (tf(t,d) + k1 * (1 - b + b * |d| / avgdl)))
 *
 *   IDF(t)     = ln( (N - df(t) + 0.5) / (df(t) + 0.5) + 1 )
 *
 * Defaults k1=1.5, b=0.75 are the Anserini / Lucene defaults and a sensible
 * starting point for short clinical chunks.
 *
 * Tokenization: lowercase ASCII fold, strip non-alphanumeric (preserve
 * word-internal digits like "a1c"), split on whitespace, drop a small
 * English stop-word list. Medical abbreviation expansion (HbA1c ↔
 * hemoglobin A1c, etc.) is the responsibility of the caller — see
 * `W2_ARCHITECTURE` §6.0 ClinicalQueryNormalizer (out of scope here).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

final class BM25Retriever implements RetrieverInterface
{
    private const DEFAULT_K1 = 1.5;
    private const DEFAULT_B  = 0.75;

    /**
     * Minimal stop word list. We deliberately keep this short — clinical
     * questions are already terse, so over-aggressive stop-word removal
     * eats signal ("of" matters in "left ventricle ejection fraction of").
     *
     * @var array<string, true>
     */
    private const STOP_WORDS = [
        'a' => true, 'an' => true, 'and' => true, 'are' => true,
        'as' => true, 'at' => true, 'be' => true, 'by' => true,
        'for' => true, 'from' => true, 'has' => true, 'have' => true,
        'in' => true, 'is' => true, 'it' => true, 'its' => true,
        'of' => true, 'on' => true, 'or' => true, 'that' => true,
        'the' => true, 'to' => true, 'was' => true, 'were' => true,
        'will' => true, 'with' => true,
    ];

    /**
     * Per-chunk struct: tokens, term-frequency map, length, source metadata.
     *
     * @var list<array{
     *     id: int,
     *     chunk_text: string,
     *     source_doc: string,
     *     page_or_section: string,
     *     length: int,
     *     tf: array<string, int>,
     * }>
     */
    private array $chunks = [];

    /** @var array<string, int> term -> document frequency */
    private array $documentFrequency = [];

    private int $documentCount = 0;
    private float $avgDocLength = 0.0;

    /**
     * @param list<array{
     *     id: int,
     *     chunk_text: string,
     *     source_doc: string,
     *     page_or_section: string,
     * }> $corpus
     */
    public function __construct(
        array $corpus,
        private readonly float $k1 = self::DEFAULT_K1,
        private readonly float $b = self::DEFAULT_B,
    ) {
        if ($k1 <= 0.0) {
            throw new \DomainException('BM25Retriever: k1 must be positive');
        }
        if ($b < 0.0 || $b > 1.0) {
            throw new \DomainException('BM25Retriever: b must be in [0, 1]');
        }
        $this->indexCorpus($corpus);
    }

    /**
     * @param list<array{
     *     id: int,
     *     chunk_text: string,
     *     source_doc: string,
     *     page_or_section: string,
     * }> $corpus
     */
    private function indexCorpus(array $corpus): void
    {
        $totalLength = 0;
        foreach ($corpus as $row) {
            $tokens = self::tokenize($row['chunk_text']);
            if (count($tokens) === 0) {
                // Skip empty chunks rather than embed a zero-length entry that
                // would explode the avgdl normalization.
                continue;
            }

            $tf = [];
            foreach ($tokens as $tok) {
                $tf[$tok] = ($tf[$tok] ?? 0) + 1;
            }

            foreach (array_keys($tf) as $term) {
                $this->documentFrequency[$term] = ($this->documentFrequency[$term] ?? 0) + 1;
            }

            $length = count($tokens);
            $totalLength += $length;

            $this->chunks[] = [
                'id'              => $row['id'],
                'chunk_text'      => $row['chunk_text'],
                'source_doc'      => $row['source_doc'],
                'page_or_section' => $row['page_or_section'],
                'length'          => $length,
                'tf'              => $tf,
            ];
        }

        $this->documentCount = count($this->chunks);
        $this->avgDocLength  = $this->documentCount > 0
            ? $totalLength / $this->documentCount
            : 0.0;
    }

    public function retrieve(string $query, int $topK): array
    {
        if ($topK <= 0 || $this->documentCount === 0) {
            return [];
        }

        $queryTerms = self::tokenize($query);
        if (count($queryTerms) === 0) {
            return [];
        }
        // De-duplicate query terms — repeating "diabetes diabetes" should not
        // double-count IDF (BM25 weights the query term once per unique term).
        $uniqueTerms = array_unique($queryTerms);

        $results = [];
        foreach ($this->chunks as $doc) {
            $score = 0.0;
            foreach ($uniqueTerms as $term) {
                if (!isset($doc['tf'][$term])) {
                    continue;
                }
                $tf  = $doc['tf'][$term];
                $df  = $this->documentFrequency[$term] ?? 0;
                $idf = $this->idf($df);
                $norm = 1.0 - $this->b + $this->b * ($doc['length'] / max($this->avgDocLength, 1.0));
                $score += $idf * (($tf * ($this->k1 + 1.0)) / ($tf + $this->k1 * $norm));
            }
            if ($score <= 0.0) {
                continue;
            }
            $results[] = new RetrievalResult(
                chunkId:       $doc['id'],
                chunkText:     $doc['chunk_text'],
                sourceDoc:     $doc['source_doc'],
                pageOrSection: $doc['page_or_section'],
                score:         $score,
                bm25Score:     $score,
            );
        }

        usort($results, static fn (RetrievalResult $a, RetrievalResult $b) => $b->score <=> $a->score);

        $clamped = min($topK, count($results));
        return array_slice($results, 0, $clamped);
    }

    /**
     * Returns the indexed corpus size. Useful for diagnostics + tests.
     */
    public function corpusSize(): int
    {
        return $this->documentCount;
    }

    private function idf(int $df): float
    {
        // Robertson-Sparck-Jones with the +1 smoothing (the "BM25+ form")
        // — guarantees IDF >= 0 even for terms appearing in every document.
        return log((($this->documentCount - $df + 0.5) / ($df + 0.5)) + 1.0);
    }

    /**
     * @return list<string>
     */
    private static function tokenize(string $text): array
    {
        $lower = strtolower($text);
        // Replace any non-letter / non-digit / non-whitespace with a space so
        // hyphens, slashes, and punctuation become token boundaries while
        // letting word-internal digits ("a1c", "ldl-c") survive the strip.
        $cleaned = preg_replace('/[^a-z0-9\s]+/', ' ', $lower);
        if ($cleaned === null) {
            return [];
        }
        $tokens = preg_split('/\s+/', trim($cleaned));
        if ($tokens === false) {
            return [];
        }
        $out = [];
        foreach ($tokens as $tok) {
            if ($tok === '' || isset(self::STOP_WORDS[$tok])) {
                continue;
            }
            $out[] = $tok;
        }
        return $out;
    }
}
