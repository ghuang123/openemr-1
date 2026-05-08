<?php

/**
 * RetrievalResult — a single ranked guideline chunk with citation metadata.
 *
 * Returned by both BM25 first-stage retrieval and Haiku rerank. The structure
 * is identical in both stages so callers can mix-and-match scoring without
 * changing types; the `rationale` field is empty for BM25-only results and
 * carries the Haiku reranker's per-chunk explanation when reranked.
 *
 * The `toCitation()` helper produces a 5-field citation contract entry per
 * W2_ARCHITECTURE §7 — `field_or_chunk_id` carries the chunk id and
 * `quote_or_value` carries either the rationale (when available) or a truncated
 * preview of the chunk text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval;

use OpenEMR\ClinicalCoPilot\W2\Dto\Citation;

final readonly class RetrievalResult
{
    private const QUOTE_TRUNCATION_CHARS = 240;

    public function __construct(
        public int $chunkId,
        public string $chunkText,
        public string $sourceDoc,
        public string $pageOrSection,
        public float $score,
        public string $rationale = '',
        public ?float $bm25Score = null,
        public ?float $denseScore = null,
        public ?int $fusionRank = null,
        public ?float $fusionScore = null,
    ) {
        if ($chunkId < 0) {
            throw new \DomainException('RetrievalResult: chunkId must be non-negative');
        }
        if ($chunkText === '') {
            throw new \DomainException('RetrievalResult: chunkText must be non-empty');
        }
        if ($sourceDoc === '') {
            throw new \DomainException('RetrievalResult: sourceDoc must be non-empty');
        }
        if ($pageOrSection === '') {
            throw new \DomainException('RetrievalResult: pageOrSection must be non-empty');
        }
    }

    /**
     * Returns a Citation populated from this result.
     *
     * The `quote_or_value` field prefers the Haiku rationale when present
     * (it is shorter and already-summarised), and falls back to a truncated
     * chunk-text preview. Truncation is at character boundary, suffixed
     * with an ellipsis, to keep citation payloads bounded.
     */
    public function toCitation(): Citation
    {
        $quote = $this->rationale !== ''
            ? $this->rationale
            : self::truncate($this->chunkText);

        return new Citation(
            sourceType:     Citation::SOURCE_GUIDELINE,
            sourceId:       $this->sourceDoc,
            pageOrSection:  $this->pageOrSection,
            fieldOrChunkId: 'chunk:' . $this->chunkId,
            quoteOrValue:   $quote,
        );
    }

    /**
     * @return array{
     *     chunk_id: int,
     *     chunk_text: string,
     *     source_doc: string,
     *     page_or_section: string,
     *     score: float,
     *     rationale: string,
     *     bm25_score: ?float,
     *     dense_score: ?float,
     *     fusion_rank: ?int,
     *     fusion_score: ?float,
     * }
     */
    public function toArray(): array
    {
        return [
            'chunk_id'        => $this->chunkId,
            'chunk_text'      => $this->chunkText,
            'source_doc'      => $this->sourceDoc,
            'page_or_section' => $this->pageOrSection,
            'score'           => $this->score,
            'rationale'       => $this->rationale,
            'bm25_score'      => $this->bm25Score,
            'dense_score'     => $this->denseScore,
            'fusion_rank'     => $this->fusionRank,
            'fusion_score'    => $this->fusionScore,
        ];
    }

    public function withScoreAndRationale(float $score, string $rationale): self
    {
        return new self(
            chunkId:       $this->chunkId,
            chunkText:     $this->chunkText,
            sourceDoc:     $this->sourceDoc,
            pageOrSection: $this->pageOrSection,
            score:         $score,
            rationale:     $rationale,
            bm25Score:     $this->bm25Score,
            denseScore:    $this->denseScore,
            fusionRank:    $this->fusionRank,
            fusionScore:   $this->fusionScore,
        );
    }

    public function withBm25Score(float $score): self
    {
        return new self(
            chunkId:       $this->chunkId,
            chunkText:     $this->chunkText,
            sourceDoc:     $this->sourceDoc,
            pageOrSection: $this->pageOrSection,
            score:         $this->score,
            rationale:     $this->rationale,
            bm25Score:     $score,
            denseScore:    $this->denseScore,
            fusionRank:    $this->fusionRank,
            fusionScore:   $this->fusionScore,
        );
    }

    public function withDenseScore(float $score): self
    {
        return new self(
            chunkId:       $this->chunkId,
            chunkText:     $this->chunkText,
            sourceDoc:     $this->sourceDoc,
            pageOrSection: $this->pageOrSection,
            score:         $this->score,
            rationale:     $this->rationale,
            bm25Score:     $this->bm25Score,
            denseScore:    $score,
            fusionRank:    $this->fusionRank,
            fusionScore:   $this->fusionScore,
        );
    }

    public function withFusionScore(int $rank, float $score): self
    {
        return new self(
            chunkId:       $this->chunkId,
            chunkText:     $this->chunkText,
            sourceDoc:     $this->sourceDoc,
            pageOrSection: $this->pageOrSection,
            score:         $this->score,
            rationale:     $this->rationale,
            bm25Score:     $this->bm25Score,
            denseScore:    $this->denseScore,
            fusionRank:    $rank,
            fusionScore:   $score,
        );
    }

    private static function truncate(string $text): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if (mb_strlen($clean) <= self::QUOTE_TRUNCATION_CHARS) {
            return $clean;
        }
        return mb_substr($clean, 0, self::QUOTE_TRUNCATION_CHARS - 1) . '…';
    }
}
