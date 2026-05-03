<?php

/**
 * LlmRequest — immutable payload sent to the LLM synthesis layer.
 *
 * The LLM receives only the verified, minimal evidence bundle and a narrow
 * task instruction. It never receives raw session credentials, unverified
 * chart data, or broad retrieval access.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;

/** The workflow step the LLM is synthesizing for. */
enum LlmTaskKind: string
{
    /** Generate a short pre-visit briefing for the currently open chart. */
    case PreVisitBriefing = 'pre_visit_briefing';

    /** Answer one clarification question about a specific flagged chart item. */
    case ClarifyChartItem = 'clarify_chart_item';
}

final readonly class LlmRequest
{
    public function __construct(
        public LlmTaskKind $task,
        public VerifiedBundle $verifiedBundle,
        public ?string $clarifyQuestion,
        public string $promptVersion,
    ) {}
}
