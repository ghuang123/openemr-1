<?php

/**
 * BudgetExhaustedException — thrown when even Critical-tier slices alone exceed the budget.
 *
 * Routed by `CoPilotService` to a `VerificationStatus::CannotAnswer` outcome.
 * Clinical safety priority: a briefing that omits a known severe allergy
 * because the chart is too large is far worse than no briefing at all.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget\Exception;

use RuntimeException;

final class BudgetExhaustedException extends RuntimeException
{
    public function __construct(
        public readonly int $totalBudget,
        public readonly int $criticalConsumed,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            'Critical-tier evidence exceeds total token budget ('
                . $criticalConsumed . ' > ' . $totalBudget . ')',
            0,
            $previous,
        );
    }
}
