<?php

/**
 * SttResult — value object returned by SttServiceInterface implementations.
 *
 * Holds only the recognised text and side-channel metadata (model id,
 * latency). Audio bytes are NOT carried on this object — the contract is
 * that the implementation discards them before returning.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

final readonly class SttResult
{
    public function __construct(
        public string $text,
        public string $modelId,
        public float $latencyMs,
        public int $audioBytesIn,
    ) {}
}
