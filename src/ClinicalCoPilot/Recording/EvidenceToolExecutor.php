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
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;
use OpenEMR\ClinicalCoPilot\Evidence\EvidenceSourceInterface;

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

    private ?EvidenceBundle $bundle = null;

    public function __construct(
        private readonly EvidenceAssembler $assembler,
        private readonly int $pid,
        private readonly ?EvidenceSourceInterface $evidenceSource = null,
    ) {}

    /**
     * Executes a tool call and returns JSON-encoded result string.
     *
     * @param array<string, mixed> $input  Tool input (all tools currently ignore input params).
     * @throws \InvalidArgumentException for unknown tool names.
     */
    public function execute(string $toolName, array $input): string
    {
        if ($this->evidenceSource !== null) {
            $data = $this->executeFromEvidenceBundle($toolName);
            return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        }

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

    private function executeFromEvidenceBundle(string $toolName): mixed
    {
        $bundle = $this->bundle ??= $this->evidenceSource?->assembleForPatient($this->pid);
        if (!$bundle instanceof EvidenceBundle) {
            throw new \RuntimeException('Evidence source did not return an EvidenceBundle');
        }

        return match ($toolName) {
            'get_medications'    => $bundle->medications,
            'get_problems'       => $bundle->problems,
            'get_allergies'      => $bundle->allergies,
            'get_vitals'         => $bundle->vitals,
            'get_labs'           => $bundle->labs,
            'get_notes'          => $bundle->notes,
            'get_encounters'     => $bundle->encounters,
            'get_immunizations'  => $bundle->immunizations,
            'get_reminders'      => $bundle->reminders,
            'get_procedures'     => $bundle->procedures,
            'get_social_history' => $bundle->socialHistory,
            'get_family_history' => $bundle->familyHistory,
            default              => throw new \InvalidArgumentException("Unknown tool: {$toolName}"),
        };
    }
}
