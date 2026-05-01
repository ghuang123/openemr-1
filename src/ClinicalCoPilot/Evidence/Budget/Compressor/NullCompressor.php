<?php

/**
 * NullCompressor — pass-through compressor for slices that are already short.
 *
 * Used for `reminders` (the rules engine produces a short categorical list)
 * and `encounters` (already capped at 5 rows by the assembler). If either
 * slice ever grows beyond its max share, it should be reassigned to a real
 * compressor instead of having NullCompressor silently truncate it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Evidence\Budget\Compressor;

use OpenEMR\ClinicalCoPilot\Evidence\Budget\SliceCompressor;
use OpenEMR\ClinicalCoPilot\Evidence\Budget\TokenCounter;

final class NullCompressor implements SliceCompressor
{
    public function compress(array $slice, int $targetTokens, TokenCounter $counter): array
    {
        return $slice;
    }
}
