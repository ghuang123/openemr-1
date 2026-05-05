<?php

/**
 * SpyObservedSpan — single recorded span node from SpyObservabilityService.
 *
 * Holds the canonical fields a Langfuse / OTel span exposes (id, name,
 * parent reference, attributes) plus a mergeAttributes() helper used when
 * the supervisor calls setCurrentSpanAttributes() inside a trace callback.
 *
 * Mutable on purpose — span attribute mutation is a normal part of the
 * Langfuse / OTel lifecycle. The spans collection itself is read-only on
 * the spy facade.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

final class SpyObservedSpan
{
    /**
     * @param string                $id
     * @param string                $name
     * @param ?string               $parentName
     * @param array<string, mixed>  $attributes
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $parentName,
        public array $attributes,
    ) {}

    /**
     * @param array<string, mixed> $extra
     */
    public function mergeAttributes(array $extra): void
    {
        foreach ($extra as $k => $v) {
            $this->attributes[$k] = $v;
        }
    }
}
