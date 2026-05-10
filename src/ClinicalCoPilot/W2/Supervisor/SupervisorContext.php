<?php

/**
 * SupervisorContext — typed inputs for one CoPilotW2Supervisor::run() call.
 *
 * The supervisor enforces the W2_ARCHITECTURE.md §5 contract: the routing
 * shape (extraction → maybe-retrieval → synthesis) is determined entirely
 * by these inputs plus the chart state the supervisor inspects post-extract.
 * Holding them in a readonly DTO keeps the run() signature stable as new
 * fields are added (e.g. eval-harness flags, persona ids, demo seeds).
 *
 * **PHI discipline.** The doctor question and optional patient identity are
 * allowed to traverse this in-process DTO, but neither raw value is copied into
 * span attributes. The question is hashed before trace correlation; identity is
 * used only for the local source-vs-chart guard.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Supervisor;

use OpenEMR\ClinicalCoPilot\Verification\VerifiedBundle;

final readonly class SupervisorContext
{
    /**
     * @param int                     $pid                  OpenEMR `patient_data` row id; positive integer.
     * @param ?string                 $doctorQuestion       Free-text clinical question typed by the
     *                                                      physician. When non-null and non-empty,
     *                                                      routing considers the UI-supplied
     *                                                      questionType below.
     * @param ?string                 $questionType         UI-supplied clarify question type
     *                                                      (`lab_trend`, `top_risk`, etc.). Null
     *                                                      means unknown/free-form and routes
     *                                                      conservatively when a question exists.
     * @param ?int                    $justUploadedDocId    The `documents` row that triggered this
     *                                                      request, when it was a fresh upload; null
     *                                                      on a normal pre-visit briefing request.
     * @param list<DocumentToExtract> $unextractedDocuments Documents attached to this patient that
     *                                                      have NO matching D14 cache entry. Empty
     *                                                      list means every doc has cached facts and
     *                                                      the extractor handoff is logged but
     *                                                      becomes a no-op (RoutingDecision::EXTRACTION_ALL_CACHED).
     * @param bool                    $hasAbnormalChartLabs True if the EvidenceAssembler-fetched lab
     *                                                      results include at least one row with a
     *                                                      non-null `abnormal` flag (H/L/HH/LL etc.)
     *                                                      OR the freshly extracted lab PDF contains
     *                                                      an `abnormal_flag` per the lab_pdf schema.
     * @param ?VerifiedBundle         $verifiedBundle       W1 verified evidence bundle for this
     *                                                      patient, when available. Supplied by the
     *                                                      AJAX layer when the W1 briefing context
     *                                                      is present. Null means the critic will
     *                                                      skip validation and return a pass-through
     *                                                      verdict (logging a WARNING). Default null
     *                                                      keeps all existing callers compatible.
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     *                                                      Minimal chart identity for validating newly
     *                                                      extracted document demographics before
     *                                                      cached facts become patient evidence.
     */
    public function __construct(
        public int $pid,
        public ?string $doctorQuestion,
        public ?int $justUploadedDocId,
        public array $unextractedDocuments,
        public bool $hasAbnormalChartLabs,
        public ?string $questionType = null,
        public ?VerifiedBundle $verifiedBundle = null,
        public ?array $expectedPatient = null,
    ) {
        if ($pid <= 0) {
            throw new \DomainException('SupervisorContext: pid must be positive');
        }
        if ($justUploadedDocId !== null && $justUploadedDocId <= 0) {
            throw new \DomainException('SupervisorContext: justUploadedDocId must be positive when set');
        }
        // The PHPDoc list<DocumentToExtract> shape is enforced at static-analysis
        // time (PHPStan level 10). No runtime instanceof check is added here:
        // it would be a tautology under static typing and dead code under
        // dynamic dispatch (PHP would TypeError before reaching the loop body).
    }

    /**
     * Whether the doctor typed a clinical question for this turn. A null,
     * empty, or whitespace-only string is treated as no question — we never
     * route to retrieval just because the request DTO had an empty field.
     */
    public function hasDoctorQuestion(): bool
    {
        return $this->doctorQuestion !== null && trim($this->doctorQuestion) !== '';
    }

    /**
     * The condition that gates the retrieval handoff in W2_ARCHITECTURE.md
     * §5: abnormal values OR explicit doctor question. Centralising it here
     * keeps the supervisor's `if`/`match` shape minimal and lets the test
     * suite assert the predicate independent of the supervisor wiring.
     *
     * Note: the supervisor also triggers retrieval for newly extracted facts
     * (RoutingDecision::RETRIEVAL_NEW_EXTRACTION). That path cannot be evaluated
     * from the context alone because it depends on the extraction result, so it
     * is handled directly in CoPilotW2Supervisor::dispatch(). This predicate
     * covers the two context-only triggering conditions.
     */
    public function requiresGuidelineRetrieval(): bool
    {
        return $this->hasAbnormalChartLabs || $this->hasDoctorQuestion();
    }
}
