<?php

/**
 * NullLangfuseScoreEmitter — no-op score emitter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

final class NullLangfuseScoreEmitter implements LangfuseScoreEmitterInterface
{
    #[\Override]
    public function emitTraceScore(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $discriminator = null,
    ): void {
    }
}
