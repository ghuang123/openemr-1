<?php

/**
 * LangfuseScoreEmitterInterface — emits native Langfuse scores.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

interface LangfuseScoreEmitterInterface
{
    /**
     * @param float|int|string $value
     * @param ?string $discriminator Optional per-instance suffix used to disambiguate
     *                               multiple scores of the same name on the same trace
     *                               (e.g. one score per action index). Pair (traceId,
     *                               name, discriminator) determines the idempotency id.
     */
    public function emitTraceScore(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $discriminator = null,
    ): void;
}
