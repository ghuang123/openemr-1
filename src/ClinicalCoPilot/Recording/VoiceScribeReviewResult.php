<?php

/**
 * VoiceScribeReviewResult — value object returned by
 * VoiceScribeService::reviewInsight, carrying the persisted-update flag
 * plus the computed Levenshtein distance against the original insight
 * text (for the closed-loop edit-delta signal).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

final readonly class VoiceScribeReviewResult
{
    /**
     * Error code emitted when an insight's evidence_quote is not a literal
     * substring of the persisted final-transcript text. R6 finding: must
     * reject the review rather than persist a quote the patient never said.
     */
    public const ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT = 'ERR_EVIDENCE_QUOTE_NOT_IN_TRANSCRIPT';

    public function __construct(
        public bool $success,
        public ?int $editDistance,
        public string $originalText,
        /**
         * Optional machine-readable error code when {@see $success} is false.
         * Currently used for the evidence-quote substring guard; null when
         * the failure is a generic input-validation reject.
         */
        public ?string $errorCode = null,
    ) {}
}
