<?php

/**
 * VerifiedBundle — evidence bundle annotated by the verification layer.
 *
 * This is the payload the LLM synthesis layer receives. It carries the original
 * evidence plus all flags raised by the deterministic verification rules.
 * The LLM may synthesize from the evidence but must not override flag decisions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    AgentForge Clinical Co-Pilot
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Verification;

use OpenEMR\ClinicalCoPilot\Evidence\EvidenceBundle;

final readonly class VerifiedBundle
{
    /**
     * @param EvidenceBundle     $evidence Original assembled evidence.
     * @param VerificationStatus $status   Overall confidence level.
     * @param list<ClaimFlag>    $flags    All flags raised by verification rules.
     * @param string             $promptVersion Semver string identifying the prompt
     *                                          registry version that produced this bundle.
     */
    public function __construct(
        public EvidenceBundle $evidence,
        public VerificationStatus $status,
        public array $flags,
        public string $promptVersion,
    ) {}

    /**
     * Returns all flags of the given kind, regardless of domain.
     *
     * @return list<ClaimFlag>
     */
    public function flagsOfKind(ClaimFlagKind $kind): array
    {
        return array_values(
            array_filter($this->flags, static fn (ClaimFlag $f): bool => $f->kind === $kind)
        );
    }

    /**
     * Returns all flags in the given domain.
     *
     * @return list<ClaimFlag>
     */
    public function flagsInDomain(ClaimFlagDomain $domain): array
    {
        return array_values(
            array_filter($this->flags, static fn (ClaimFlag $f): bool => $f->domain === $domain)
        );
    }

    /**
     * Returns suggested patient questions with their chart-derived reason and tier.
     * Sorted critical → urgent → standard.
     *
     * @return list<array{text: string, reason: string, tier: 'critical'|'urgent'|'standard'}>
     */
    public function suggestedPatientQuestions(): array
    {
        $tierRank = ['critical' => 0, 'urgent' => 1, 'standard' => 2];
        $items = [];
        foreach ($this->flags as $i => $flag) {
            if ($flag->suggestedPatientQuestion === null) {
                continue;
            }
            $tier = $flag->kind->tier();
            $items[] = [$tierRank[$tier], $i, [
                'text'   => $flag->suggestedPatientQuestion,
                'reason' => $flag->reason,
                'tier'   => $tier,
            ]];
        }
        usort($items, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        return array_map(static fn(array $row): array => $row[2], $items);
    }

    /**
     * Returns suggested patient questions paired with their urgency tier,
     * sorted critical → urgent → standard so the doctor's eye lands on the
     * highest-severity question first during a 5-second skim.
     *
     * Tier is sourced from the flag kind via {@see ClaimFlagKind::tier()};
     * the BriefingResponse DTO currently flattens to list<string> for backward
     * compatibility, so this accessor is also the authoritative source for the
     * panel UI tier classification when the DTO grows a structured field.
     *
     * @return list<array{question: string, tier: 'critical'|'urgent'|'standard'}>
     */
    public function suggestedPatientQuestionsByTier(): array
    {
        $tierRank = ['critical' => 0, 'urgent' => 1, 'standard' => 2];

        $items = [];
        foreach ($this->flags as $flag) {
            if ($flag->suggestedPatientQuestion === null) {
                continue;
            }
            $items[] = [
                'question' => $flag->suggestedPatientQuestion,
                'tier'     => $flag->kind->tier(),
            ];
        }

        // Stable sort: equal-tier items keep insertion order so rule output is
        // deterministic across runs (PHP's usort is not stable, so use a key
        // tuple of (tier-rank, original-index)).
        $indexed = [];
        foreach ($items as $i => $item) {
            $indexed[] = [$tierRank[$item['tier']], $i, $item];
        }
        usort($indexed, static function (array $a, array $b): int {
            return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
        });

        return array_map(
            static fn (array $row): array => $row[2],
            $indexed,
        );
    }
}
