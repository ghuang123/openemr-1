<?php

/**
 * SynthesisResult — output of the synthesis worker for one supervisor run.
 *
 * Holds the rendered briefing text plus the metadata the supervisor needs
 * for span tagging and the iteration-cap accounting.
 *
 * The full BriefingResponse DTO from the W1 path is wider (cache trace ids,
 * fallback flags, structured payload, etc.). The supervisor only needs the
 * essential surface; an adapter at the W1 boundary translates between the
 * full BriefingResponse and this shape.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Synthesis;

final readonly class SynthesisResult
{
    /**
     * @param string $briefingText      Rendered briefing markdown / HTML.
     *                                  Treated opaquely by the supervisor.
     * @param string $modelId           e.g. "claude-sonnet-4-6".
     * @param float  $latencyMs         End-to-end synthesis latency.
     * @param int    $inputTokens
     * @param int    $outputTokens
     * @param float  $costUsd
     * @param bool   $usedFallback      True when the W1 fallback path emitted
     *                                  a degraded response (e.g. evidence-only
     *                                  synth without LLM). Surfaced for
     *                                  span tagging.
     * @param array<string, mixed>|null $artifact Optional structured UI artifact
     *                                  for typed clarify starter chips.
     */
    public function __construct(
        public string $briefingText,
        public string $modelId,
        public float $latencyMs,
        public int $inputTokens,
        public int $outputTokens,
        public float $costUsd,
        public bool $usedFallback,
        public ?array $artifact = null,
    ) {
        if ($latencyMs < 0.0) {
            throw new \DomainException('SynthesisResult: latencyMs must be non-negative');
        }
        if ($inputTokens < 0 || $outputTokens < 0) {
            throw new \DomainException('SynthesisResult: token counts must be non-negative');
        }
        if ($costUsd < 0.0) {
            throw new \DomainException('SynthesisResult: costUsd must be non-negative');
        }
    }
}
