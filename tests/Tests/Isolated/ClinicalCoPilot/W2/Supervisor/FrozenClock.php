<?php

/**
 * FrozenClock — PSR-20 ClockInterface impl returning monotonically
 * increasing timestamps from a fixed base. Lets the supervisor tests
 * make latency-related assertions deterministic.
 *
 * Each call to now() advances by `tickMs` so the supervisor's
 * `nowMs()` calls produce predictable, strictly-increasing values
 * (start_ms, end_ms) per handoff.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2\Supervisor;

use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    private \DateTimeImmutable $current;

    public function __construct(
        string $baseIso = '2026-05-04T18:00:00.000000+00:00',
        private readonly int $tickMicros = 1000,
    ) {
        $this->current = new \DateTimeImmutable($baseIso);
    }

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        $stamp = $this->current;
        $this->current = $this->current->modify('+' . $this->tickMicros . ' microseconds');
        return $stamp;
    }
}
