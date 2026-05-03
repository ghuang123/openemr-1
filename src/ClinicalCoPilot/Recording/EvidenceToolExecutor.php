<?php

/**
 * EvidenceToolExecutor — maps LLM tool-call names to EvidenceAssembler
 * fetch methods for a specific patient.
 *
 * Used exclusively by LiveVisitQueryService. Each tool call returns a
 * JSON-encoded string of the relevant chart domain so the LLM can reason
 * over it without loading the full chart upfront.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Recording;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceAssembler;

final class EvidenceToolExecutor
{
    /** Tool names supported by this executor. */
    public const SUPPORTED_TOOLS = [
        'get_medications',
        'get_problems',
        'get_allergies',
        'get_vitals',
        'get_labs',
        'get_notes',
        'get_encounters',
        'get_immunizations',
        'get_reminders',
        'get_procedures',
        'get_social_history',
        'get_family_history',
    ];

    public function __construct(
        private readonly EvidenceAssembler $assembler,
        private readonly int $pid,
    ) {}

    /**
     * Executes a tool call and returns JSON-encoded result string.
     *
     * @param array<string, mixed> $input  Tool input (all tools currently ignore input params).
     * @throws \InvalidArgumentException for unknown tool names.
     */
    public function execute(string $toolName, array $input): string
    {
        $data = match ($toolName) {
            'get_medications'  => $this->assembler->fetchMedications($this->pid),
            'get_problems'     => $this->assembler->fetchProblems($this->pid),
            'get_allergies'    => $this->assembler->fetchAllergies($this->pid),
            'get_vitals'       => $this->assembler->fetchRecentVitals($this->pid),
            'get_labs'         => $this->assembler->fetchRecentLabs($this->pid),
            'get_notes'        => $this->assembler->fetchRecentNotes($this->pid),
            'get_encounters'   => $this->assembler->fetchRecentEncounters($this->pid),
            'get_immunizations' => $this->assembler->fetchImmunizations($this->pid),
            'get_reminders'    => $this->assembler->fetchClinicalReminders($this->pid),
            'get_procedures'   => $this->assembler->fetchProcedures($this->pid),
            'get_social_history' => $this->assembler->fetchSocialHistory($this->pid),
            'get_family_history' => $this->assembler->fetchFamilyHistory($this->pid),
            default            => throw new \InvalidArgumentException("Unknown tool: {$toolName}"),
        };

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }
}
