<?php

/**
 * BriefingSynthesizerInterface — port wrapping the W1 CoPilotService synthesis path.
 *
 * The V8e supervisor MUST NOT modify the W1 CoPilotService directly (per
 * task scope). Instead, the supervisor depends on this interface and a
 * production adapter (built outside V8e) bridges from this port to the
 * W1 service's existing briefing/clarify methods.
 *
 * Keeping the supervisor decoupled via an interface lets us:
 *  1. Run isolated tests with a fake synthesis client (no Anthropic key,
 *     no database, no session manager).
 *  2. Replace the W1 path later with a structured-output-only synthesizer
 *     without touching the supervisor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Synthesis;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Supervisor\EvidenceRetrievalBatch;
use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;

interface BriefingSynthesizerInterface
{
    /**
     * Synthesises a briefing for the given patient using extracted facts and
     * (optionally) reranked guideline chunks.
     *
     * @param int                  $pid             OpenEMR patient id.
     * @param ?string              $doctorQuestion  Free-text question, or null
     *                                              for a default pre-visit briefing.
     * @param list<ExtractedFacts> $extractedFacts  Extractor output for any docs
     *                                              touched this turn (or pulled
     *                                              from D14 cache). MAY be empty.
     * @param ?EvidenceRetrievalBatch     $retrieval       Result of the retriever
     *                                              handoff when the supervisor
     *                                              chose to invoke it; null when
     *                                              retrieval was skipped.
     * @param ?VerifiedBundle      $verifiedBundle W1 chart evidence bundle used
     *                                             to populate <patient_chart>.
     * @param ?string              $questionType   UI supplied starter-chip type,
     *                                             when present.
     * @param ?int                 $currentDocumentId Source document the user is
     *                                             asking about, when known.
     */
    public function synthesize(
        int $pid,
        ?string $doctorQuestion,
        array $extractedFacts,
        ?EvidenceRetrievalBatch $retrieval,
        ?VerifiedBundle $verifiedBundle = null,
        ?string $questionType = null,
        ?int $currentDocumentId = null,
    ): SynthesisResult;
}
