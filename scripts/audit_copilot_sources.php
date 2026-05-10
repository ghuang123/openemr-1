<?php

/**
 * Read-only Clinical Co-Pilot source ownership audit.
 *
 * Usage:
 *   php scripts/audit_copilot_sources.php --limit=10
 *   php scripts/audit_copilot_sources.php --pid=34 --format=json
 *
 * Exit codes:
 *   0  no unblocked ownership errors found
 *   1  one or more ownership errors found
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- CLI audit script intentionally defines helpers and executes.

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$ignoreAuth = true;
if (empty($_GET['site'])) {
    $_GET['site'] = getenv('COPILOT_SITE') ?: 'default';
}

require_once __DIR__ . '/../interface/globals.php';

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use OpenEMR\ClinicalCoPilot\W2\Cache\ExtractionCache;
use OpenEMR\ClinicalCoPilot\W2\Http\PatientDocumentLocator;
use OpenEMR\ClinicalCoPilot\W2\Http\SourceListService;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\NullLogger;

exit(copilotSourceAuditMain($argv ?? []));

/**
 * @param list<string> $argv
 */
function copilotSourceAuditMain(array $argv): int
{
    $opts = copilotSourceAuditArgs($argv);
    $rows = copilotSourceAuditRows($opts['limit'], $opts['pid']);
    $sourceRowsByPid = [];
    $audits = [];
    $errors = 0;
    $warnings = 0;

    foreach ($rows as $row) {
        $pid = copilotSourceAuditInt($row['pid'] ?? null);
        $docId = copilotSourceAuditInt($row['document_id'] ?? null);
        if ($pid <= 0 || $docId <= 0) {
            continue;
        }
        if (!isset($sourceRowsByPid[$pid])) {
            $sourceRowsByPid[$pid] = copilotSourceAuditSourceRows($pid, $row);
        }
        $sourceRow = $sourceRowsByPid[$pid][$docId] ?? [];
        $audit = copilotSourceAuditDocument($row, $sourceRow);
        if ($audit['severity'] === 'error') {
            $errors++;
        } elseif ($audit['severity'] === 'warning') {
            $warnings++;
        }
        $audits[] = $audit;
    }

    $summary = [
        'checked' => count($audits),
        'errors' => $errors,
        'warnings' => $warnings,
        'limit' => $opts['limit'],
        'pid' => $opts['pid'],
    ];

    if ($opts['format'] === 'json') {
        echo json_encode(['summary' => $summary, 'documents' => $audits], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        copilotSourceAuditPrintText($summary, $audits);
    }

    return $errors > 0 ? 1 : 0;
}

/**
 * @param list<string> $argv
 * @return array{format:string, limit:int, pid:int}
 */
function copilotSourceAuditArgs(array $argv): array
{
    $format = 'text';
    $limit = 10;
    $pid = 0;

    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--format=')) {
            $format = substr($arg, strlen('--format='));
        } elseif (str_starts_with($arg, '--limit=')) {
            $limit = max(1, min(500, (int) substr($arg, strlen('--limit='))));
        } elseif (str_starts_with($arg, '--pid=')) {
            $pid = max(0, (int) substr($arg, strlen('--pid=')));
        }
    }

    if (!in_array($format, ['text', 'json'], true)) {
        $format = 'text';
    }

    return ['format' => $format, 'limit' => $limit, 'pid' => $pid];
}

/**
 * @return list<array<string, mixed>>
 */
function copilotSourceAuditRows(int $limit, int $pid): array
{
    $where = [
        '(d.deleted IS NULL OR d.deleted = 0)',
        '('
            . "LOWER(COALESCE(d.mimetype, '')) IN ('application/pdf', 'image/jpeg', 'image/png')"
            . " OR LOWER(COALESCE(d.name, '')) REGEXP '\\\\.(pdf|png|jpe?g)$'"
        . ')',
    ];
    $params = [];
    if ($pid > 0) {
        $where[] = 'd.foreign_id = ?';
        $params[] = $pid;
    }

    /** @var list<array<string, mixed>> $rows */
    $rows = QueryUtils::fetchRecords(
        'SELECT'
        . ' d.id AS document_id, d.foreign_id AS pid, d.name AS filename,'
        . ' d.mimetype, d.date AS uploaded_at,'
        . ' p.fname, p.lname, p.DOB, p.pubpid,'
        . ' f.id AS extraction_id, f.pid AS extraction_pid,'
        . ' f.document_id AS extraction_document_id, f.doc_type,'
        . ' f.fact_count, f.extracted_at, f.extracted_json'
        . ' FROM documents d'
        . ' LEFT JOIN patient_data p ON p.pid = d.foreign_id'
        . ' LEFT JOIN copilot_extracted_facts f ON f.document_id = d.id'
        . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY d.date DESC, d.id DESC, f.extracted_at DESC'
        . ' LIMIT ' . $limit,
        $params,
        noLog: true,
    );

    return $rows;
}

/**
 * @param array<string, mixed> $patientRow
 * @return array<int, array<string, mixed>>
 */
function copilotSourceAuditSourceRows(int $pid, array $patientRow): array
{
    $service = new SourceListService(
        new PatientDocumentLocator(),
        new ExtractionCache(new NullLogger()),
        new NullLogger(),
    );
    $result = $service->build($pid, [
        'fname' => copilotSourceAuditString($patientRow['fname'] ?? null),
        'lname' => copilotSourceAuditString($patientRow['lname'] ?? null),
        'DOB' => copilotSourceAuditString($patientRow['DOB'] ?? null),
    ]);

    $map = [];
    foreach (($result['sources'] ?? []) as $source) {
        if (!is_array($source)) {
            continue;
        }
        $docId = copilotSourceAuditInt($source['document_id'] ?? null);
        if ($docId > 0) {
            $map[$docId] = $source;
        }
    }
    return $map;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $sourceRow
 * @return array<string, mixed>
 */
function copilotSourceAuditDocument(array $row, array $sourceRow): array
{
    $docId = copilotSourceAuditInt($row['document_id'] ?? null);
    $pid = copilotSourceAuditInt($row['pid'] ?? null);
    $expected = [
        'name' => trim(copilotSourceAuditString($row['fname'] ?? null) . ' ' . copilotSourceAuditString($row['lname'] ?? null)),
        'dob' => copilotSourceAuditString($row['DOB'] ?? null),
    ];
    $payload = copilotSourceAuditJson($row['extracted_json'] ?? null);
    $observed = copilotSourceAuditPatientBlock($payload, copilotSourceAuditString($row['doc_type'] ?? null));
    $status = copilotSourceAuditString($sourceRow['status'] ?? null);
    $available = (bool) ($sourceRow['available'] ?? false);
    $issues = [];
    $severity = 'ok';

    if (copilotSourceAuditInt($row['extraction_pid'] ?? null) > 0 && copilotSourceAuditInt($row['extraction_pid'] ?? null) !== $pid) {
        $issues[] = 'cache_pid_mismatch';
        $severity = 'error';
    }
    if (
        copilotSourceAuditInt($row['extraction_document_id'] ?? null) > 0
        && copilotSourceAuditInt($row['extraction_document_id'] ?? null) !== $docId
    ) {
        $issues[] = 'cache_document_id_mismatch';
        $severity = 'error';
    }

    $identity = copilotSourceAuditIdentityStatus($expected, $observed);
    if ($identity === 'mismatch') {
        if ($status === 'patient_mismatch' && $available === false) {
            $issues[] = 'wrong_patient_blocked';
            if ($severity !== 'error') {
                $severity = 'warning';
            }
        } else {
            $issues[] = 'wrong_patient_not_blocked';
            $severity = 'error';
        }
    }

    if ($status === 'new' && $available === false) {
        $issues[] = 'source_file_unavailable';
        if ($severity !== 'error') {
            $severity = 'warning';
        }
    }

    $citationIssues = copilotSourceAuditCitationIssues($sourceRow, $docId);
    if ($citationIssues !== []) {
        $issues = array_merge($issues, $citationIssues);
        $severity = 'error';
    }

    return [
        'severity' => $severity,
        'document_id' => $docId,
        'pid' => $pid,
        'patient' => $expected,
        'filename' => copilotSourceAuditString($row['filename'] ?? null),
        'mimetype' => copilotSourceAuditString($row['mimetype'] ?? null),
        'source_status' => $status !== '' ? $status : 'not_listed',
        'available' => $available,
        'extraction_id' => copilotSourceAuditInt($row['extraction_id'] ?? null),
        'extracted_patient' => $observed,
        'identity_status' => $identity,
        'issues' => $issues,
    ];
}

/**
 * @param array<string, mixed> $sourceRow
 * @return list<string>
 */
function copilotSourceAuditCitationIssues(array $sourceRow, int $docId): array
{
    $facts = is_array($sourceRow['facts'] ?? null) ? $sourceRow['facts'] : [];
    $issues = [];
    foreach ($facts as $index => $fact) {
        if (!is_array($fact)) {
            continue;
        }
        $citation = is_array($fact['citation'] ?? null) ? $fact['citation'] : [];
        $documentId = copilotSourceAuditInt($citation['document_id'] ?? null);
        if ($documentId <= 0) {
            $issues[] = 'fact_' . $index . '_citation_document_id_missing';
        } elseif ($documentId !== $docId) {
            $issues[] = 'fact_' . $index . '_citation_document_id_mismatch';
        }
    }
    return $issues;
}

/**
 * @param array{name:string,dob:string} $expected
 * @param array{name:string,dob:string} $observed
 */
function copilotSourceAuditIdentityStatus(array $expected, array $observed): string
{
    if ($observed['name'] === '' && $observed['dob'] === '') {
        return 'unknown';
    }
    $expectedName = strtolower($expected['name']);
    $observedName = strtolower($observed['name']);
    $nameMatches = $observedName === ''
        || str_contains($observedName, strtolower(copilotSourceAuditLastToken($expectedName)))
        || str_contains($expectedName, strtolower(copilotSourceAuditLastToken($observedName)));
    $dobMatches = $observed['dob'] === '' || $expected['dob'] === '' || $observed['dob'] === $expected['dob'];
    return $nameMatches && $dobMatches ? 'match' : 'mismatch';
}

function copilotSourceAuditLastToken(string $value): string
{
    $parts = preg_split('/\s+/', trim($value)) ?: [];
    $last = end($parts);
    return is_string($last) ? $last : '';
}

/**
 * @param array<string, mixed> $payload
 * @return array{name:string,dob:string}
 */
function copilotSourceAuditPatientBlock(array $payload, string $docType): array
{
    $key = $docType === 'intake_form' ? 'demographics' : 'patient';
    $block = is_array($payload[$key] ?? null) ? $payload[$key] : [];
    return [
        'name' => copilotSourceAuditString($block['full_name'] ?? ($block['name'] ?? null)),
        'dob' => copilotSourceAuditString($block['dob'] ?? ($block['DOB'] ?? null)),
    ];
}

/**
 * @return array<string, mixed>
 */
function copilotSourceAuditJson(mixed $json): array
{
    if (!is_string($json) || trim($json) === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

function copilotSourceAuditInt(mixed $value): int
{
    return is_numeric($value) ? (int) $value : 0;
}

function copilotSourceAuditString(mixed $value): string
{
    return is_scalar($value) ? trim((string) $value) : '';
}

/**
 * @param array<string, mixed> $summary
 * @param list<array<string, mixed>> $audits
 */
function copilotSourceAuditPrintText(array $summary, array $audits): void
{
    printf(
        "Clinical Co-Pilot source audit: checked=%d errors=%d warnings=%d\n",
        (int) $summary['checked'],
        (int) $summary['errors'],
        (int) $summary['warnings'],
    );
    foreach ($audits as $audit) {
        printf(
            "[%s] pid=%d doc=%d status=%s available=%s identity=%s file=%s issues=%s\n",
            strtoupper((string) $audit['severity']),
            (int) $audit['pid'],
            (int) $audit['document_id'],
            (string) $audit['source_status'],
            $audit['available'] ? 'yes' : 'no',
            (string) $audit['identity_status'],
            (string) $audit['filename'],
            implode(',', $audit['issues'] ?? []) ?: '-',
        );
    }
}
