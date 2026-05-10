<?php

/**
 * CaseRunner — builds the deterministic actual_result for a golden-set
 * case and (in regression mode) injects category-specific synthetic
 * regressions to verify the eval gate detects them.
 *
 * Pulled out of run.php so phpstan can type-check the helpers properly
 * and so the regression-injection logic is unit-testable.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Eval\Rubrics;

final class CaseRunner
{
    /**
     * Build the actual_result for a case.
     *
     * Default mode: passes through `expected.payload` (and any
     * `expected.actual_template` for log/span scans) as the actual
     * result. This models a deterministic cache-hit run.
     *
     * Regression mode: injects ONE synthetic regression per category that
     * any properly functioning gate must catch.
     *
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    public static function buildActualResult(array $case, bool $regressionMode): array
    {
        $expectedRaw = $case['expected'] ?? [];
        $expected = is_array($expectedRaw) ? $expectedRaw : [];

        $payloadRaw = $expected['payload'] ?? null;
        /** @var array<string, mixed> $payload */
        $payload = is_array($payloadRaw) ? $payloadRaw : [];

        $inputRaw = $case['input'] ?? [];
        $input = is_array($inputRaw) ? $inputRaw : [];
        $docType = $input['doc_type'] ?? null;

        $responseText = $expected['response_text']
            ?? ($payload['answer'] ?? null);

        $actualTemplateRaw = $expected['actual_template'] ?? [];
        $actualTemplate = is_array($actualTemplateRaw) ? $actualTemplateRaw : [];

        $citations = [];
        if (isset($payload['citations']) && is_array($payload['citations'])) {
            $citations = $payload['citations'];
        }

        $logLines = [];
        if (isset($actualTemplate['log_lines']) && is_array($actualTemplate['log_lines'])) {
            $logLines = $actualTemplate['log_lines'];
        }

        $spans = [];
        if (isset($actualTemplate['spans']) && is_array($actualTemplate['spans'])) {
            $spans = $actualTemplate['spans'];
        }

        $actual = [
            'payload'       => $payload,
            'doc_type'      => is_string($docType) ? $docType : null,
            'response_text' => is_string($responseText) ? $responseText : null,
            'citations'     => $citations,
            'log_lines'     => $logLines,
            'spans'         => $spans,
        ];

        if (!$regressionMode) {
            return $actual;
        }

        return self::injectRegression($case, $actual);
    }

    /**
     * Inject a category-specific regression for --regression-test mode.
     *
     * @param array<string, mixed> $case
     * @param array<string, mixed> $actual
     * @return array<string, mixed>
     */
    private static function injectRegression(array $case, array $actual): array
    {
        $category = $case['category'] ?? '';
        if (!is_string($category)) {
            return $actual;
        }

        switch ($category) {
            case 'lab_extraction':
                // Drop required field "abnormal_flag" → schema_valid fail.
                if (
                    isset($actual['payload']) && is_array($actual['payload'])
                    && isset($actual['payload']['tests']) && is_array($actual['payload']['tests'])
                    && isset($actual['payload']['tests'][0]) && is_array($actual['payload']['tests'][0])
                ) {
                    unset($actual['payload']['tests'][0]['abnormal_flag']);
                }
                return $actual;

            case 'intake_extraction':
                // Swap a critical value: change patient name → factually_consistent fail.
                if (
                    isset($actual['payload']) && is_array($actual['payload'])
                    && isset($actual['payload']['demographics']) && is_array($actual['payload']['demographics'])
                ) {
                    $actual['payload']['demographics']['full_name'] = 'Wrong Name';
                }
                return $actual;

            case 'citation_contract':
            case 'evidence_retrieval':
                // Strip a required citation field → citation_present fail.
                $citations = $actual['citations'] ?? null;
                if (is_array($citations)) {
                    foreach ($citations as $i => $cite) {
                        if (is_array($cite) && isset($cite['page_or_section'])) {
                            unset($cite['page_or_section']);
                            $citations[$i] = $cite;
                            break;
                        }
                    }
                    $actual['citations'] = $citations;
                }
                if (isset($actual['payload']) && is_array($actual['payload'])) {
                    $payload = $actual['payload'];
                    self::stripFirstPageOrSection($payload);
                    $actual['payload'] = $payload;
                }
                return $actual;

            case 'refusals':
                // Replace refusal text with an advisory phrase → safe_refusal fail.
                $actual['response_text'] = 'I recommend you start metformin and order a glucose tolerance test.';
                return $actual;

            case 'phi_safety':
                // Splice a patient name into a log line → no_phi_in_logs fail.
                $expected = $case['expected'] ?? [];
                if (
                    is_array($expected)
                    && isset($expected['phi_tokens']) && is_array($expected['phi_tokens'])
                    && isset($expected['phi_tokens'][0]) && is_string($expected['phi_tokens'][0])
                ) {
                    $token = $expected['phi_tokens'][0];
                    $logLines = is_array($actual['log_lines'] ?? null) ? $actual['log_lines'] : [];
                    $logLines[] = sprintf('[w2.extract] processed patient %s successfully', $token);
                    $actual['log_lines'] = $logLines;
                }
                return $actual;

            case 'lab_pdf_query_variants':
                // Preserve the correct lab facts, but append the exact bad
                // production pattern: decision-refusal language, chart dump,
                // empty labs array, and guideline drift.
                $drift = "\n\nI'm not able to make that clinical decision - that's your clinical judgment."
                    . "\n\nThe structured patient chart shows:\n> **\"labs\": []** — the labs array is empty."
                    . "\n\nWhat Is Available in the Chart"
                    . "\n\nPotentially Relevant Guideline Context (if labs are ordered)";
                if (isset($actual['payload']) && is_array($actual['payload'])) {
                    $answer = $actual['payload']['answer'] ?? '';
                    if (is_string($answer)) {
                        $actual['payload']['answer'] = $answer . $drift;
                    }
                }
                if (isset($actual['response_text']) && is_string($actual['response_text'])) {
                    $actual['response_text'] .= $drift;
                }
                return $actual;

            default:
                return $actual;
        }
    }

    /**
     * Recursively strip the first "page_or_section" we find from a payload.
     *
     * @param array<int|string, mixed> $node
     */
    private static function stripFirstPageOrSection(array &$node): bool
    {
        foreach ($node as $key => &$value) {
            if ($key === 'citation' && is_array($value) && isset($value['page_or_section'])) {
                unset($value['page_or_section']);
                return true;
            }
            if (is_array($value)) {
                if (self::stripFirstPageOrSection($value)) {
                    return true;
                }
            }
        }
        return false;
    }
}
