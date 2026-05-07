<?php

/**
 * Backfill extracted patient facts into per-patient Pinecone namespaces.
 *
 * Usage:
 *   php scripts/backfill_pinecone_patient_facts.php --dry-run
 *   php scripts/backfill_pinecone_patient_facts.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- CLI script intentionally defines helpers and executes.

$ignoreAuth = true;
$sessionAllowWrite = true;
$site = $_GET['site'] ?? null;
if (!is_string($site) || $site === '') {
    $envSite = getenv('COPILOT_SITE');
    $_GET['site'] = is_string($envSite) && $envSite !== '' ? $envSite : 'default';
}

require_once __DIR__ . '/../interface/globals.php';

use OpenEMR\ClinicalCoPilot\Observability\NullObservabilityService;
use OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone\PineconeClient;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

exit(w2PineconePatientFactsMain(w2PineconePatientFactsArgv()));

/**
 * @param list<string> $argv
 */
function w2PineconePatientFactsMain(array $argv): int
{
    $dryRun = in_array('--dry-run', $argv, true);
    /** @var list<array<string, mixed>> $rows */
    $rows = QueryUtils::fetchRecords(
        'SELECT id, pid, document_id, doc_type, extracted_json, extracted_at'
        . ' FROM copilot_extracted_facts'
        . ' WHERE pid > 0'
        . ' ORDER BY pid, id',
        [],
        noLog: true,
    );

    if ($rows === []) {
        fwrite(STDERR, "No extracted facts found in copilot_extracted_facts.\n");
        return 0;
    }

    /** @var array<string, list<array{id:string,text:string,metadata:array<string,mixed>}>> $factsByNamespace */
    $factsByNamespace = [];
    foreach ($rows as $row) {
        foreach (w2PineconeFactsFromExtractedRow($row) as $fact) {
            $namespace = 'pid-' . w2PineconeInt($fact['metadata']['pid'] ?? null);
            $factsByNamespace[$namespace][] = $fact;
        }
    }

    $total = array_sum(array_map('count', $factsByNamespace));
    printf(
        "%s patient-facts backfill: %d fact vector(s) across %d namespace(s)\n",
        $dryRun ? 'DRY RUN' : 'LIVE',
        $total,
        count($factsByNamespace),
    );

    if ($dryRun) {
        foreach ($factsByNamespace as $namespace => $facts) {
            foreach ($facts as $fact) {
                printf(
                    "upsert namespace=%s id=%s doc_id=%d doc_type=%s text=%s\n",
                    $namespace,
                    $fact['id'],
                    w2PineconeInt($fact['metadata']['doc_id'] ?? null),
                    w2PineconeScalar($fact['metadata']['doc_type'] ?? null),
                    w2PineconePreview($fact['text']),
                );
            }
        }
        return 0;
    }

    $client = w2PineconePatientFactsClient();
    $upserted = 0;
    foreach ($factsByNamespace as $namespace => $facts) {
        $vectors = [];
        foreach ($facts as $fact) {
            $vectors[] = [
                'id'       => $fact['id'],
                'values'   => $client->embed($fact['text'], 'passage'),
                'metadata' => $fact['metadata'],
            ];
        }
        $client->upsert($namespace, $vectors);
        $upserted += count($vectors);
    }

    printf("Upserted %d patient-fact vector(s).\n", $upserted);
    return 0;
}

/**
 * @param array<string, mixed> $row
 * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
 */
function w2PineconeFactsFromExtractedRow(array $row): array
{
    $pid = w2PineconeInt($row['pid'] ?? null);
    $rowId = w2PineconeInt($row['id'] ?? null);
    $docId = w2PineconeInt($row['document_id'] ?? null);
    $docType = w2PineconeScalar($row['doc_type'] ?? null);
    $json = w2PineconeScalar($row['extracted_json'] ?? null);
    if ($pid <= 0 || $rowId <= 0 || $docId <= 0 || $docType === '' || trim($json) === '') {
        return [];
    }

    $decoded = json_decode($json, true);
    $payload = w2PineconeAssoc($decoded);
    if ($payload === null) {
        return [];
    }

    $observedAt = w2PineconeObservedAt($payload, w2PineconeScalar($row['extracted_at'] ?? null));
    $facts = [];

    foreach (w2PineconeLabFacts($payload, $pid, $rowId, $docId, $docType, $observedAt) as $fact) {
        $facts[] = $fact;
    }
    foreach (w2PineconeIntakeFacts($payload, $pid, $rowId, $docId, $docType, $observedAt) as $fact) {
        $facts[] = $fact;
    }

    return $facts;
}

/**
 * @param array<string, mixed> $payload
 * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
 */
function w2PineconeLabFacts(
    array $payload,
    int $pid,
    int $rowId,
    int $docId,
    string $docType,
    string $observedAt,
): array {
    $tests = $payload['tests'] ?? null;
    if (!is_array($tests)) {
        return [];
    }

    $facts = [];
    foreach ($tests as $index => $test) {
        if (!is_array($test)) {
            continue;
        }
        $name = w2PineconeScalar($test['test_name'] ?? '');
        $value = w2PineconeScalar($test['value'] ?? '');
        if ($name === '' && $value === '') {
            continue;
        }
        $unit = w2PineconeScalar($test['unit'] ?? '');
        $code = w2PineconeScalar($test['loinc_code'] ?? '');
        $flag = strtoupper(w2PineconeScalar($test['abnormal_flag'] ?? ''));
        $factId = $rowId . '-test-' . ((int) $index + 1);
        $text = trim(sprintf(
            'Lab %s value %s %s observed %s reference %s abnormal_flag %s document %d',
            $name,
            $value,
            $unit,
            $observedAt,
            w2PineconeScalar($test['reference_range'] ?? ''),
            $flag,
            $docId,
        ));
        $facts[] = w2PineconeFact(
            $pid,
            $docId,
            $docType,
            $factId,
            $code,
            $value,
            $unit,
            $observedAt,
            $flag !== '',
            $text,
        );
    }

    return $facts;
}

/**
 * @param array<string, mixed> $payload
 * @return list<array{id:string,text:string,metadata:array<string,mixed>}>
 */
function w2PineconeIntakeFacts(
    array $payload,
    int $pid,
    int $rowId,
    int $docId,
    string $docType,
    string $observedAt,
): array {
    $facts = [];

    $chiefConcernBlock = $payload['chief_concern'] ?? null;
    $chiefConcern = is_array($chiefConcernBlock)
        ? w2PineconeScalar($chiefConcernBlock['text'] ?? null)
        : '';
    if ($chiefConcern !== '') {
        $factId = $rowId . '-chief-concern';
        $facts[] = w2PineconeFact(
            $pid,
            $docId,
            $docType,
            $factId,
            '',
            $chiefConcern,
            '',
            $observedAt,
            false,
            'Chief concern: ' . $chiefConcern,
        );
    }

    foreach (w2PineconeList($payload['current_medications'] ?? null) as $index => $med) {
        $name = w2PineconeScalar($med['name'] ?? '');
        if ($name === '') {
            continue;
        }
        $value = trim(
            $name . ' '
            . w2PineconeScalar($med['dose'] ?? '')
            . ' '
            . w2PineconeScalar($med['route_frequency'] ?? ''),
        );
        $factId = $rowId . '-med-' . ($index + 1);
        $facts[] = w2PineconeFact(
            $pid,
            $docId,
            $docType,
            $factId,
            w2PineconeScalar($med['rxnorm_code'] ?? ''),
            $value,
            '',
            $observedAt,
            false,
            'Medication: ' . $value,
        );
    }

    foreach (w2PineconeList($payload['allergies'] ?? null) as $index => $allergy) {
        $substance = w2PineconeScalar($allergy['substance'] ?? '');
        if ($substance === '') {
            continue;
        }
        $value = trim(
            $substance . ' '
            . w2PineconeScalar($allergy['reaction'] ?? '')
            . ' severity '
            . w2PineconeScalar($allergy['severity'] ?? ''),
        );
        $factId = $rowId . '-allergy-' . ($index + 1);
        $facts[] = w2PineconeFact(
            $pid,
            $docId,
            $docType,
            $factId,
            '',
            $value,
            '',
            $observedAt,
            true,
            'Allergy: ' . $value,
        );
    }

    foreach (w2PineconeList($payload['family_history'] ?? null) as $index => $history) {
        $condition = w2PineconeScalar($history['condition'] ?? '');
        if ($condition === '') {
            continue;
        }
        $value = trim(
            w2PineconeScalar($history['relation'] ?? '')
            . ' '
            . $condition
            . ' '
            . w2PineconeScalar($history['status'] ?? ''),
        );
        $factId = $rowId . '-family-history-' . ($index + 1);
        $facts[] = w2PineconeFact(
            $pid,
            $docId,
            $docType,
            $factId,
            '',
            $value,
            '',
            $observedAt,
            false,
            'Family history: ' . $value,
        );
    }

    return $facts;
}

/**
 * @return array{id:string,text:string,metadata:array<string,mixed>}
 */
function w2PineconeFact(
    int $pid,
    int $docId,
    string $docType,
    string $factId,
    string $code,
    string $value,
    string $unit,
    string $observedAt,
    bool $abnormal,
    string $text,
): array {
    return [
        'id'       => 'pf-' . $pid . '-' . $factId,
        'text'     => $text,
        'metadata' => [
            'pid'         => $pid,
            'doc_id'      => $docId,
            'doc_type'    => $docType,
            'fact_id'     => $factId,
            'code'        => $code,
            'value'       => $value,
            'unit'        => $unit,
            'observed_at' => $observedAt,
            'abnormal'    => $abnormal,
            'text'        => $text,
        ],
    ];
}

/**
 * @param array<string, mixed> $payload
 */
function w2PineconeObservedAt(array $payload, string $fallback): string
{
    $specimen = $payload['specimen'] ?? null;
    if (is_array($specimen) && is_string($specimen['collected_date'] ?? null)) {
        return $specimen['collected_date'];
    }
    $metadata = $payload['extraction_metadata'] ?? null;
    if (is_array($metadata) && is_string($metadata['extracted_at'] ?? null)) {
        return $metadata['extracted_at'];
    }
    return $fallback;
}

/**
 * @return list<array<string, mixed>>
 */
function w2PineconeList(mixed $value): array
{
    if (!is_array($value)) {
        return [];
    }
    $rows = [];
    foreach ($value as $row) {
        if (!is_array($row)) {
            continue;
        }
        $typed = [];
        foreach ($row as $key => $item) {
            $typed[(string) $key] = $item;
        }
        $rows[] = $typed;
    }
    return $rows;
}

function w2PineconeScalar(mixed $value): string
{
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_scalar($value)) {
        return trim((string) $value);
    }
    return '';
}

function w2PineconePreview(string $text): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    if (strlen($clean) <= 120) {
        return $clean;
    }
    return substr($clean, 0, 117) . '...';
}

/**
 * @return list<string>
 */
function w2PineconePatientFactsArgv(): array
{
    $raw = $_SERVER['argv'] ?? [];
    if (!is_array($raw)) {
        return [];
    }

    $args = [];
    foreach ($raw as $arg) {
        if (is_scalar($arg)) {
            $args[] = (string) $arg;
        }
    }
    return $args;
}

function w2PineconeInt(mixed $value): int
{
    return is_numeric($value) ? (int) $value : 0;
}

/**
 * @return array<string, mixed>|null
 */
function w2PineconeAssoc(mixed $value): ?array
{
    if (!is_array($value)) {
        return null;
    }

    $out = [];
    foreach ($value as $key => $item) {
        $out[(string) $key] = $item;
    }
    return $out;
}

function w2PineconePatientFactsClient(): PineconeClient
{
    $apiKey = (string) getenv('PINECONE_API_KEY');
    $indexHost = (string) getenv('PINECONE_INDEX_HOST');
    if ($apiKey === '' || $indexHost === '') {
        throw new \RuntimeException('PINECONE_API_KEY and PINECONE_INDEX_HOST must be set');
    }

    return new PineconeClient(
        apiKey:        $apiKey,
        indexHost:     $indexHost,
        logger:        new NullLogger(),
        clock:         new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        },
        observability: new NullObservabilityService(),
    );
}
