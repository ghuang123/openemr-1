<?php

/**
 * PatientIdentityGuard — prevents uploaded/extracted sources from being used
 * as evidence for the wrong chart.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Safety;

use OpenEMR\ClinicalCoPilot\W2\Dto\ExtractedFacts;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentIdentityMismatchException;
use Psr\Log\LoggerInterface;

final class PatientIdentityGuard
{
    /**
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     */
    public static function assertExtractedFactsMatch(
        ExtractedFacts $facts,
        ?array $expectedPatient,
        LoggerInterface $logger,
        string $context,
    ): void {
        $evaluation = self::evaluate($facts, $expectedPatient);
        if (!$evaluation['checked'] || ($evaluation['name_matches'] && $evaluation['dob_matches'])) {
            return;
        }

        $logger->warning('W2: document identity mismatch', [
            'expected_name_hash' => self::safeHash($evaluation['expected_name']),
            'document_name_hash' => self::safeHash($evaluation['document_name']),
            'dob_match'          => $evaluation['dob_matches'],
            'doc_type'           => $facts->docType,
            'document_id'        => $facts->documentId,
            'context'            => $context,
        ]);

        throw new PatientDocumentIdentityMismatchException(
            'This PDF appears to belong to a different patient. Upload stopped before using it as evidence.'
        );
    }

    /**
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     */
    public static function extractedFactsMatch(ExtractedFacts $facts, ?array $expectedPatient): bool
    {
        $evaluation = self::evaluate($facts, $expectedPatient);
        return !$evaluation['checked'] || ($evaluation['name_matches'] && $evaluation['dob_matches']);
    }

    /**
     * @param array{fname?: string, lname?: string, DOB?: string}|null $expectedPatient
     * @return array{
     *     checked: bool,
     *     name_matches: bool,
     *     dob_matches: bool,
     *     expected_name: string,
     *     document_name: string,
     * }
     */
    private static function evaluate(ExtractedFacts $facts, ?array $expectedPatient): array
    {
        if ($expectedPatient === null) {
            return self::unchecked();
        }

        $expectedFirst = self::normalizedName(self::scalarString($expectedPatient['fname'] ?? null));
        $expectedLast = self::normalizedName(self::scalarString($expectedPatient['lname'] ?? null));
        $expectedDob = substr(self::scalarString($expectedPatient['DOB'] ?? null), 0, 10);
        if ($expectedFirst === '' || $expectedLast === '' || $expectedDob === '') {
            return self::unchecked();
        }

        $patient = $facts->patient() ?? [];
        $documentName = self::normalizedName(self::scalarString($patient['full_name'] ?? null));
        $documentDob = substr(self::scalarString($patient['dob'] ?? null), 0, 10);

        return [
            'checked'       => true,
            'name_matches'  => $documentName !== ''
                && str_contains(' ' . $documentName . ' ', ' ' . $expectedFirst . ' ')
                && str_contains(' ' . $documentName . ' ', ' ' . $expectedLast . ' '),
            'dob_matches'   => $documentDob !== '' && $documentDob === $expectedDob,
            'expected_name' => trim($expectedFirst . ' ' . $expectedLast),
            'document_name' => $documentName,
        ];
    }

    /**
     * @return array{
     *     checked: false,
     *     name_matches: true,
     *     dob_matches: true,
     *     expected_name: string,
     *     document_name: string,
     * }
     */
    private static function unchecked(): array
    {
        return [
            'checked'       => false,
            'name_matches'  => true,
            'dob_matches'   => true,
            'expected_name' => '',
            'document_name' => '',
        ];
    }

    private static function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function normalizedName(string $value): string
    {
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    private static function safeHash(string $value): string
    {
        return substr(hash('sha256', $value), 0, 12);
    }
}
