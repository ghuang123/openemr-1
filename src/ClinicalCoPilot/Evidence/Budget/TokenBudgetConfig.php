<?php

/**
 * TokenBudgetConfig — env-driven configuration for the token budget allocator.
 *
 * Single tenant in v1. The chart token budget is read once at construction
 * from `COPILOT_CHART_TOKEN_BUDGET` (default 8000). The effective kill switch
 * is `COPILOT_CHART_TOKEN_BUDGET=999999` — the allocator runs but the budget
 * never binds.
 *
 * The config is read in the constructor so that tests can substitute a
 * deterministic value via the constructor's optional `$override` parameter,
 * while production wires use `fromEnvironment()`.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget;

final readonly class TokenBudgetConfig
{
    public const DEFAULT_BUDGET = 8000;
    public const ENV_VAR = 'COPILOT_CHART_TOKEN_BUDGET';
    private const MIN_BUDGET = 100;
    private const MAX_BUDGET = 10_000_000;

    public int $chartTokenBudget;

    public function __construct(?int $override = null)
    {
        $this->chartTokenBudget = $override !== null
            ? self::clamp($override)
            : self::resolveFromEnv();
    }

    public static function fromEnvironment(): self
    {
        return new self();
    }

    public function chartTokenBudget(): int
    {
        return $this->chartTokenBudget;
    }

    private static function resolveFromEnv(): int
    {
        $raw = getenv(self::ENV_VAR);
        if (!is_string($raw) || trim($raw) === '') {
            return self::DEFAULT_BUDGET;
        }
        $value = filter_var(trim($raw), FILTER_VALIDATE_INT);
        if ($value === false) {
            return self::DEFAULT_BUDGET;
        }
        return self::clamp($value);
    }

    private static function clamp(int $value): int
    {
        if ($value < self::MIN_BUDGET) {
            return self::MIN_BUDGET;
        }
        if ($value > self::MAX_BUDGET) {
            return self::MAX_BUDGET;
        }
        return $value;
    }
}
