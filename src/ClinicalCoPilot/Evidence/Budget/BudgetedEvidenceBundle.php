<?php

/**
 * BudgetedEvidenceBundle — wraps a (potentially compressed) EvidenceBundle plus its BudgetReport.
 *
 * Returned by `TokenBudgetAllocator::allocate()`. The bundle is always a
 * fresh `EvidenceBundle` instance (immutable; the allocator never mutates
 * its input). The report is metadata-only and safe to log/emit as telemetry.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;

final readonly class BudgetedEvidenceBundle
{
    public function __construct(
        public EvidenceBundle $bundle,
        public BudgetReport $report,
    ) {}
}
