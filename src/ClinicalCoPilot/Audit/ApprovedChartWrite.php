<?php

/**
 * ApprovedChartWrite — immutable value object representing a doctor-approved
 * chart-write operation ready to be audited and committed.
 *
 * Passed into ChartWriteAuditService to record proposal, approval, and write
 * events. The proposal and approval calls use the same object so that all
 * three events share the same identifiers and can be correlated by proposal_id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Audit;

/**
 * Carries all context needed for the three audit-event types:
 *   proposal  — AI produced a chart-write suggestion
 *   approval  — doctor accepted / rejected / modified the suggestion
 *   write     — the chart row was actually committed to the DB
 */
final class ApprovedChartWrite
{
    public function __construct(
        /** UUIDv4 from the ProposalSet. Stable across all three event types. */
        public readonly string $proposalId,

        /** OpenEMR patient id (pid). */
        public readonly int $pid,

        /** Reviewing physician's user_id — must be the doctor, not an AI service account. */
        public readonly int $userId,

        /** High-level chart section, e.g. 'medication', 'problem', 'allergy', 'vital'. */
        public readonly string $section,

        /** Specific field within the section, e.g. 'dosage'. Nullable for full-record events. */
        public readonly ?string $field,

        /** Original field value before the change (will be encrypted at rest). */
        public readonly ?string $beforeValue,

        /** New field value after the change (will be encrypted at rest). */
        public readonly ?string $afterValue,

        /** Doctor's decision on the proposal: 'approved', 'rejected', or 'modified'. */
        public readonly ?string $approvalAction,

        /** Langfuse trace ID for cross-service correlation. */
        public readonly ?string $traceId,

        /** Identifier for the AI agent that produced the proposal. */
        public readonly string $agentId = 'clinical_copilot',

        /** Semantic version of the agent. */
        public readonly string $agentVersion = '1.0.0',

        /** Prompt/template version used during inference. */
        public readonly ?string $promptVersion = null,

        /** audit event id of the preceding event in the chain (proposal → approval → write). */
        public readonly ?int $parentEventId = null,
    ) {
    }
}
