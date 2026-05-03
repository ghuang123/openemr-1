<?php

/**
 * SliceTier — three-tier priority for chart-evidence slices.
 *
 * Critical slices are dropped only if even alone they exceed the budget,
 * which surfaces as `BudgetExhaustedException`. High and Normal slices
 * may be compressed or dropped under budget pressure (Normal first).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

enum SliceTier
{
    case Critical;
    case High;
    case Normal;
}
