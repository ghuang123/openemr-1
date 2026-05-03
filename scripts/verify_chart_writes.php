<?php

/**
 * Chart DB Write Verification Script
 *
 * Confirms that PostVisitChartWriter correctly commits proposals to the
 * OpenEMR database. Creates one synthetic proposal per supported category,
 * calls commitProposalSet() directly (no HTTP), then queries the target
 * tables to verify the rows landed.
 *
 * Run inside Docker:
 *   docker compose exec openemr php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php
 *
 * Run on Railway:
 *   railway run php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php
 *
 * Exit codes:
 *   0  all assertions passed
 *   1  one or more assertions failed
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Bootstrap — mirror the pattern used by scripts/export_clinical_briefs.php
// ---------------------------------------------------------------------------

if (empty($_GET['site'])) {
    $_GET['site'] = getenv('COPILOT_SITE') ?: 'default';
}

require_once __DIR__ . '/../interface/globals.php';

use OpenEMR\ClinicalCoPilot\PostVisit\PostVisitChartWriter;
use OpenEMR\Common\Database\QueryUtils;

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

/** Patient ID to write test rows against. Must exist in the DB (Synthea demo). */
const VERIFY_PID = 2;

/** User ID for the "approving" clinician. Must exist in the DB (admin). */
const VERIFY_USER_ID = 1;

/** Prefix on all synthetic titles — used for targeted cleanup queries. */
const VERIFY_TITLE_PREFIX = 'CopilotVerifyTest_';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Generate a random UUIDv4.
 */
function generateUuidV4(): string
{
    return sprintf(
        '%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff),
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff)
    );
}

/**
 * Print a PASS or FAIL line to STDOUT and accumulate the result.
 */
function assertPass(bool $condition, string $label, string &$summary): void
{
    if ($condition) {
        echo "[PASS] {$label}\n";
    } else {
        echo "[FAIL] {$label}\n";
        $summary .= "  - {$label}\n";
    }
}

// ---------------------------------------------------------------------------
// Build synthetic proposal set
// ---------------------------------------------------------------------------

$pid    = VERIFY_PID;
$userId = VERIFY_USER_ID;
$today  = date('Y-m-d');

$problemUuid  = generateUuidV4();
$allergyUuid  = generateUuidV4();
$medicationUuid = generateUuidV4();

$proposalSet = [
    'schema_version' => '1.0.0',
    'patient_pid'    => $pid,
    'proposals'      => [
        // ── Problem (lists table, type=medical_problem) ──────────────────────
        [
            'proposal_id'    => $problemUuid,
            'category'       => 'problem',
            'operation'      => 'add',
            'evidence_quote' => 'Patient reports persistent headache for 2 weeks.',
            'rationale'      => 'Chronic headache documented in transcript.',
            'fields'         => [
                'title'    => VERIFY_TITLE_PREFIX . 'Problem',
                'begdate'  => $today,
                'enddate'  => '',
                'comments' => 'Inserted by verify_chart_writes.php — safe to delete.',
            ],
        ],

        // ── Allergy (lists table, type=allergy) ──────────────────────────────
        [
            'proposal_id'    => $allergyUuid,
            'category'       => 'allergy',
            'operation'      => 'add',
            'evidence_quote' => 'Patient reports rash after taking penicillin.',
            'rationale'      => 'Penicillin allergy documented in transcript.',
            'fields'         => [
                'title'    => VERIFY_TITLE_PREFIX . 'Allergy',
                'begdate'  => $today,
                'reaction' => 'Rash',
                'comments' => 'Inserted by verify_chart_writes.php — safe to delete.',
            ],
        ],

        // ── Medication (lists table, type=medication) ─────────────────────────
        [
            'proposal_id'    => $medicationUuid,
            'category'       => 'medication',
            'operation'      => 'add',
            'evidence_quote' => 'Patient taking ibuprofen 400 mg daily.',
            'rationale'      => 'Ibuprofen usage documented in transcript.',
            'fields'         => [
                'title'    => VERIFY_TITLE_PREFIX . 'Medication',
                'begdate'  => $today,
                'comments' => 'Inserted by verify_chart_writes.php — safe to delete.',
            ],
        ],
    ],
];

// ---------------------------------------------------------------------------
// Execute chart writes
// ---------------------------------------------------------------------------

// Pass null so PostVisitChartWriter uses its internal NullChartWriteAuditService.
// This keeps the verify script free of CryptoGen / key-management setup.
$writer = new PostVisitChartWriter(null);

echo "=== Chart Write Verification ===\n";
echo "PID      : {$pid}\n";
echo "User ID  : {$userId}\n";
echo "Timestamp: " . date('Y-m-d H:i:s') . "\n\n";

$commitResult = $writer->commitProposalSet($proposalSet, $userId);

// ---------------------------------------------------------------------------
// Assertions
// ---------------------------------------------------------------------------

$failureSummary = '';

/** @var list<array<string,mixed>> $results */
$results = is_array($commitResult['results'] ?? null) ? $commitResult['results'] : [];

// Map proposal_id → result for quick lookup
$resultsByUuid = [];
foreach ($results as $r) {
    $uuid = is_string($r['proposal_id'] ?? null) ? $r['proposal_id'] : '';
    if ($uuid !== '') {
        $resultsByUuid[$uuid] = $r;
    }
}

// ── 1. commitProposalSet returned a top-level 'ok' status ──────────────────
assertPass(
    ($commitResult['status'] ?? '') === 'ok',
    "commitProposalSet status=ok",
    $failureSummary
);

// ── 2-4. Per-proposal: commitProposal returned 'committed' (or 'duplicate') ─
$expectedProposals = [
    ['uuid' => $problemUuid,    'label' => 'problem add'],
    ['uuid' => $allergyUuid,    'label' => 'allergy add'],
    ['uuid' => $medicationUuid, 'label' => 'medication add'],
];

foreach ($expectedProposals as $ep) {
    $r      = $resultsByUuid[$ep['uuid']] ?? [];
    $status = is_string($r['status'] ?? null) ? $r['status'] : 'missing';
    assertPass(
        $status === 'committed' || $status === 'duplicate',
        "{$ep['label']} — commitProposal status={$status}",
        $failureSummary
    );
    if ($status === 'failed') {
        $errorCode = is_string($r['error_code'] ?? null) ? $r['error_code'] : '';
        $errorMsg  = is_string($r['error'] ?? null) ? $r['error'] : '';
        echo "         error_code={$errorCode} error={$errorMsg}\n";
    }
}

// ── 5-7. Database verification: confirm rows landed in `lists` ──────────────
$categoryToType = [
    'problem'    => 'medical_problem',
    'allergy'    => 'allergy',
    'medication' => 'medication',
];

foreach ($categoryToType as $category => $listType) {
    $titleSearch = VERIFY_TITLE_PREFIX . ucfirst($category);

    /** @var list<array<string,mixed>> $rows */
    $rows = QueryUtils::fetchRecords(
        "SELECT id, type FROM lists WHERE pid = ? AND type = ? AND title = ? LIMIT 1",
        [$pid, $listType, $titleSearch]
    );

    // Accept 'committed' or 'duplicate' — duplicate means it was already there
    $uuid   = match ($category) {
        'problem'    => $problemUuid,
        'allergy'    => $allergyUuid,
        'medication' => $medicationUuid,
    };
    $status = is_string(($resultsByUuid[$uuid] ?? [])['status'] ?? null)
        ? $resultsByUuid[$uuid]['status']
        : 'missing';

    $rowFound = count($rows) > 0;
    assertPass(
        $rowFound || $status === 'duplicate',
        "{$category} — lists row found (type={$listType}, title={$titleSearch})",
        $failureSummary
    );
}

// ── 8-9. copilot_chart_audit — SKIP (NullChartWriteAuditService active) ──────
// The writer is constructed with null above, which wires NullChartWriteAuditService.
// That service intentionally discards all audit rows to avoid CryptoGen/key-management
// setup in this script. Assertions 8-9 are skipped; audit correctness is covered by
// the PostVisitChartWriter unit tests.
/** @var list<array<string,mixed>> $auditRows */
$auditRows = QueryUtils::fetchRecords(
    "SELECT id, event_type, outcome, proposal_id FROM copilot_chart_audit
     WHERE pid = ? ORDER BY id DESC LIMIT 5",
    [$pid]
);
echo "[SKIP] copilot_chart_audit rows (NullAuditService active — no rows written by design)\n";
echo "[SKIP] copilot_chart_audit success rows (NullAuditService active)\n";
$committedCount = (int) ($commitResult['committed'] ?? 0);

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------

echo "\ncommitProposalSet summary:\n";
echo "  total     : " . ($commitResult['total']     ?? '?') . "\n";
echo "  committed : " . ($commitResult['committed'] ?? '?') . "\n";
echo "  duplicate : " . ($commitResult['duplicate'] ?? '?') . "\n";
echo "  failed    : " . ($commitResult['failed']    ?? '?') . "\n";

echo "\ncopilot_chart_audit recent rows (pid={$pid}):\n";
foreach ($auditRows as $ar) {
    $id         = $ar['id'] ?? '?';
    $eventType  = is_string($ar['event_type'] ?? null) ? $ar['event_type'] : '?';
    $outcome    = is_string($ar['outcome'] ?? null)    ? $ar['outcome']    : '?';
    $proposalId = is_string($ar['proposal_id'] ?? null) ? substr($ar['proposal_id'], 0, 8) . '...' : '?';
    echo "  id={$id} event_type={$eventType} outcome={$outcome} proposal_id={$proposalId}\n";
}

$allPass = ($failureSummary === '');

echo "\n";
if ($allPass) {
    echo "=== ALL PASS ===\n";
} else {
    echo "=== FAILURES DETECTED ===\n";
    echo $failureSummary;
}

exit($allPass ? 0 : 1);
