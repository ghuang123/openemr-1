<?php

/**
 * ObservabilityScoreEmitterAdapter — bridges ObservabilityServiceInterface's
 * emitTraceScore() (name-first, traceId-optional) to the
 * LangfuseScoreEmitterInterface contract (traceId-first, name-second) that
 * DoctorEditService and friends consume.
 *
 * Keeping the adapter avoids a second env-reading bootstrap path and lets the
 * caller share the Null/Real observability decision made by
 * LangfuseObservabilityFactory::createFromEnvironment().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Observability;

final class ObservabilityScoreEmitterAdapter implements LangfuseScoreEmitterInterface
{
    public function __construct(
        private readonly ObservabilityServiceInterface $observability,
    ) {
    }

    #[\Override]
    public function emitTraceScore(
        string $traceId,
        string $name,
        float|int|string $value,
        string $dataType,
        ?string $comment = null,
        ?string $discriminator = null,
    ): void {
        $this->observability->emitTraceScore(
            name: $name,
            value: $value,
            dataType: $dataType,
            comment: $comment,
            traceId: $traceId,
            discriminator: $discriminator,
        );
    }
}
