<?php

/**
 * Backfill W2 guideline chunks into the shared Pinecone `guidelines` namespace.
 *
 * Usage:
 *   php scripts/backfill_pinecone_guidelines.php --dry-run
 *   php scripts/backfill_pinecone_guidelines.php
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

const W2_PINECONE_GUIDELINES_NAMESPACE = 'guidelines';

exit(w2PineconeGuidelinesMain(w2PineconeGuidelinesArgv()));

/**
 * @param list<string> $argv
 */
function w2PineconeGuidelinesMain(array $argv): int
{
    $dryRun = in_array('--dry-run', $argv, true);
    /** @var list<array<string, mixed>> $rows */
    $rows = QueryUtils::fetchRecords(
        'SELECT id, chunk_text, source_doc, page_or_section'
        . ' FROM copilot_guideline_chunks'
        . ' ORDER BY id',
        [],
        noLog: true,
    );

    if ($rows === []) {
        fwrite(STDERR, "No guideline chunks found in copilot_guideline_chunks.\n");
        return 0;
    }

    printf(
        "%s guideline backfill: %d chunk(s) -> namespace=%s\n",
        $dryRun ? 'DRY RUN' : 'LIVE',
        count($rows),
        W2_PINECONE_GUIDELINES_NAMESPACE,
    );

    if ($dryRun) {
        foreach ($rows as $row) {
            $id = w2PineconeGuidelinesInt($row['id'] ?? null);
            printf(
                "upsert id=gl-%d source_doc=%s page_or_section=%s chars=%d\n",
                $id,
                w2PineconeSafeText($row['source_doc'] ?? ''),
                w2PineconeSafeText($row['page_or_section'] ?? ''),
                strlen(w2PineconeGuidelinesString($row['chunk_text'] ?? null)),
            );
        }
        return 0;
    }

    $client = w2PineconeGuidelinesClient();
    $vectors = [];
    foreach ($rows as $row) {
        $id = w2PineconeGuidelinesInt($row['id'] ?? null);
        $text = w2PineconeGuidelinesString($row['chunk_text'] ?? null);
        if ($id <= 0 || trim($text) === '') {
            continue;
        }
        $vectors[] = [
            'id'       => 'gl-' . $id,
            'values'   => $client->embed($text, 'passage'),
            'metadata' => [
                'chunk_text'      => $text,
                'source_doc'      => w2PineconeGuidelinesString($row['source_doc'] ?? null),
                'page_or_section' => w2PineconeGuidelinesString($row['page_or_section'] ?? null),
            ],
        ];
    }

    if ($vectors !== []) {
        $client->upsert(W2_PINECONE_GUIDELINES_NAMESPACE, $vectors);
    }

    printf("Upserted %d guideline vector(s).\n", count($vectors));
    return 0;
}

function w2PineconeGuidelinesClient(): PineconeClient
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

function w2PineconeSafeText(mixed $value): string
{
    $text = w2PineconeGuidelinesString($value);
    return $text === '' ? '(empty)' : $text;
}

/**
 * @return list<string>
 */
function w2PineconeGuidelinesArgv(): array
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

function w2PineconeGuidelinesString(mixed $value): string
{
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (!is_scalar($value)) {
        return '';
    }
    return trim((string) $value);
}

function w2PineconeGuidelinesInt(mixed $value): int
{
    return is_numeric($value) ? (int) $value : 0;
}
