<?php

/**
 * StarterChipArtifactPresenter - short captions for structured starter-chip artifacts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Synthesis;

final class StarterChipArtifactPresenter
{
    /**
     * @param array<string, mixed>|null $artifact
     */
    public static function answerForArtifact(?array $artifact): ?string
    {
        if ($artifact === null) {
            return null;
        }

        return match ((string) ($artifact['type'] ?? '')) {
            'meds_adherence' => 'Medication and adherence signals from the chart are shown below.',
            'lab_trend' => 'Lab trend signals from the chart are shown below.',
            'latest_labs' => 'Latest available lab/source rows from the chart are shown below.',
            'top_risk' => 'Top unresolved chart signals found in the record are shown below.',
            default => 'Chart signals found in the record are shown below.',
        };
    }
}
