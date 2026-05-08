<?php

/**
 * RoutingDecision — closed enum of supervisor routing outcomes.
 *
 * Every handoff the supervisor logs carries one of these reasons. Keeping the
 * set closed means Langfuse facets, log filters, and the eval rubric can rely
 * on a finite vocabulary; new reasons require a code change (and a coupled
 * update to the rubric) rather than appearing organically in production.
 *
 * **Why an enum, not a string constant.** D16 ("iteration cap = 3 LLM calls")
 * is a structural invariant of the supervisor. Encoding routing reasons as a
 * unit enum lets PHPStan exhaustively check the `match` expressions in the
 * supervisor: adding a new case forces every consumer to handle it. A string
 * would silently flow through.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

enum RoutingDecision: string
{
    /**
     * Extraction handoff fires because at least one document attached to the
     * patient has no matching ExtractedFacts row in the D14 cache.
     */
    case EXTRACTION_DOCS_PENDING = 'extraction.docs_pending';

    /**
     * Extraction handoff is skipped because every attached document has a
     * cached extraction (D14 hit). The supervisor still emits a span for
     * symmetry — auditability over micro-optimization.
     */
    case EXTRACTION_ALL_CACHED = 'extraction.all_cached';

    /**
     * Retrieval handoff fires because the chart contains at least one lab
     * result flagged abnormal by the lab system or the extractor.
     */
    case RETRIEVAL_ABNORMAL_VALUES = 'retrieval.abnormal_values';

    /**
     * Retrieval handoff fires because the doctor asked an explicit clinical
     * question, which by spec implies a guideline lookup.
     */
    case RETRIEVAL_DOCTOR_QUESTION = 'retrieval.doctor_question';

    /**
     * Retrieval handoff fires because the supervisor just extracted new facts
     * from a document in this turn. Semantically: "we just learned something
     * new — fetch related clinical guidelines so synthesis has evidence context
     * even when the chart has no known abnormal values and no doctor question."
     *
     * This fires whenever extraction was non-trivial (at least one ExtractedFacts
     * with factCount > 0 was produced), even on extraction-only flows such as
     * `attach_and_extract`. Together with RETRIEVAL_ABNORMAL_VALUES and
     * RETRIEVAL_DOCTOR_QUESTION it ensures the retriever always runs when there
     * is something meaningful to retrieve against.
     *
     * LLM cost: consumes one Haiku rerank call (same as RETRIEVAL_ABNORMAL_VALUES).
     */
    case RETRIEVAL_NEW_EXTRACTION = 'retrieval.new_extraction';

    /**
     * Retrieval is skipped: no abnormal values AND no doctor question AND no
     * new facts were extracted in this turn. The synthesis path proceeds with
     * chart context only. This is the cheapest path through the graph (at most
     * 2 LLM calls: synthesis only, or 1 synthesis if extraction was also cached).
     */
    case RETRIEVAL_SKIPPED = 'retrieval.skipped';

    /**
     * Retrieval is intentionally skipped for factual clarify lookups that can
     * be answered from chart data already assembled upstream.
     */
    case RETRIEVAL_NONE = 'retrieval.none';

    /**
     * Retrieval should use guideline evidence only. Patient chart facts still
     * flow through synthesis directly; patient-history dense retrieval is not
     * needed for this route.
     */
    case RETRIEVAL_GUIDELINES_ONLY = 'retrieval.guidelines_only';

    /**
     * Reserved for future routes that mine patient history without guideline
     * chunks. The v1 routing tree does not currently emit this decision.
     */
    case RETRIEVAL_PATIENT_FACTS_ONLY = 'retrieval.patient_facts_only';

    /**
     * Retrieval should use both guideline chunks and patient-history facts.
     */
    case RETRIEVAL_BOTH = 'retrieval.both';

    /**
     * The question asks for out-of-scope clinical judgment. Phase 8 turns this
     * route into a full canned-refusal short circuit; Phase 7 only records the
     * route and skips the retrieval handoff.
     */
    case REFUSE_OUT_OF_SCOPE = 'refuse.out_of_scope';

    /**
     * Synthesis handoff — always fires before the critic. The W1 CoPilotService
     * receives extracted facts and (optionally) the retrieval result and produces
     * the final BriefingResponse.
     */
    case SYNTHESIS_READY_TO_ANSWER = 'synthesis.ready_to_answer';

    /**
     * Critic handoff — always fires after synthesis. The CriticAdapter wraps
     * PostGenerationValidator (deterministic rule evaluation only — no LLM call).
     * When the critic returns passed=false the supervisor substitutes the
     * deterministic fallback text before returning the final SupervisorRunResult.
     */
    case CRITIC_RAN = 'critic.ran';

    /**
     * Returns the worker target this decision routes work to. Used to populate
     * the `target_worker` span attribute and to drive the parent→child span
     * naming convention (`w2.extractor` / `w2.retriever` / `w2.synthesis` /
     * `w2.critic`).
     */
    public function targetWorker(): string
    {
        return match ($this) {
            self::EXTRACTION_DOCS_PENDING,
            self::EXTRACTION_ALL_CACHED         => 'extractor',
            self::RETRIEVAL_ABNORMAL_VALUES,
            self::RETRIEVAL_DOCTOR_QUESTION,
            self::RETRIEVAL_NEW_EXTRACTION,
            self::RETRIEVAL_SKIPPED,
            self::RETRIEVAL_NONE,
            self::RETRIEVAL_GUIDELINES_ONLY,
            self::RETRIEVAL_PATIENT_FACTS_ONLY,
            self::RETRIEVAL_BOTH,
            self::REFUSE_OUT_OF_SCOPE           => 'retriever',
            self::SYNTHESIS_READY_TO_ANSWER     => 'synthesis',
            self::CRITIC_RAN                    => 'critic',
        };
    }

    /**
     * Returns the canonical Langfuse child-span name for this routing
     * decision. Aligns with W2_ARCHITECTURE.md §5: parent `w2.supervisor`,
     * children `w2.extractor`, `w2.retriever`, `w2.synthesis`.
     */
    public function childSpanName(): string
    {
        return 'w2.' . $this->targetWorker();
    }

    /**
     * True if this decision corresponds to an LLM-invoking step. Used by the
     * iteration-cap accounting: extractor + retriever + synthesis = 3 calls
     * max. A skipped retrieval is logged but does NOT count against the cap.
     * The critic node is deterministic (no LLM call) so CRITIC_RAN is false.
     */
    public function consumesLlmCall(): bool
    {
        return match ($this) {
            self::EXTRACTION_DOCS_PENDING,
            self::RETRIEVAL_ABNORMAL_VALUES,
            self::RETRIEVAL_DOCTOR_QUESTION,
            self::RETRIEVAL_NEW_EXTRACTION,
            self::RETRIEVAL_GUIDELINES_ONLY,
            self::RETRIEVAL_PATIENT_FACTS_ONLY,
            self::RETRIEVAL_BOTH,
            self::SYNTHESIS_READY_TO_ANSWER => true,
            self::EXTRACTION_ALL_CACHED,
            self::RETRIEVAL_SKIPPED,
            self::RETRIEVAL_NONE,
            self::REFUSE_OUT_OF_SCOPE,
            self::CRITIC_RAN                => false,
        };
    }
}
