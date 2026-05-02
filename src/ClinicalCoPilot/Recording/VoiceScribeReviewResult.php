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
    public function __construct(
        public bool $success,
        public ?int $editDistance,
        public string $originalText,
    ) {}
}
