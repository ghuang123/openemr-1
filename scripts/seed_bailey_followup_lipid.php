<?php

/**
 * Seed a follow-up lipid panel PDF for Cameron Bailey (pid 37) WITHOUT
 * pre-extracted facts. The doc surfaces in the Co-Pilot Sources panel as
 * "1 new source detected" so Tuesday's MVP demo can run a live extraction
 * against an unextracted document.
 *
 * Idempotent: if the document row already exists (by foreign_id + filename),
 * the row is reused; otherwise a new row is inserted. The PDF is regenerated
 * deterministically on each run.
 *
 * Usage (inside docker dev container):
 *   docker compose exec openemr \
 *     php /var/www/localhost/htdocs/openemr/scripts/seed_bailey_followup_lipid.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 Grace Huang
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GPL-3.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Mpdf\Mpdf;

const REPO_ROOT     = __DIR__ . '/..';
const FIXTURE_DIR   = REPO_ROOT . '/tests/eval/fixtures/demo';
const DOCS_FS_DIR   = '/var/www/localhost/htdocs/openemr/sites/default/documents/copilot-demo-fixtures';
const FILENAME      = 'p37-bailey-lipid-followup.pdf';
const PID_BAILEY    = 37;
const CATEGORY_LAB  = 2;

$bailey = [
    'name'  => 'Cameron Bailey',
    'dob'   => '1973-06-25',
    'mrn'   => 'MRN-DEMO-37',
];

$html = lipidFollowupHtml($bailey);

if (!is_dir(FIXTURE_DIR)) {
    mkdir(FIXTURE_DIR, 0755, true);
}

$pdf = new Mpdf([
    'mode'          => 'utf-8',
    'format'        => 'Letter',
    'margin_left'   => 15,
    'margin_right'  => 15,
    'margin_top'    => 15,
    'margin_bottom' => 15,
]);
$pdf->SetTitle('Cameron Bailey — Follow-up Lipid Panel — 2026-05-04');
$pdf->SetAuthor('Synthetic Data — W2 Demo Seed');
$pdf->WriteHTML($html);

$fixturePath = FIXTURE_DIR . '/' . FILENAME;
$pdf->Output($fixturePath, \Mpdf\Output\Destination::FILE);
echo "PDF written: {$fixturePath}\n";

if (is_dir(DOCS_FS_DIR)) {
    $servedPath = DOCS_FS_DIR . '/' . FILENAME;
    copy($fixturePath, $servedPath);
    echo "PDF copied to served path: {$servedPath}\n";
} else {
    echo "WARN: docs dir not present (run inside container): " . DOCS_FS_DIR . "\n";
}

$bytes  = filesize($fixturePath);
$sha256 = hash_file('sha256', $fixturePath);
echo "Size:   {$bytes} bytes\n";
echo "SHA256: {$sha256}\n";
echo "DONE. PDF generation complete. The matching documents row is seeded by\n";
echo "      sql/seed_copilot_demo_data.sql (doc id 30007). Re-run that seed if\n";
echo "      the row is missing on a fresh DB.\n";

// ---------------------------------------------------------------------------

/**
 * @param array{name: string, dob: string, mrn: string} $p
 */
function lipidFollowupHtml(array $p): string
{
    $name = htmlspecialchars($p['name']);
    $dob  = htmlspecialchars($p['dob']);
    $mrn  = htmlspecialchars($p['mrn']);
    return <<<HTML
<style>
  body { font-family: Helvetica, sans-serif; font-size: 10pt; color: #222; }
  .lab-header { background: #1e3a5f; color: white; padding: 8pt; margin-bottom: 14pt; }
  .lab-header h1 { color: white; margin: 0; font-size: 14pt; }
  .lab-header .addr { font-size: 8pt; color: #ccd; }
  .panel-box { border: 1px solid #999; padding: 8pt; margin-top: 14pt; }
  .panel-box h3 { background: #ddd; color: #333; padding: 4pt; margin: -8pt -8pt 8pt -8pt; font-size: 11pt; }
  .panel-row { padding: 4pt 0; border-bottom: 1px dashed #aaa; }
  .panel-row .label { display: inline-block; width: 240pt; }
  .panel-row .value { display: inline-block; width: 80pt; font-weight: bold; }
  .panel-row .units { color: #666; font-size: 9pt; }
  .panel-row .ref { color: #888; font-size: 8pt; margin-left: 12pt; }
  .high { color: #c00; font-weight: bold; }
  .low { color: #0066cc; font-weight: bold; }
  .borderline { color: #d97706; font-weight: bold; }
  .meta-block { font-size: 9pt; margin: 6pt 0; }
  .meta-block span { display: inline-block; padding-right: 16pt; }
  .footer { margin-top: 18pt; font-size: 8pt; color: #888; }
</style>
<div class="lab-header">
  <h1>Pacific Diagnostics Lab</h1>
  <div class="addr">801 W 6th St, Austin, TX 78703 &nbsp;|&nbsp; CLIA: 45D2284617</div>
</div>
<div class="meta-block">
  <span><strong>Patient:</strong> {$name}</span>
  <span><strong>DOB:</strong> {$dob}</span>
  <span><strong>MRN:</strong> {$mrn}</span><br>
  <span><strong>Ordering Provider:</strong> Dr. R. Patel</span>
  <span><strong>Collected:</strong> 2026-05-04 09:15</span>
  <span><strong>Reported:</strong> 2026-05-04 17:42</span>
</div>
<div class="panel-box">
  <h3>Lipid Panel — Fasting (Follow-up)</h3>
  <div class="panel-row">
    <span class="label">Total Cholesterol</span>
    <span class="value high">238</span>
    <span class="units">mg/dL</span>
    <span class="ref">Desirable &lt; 200</span>
  </div>
  <div class="panel-row">
    <span class="label">LDL Cholesterol (direct)</span>
    <span class="value high">158</span>
    <span class="units">mg/dL</span>
    <span class="ref">Optimal &lt; 100</span>
  </div>
  <div class="panel-row">
    <span class="label">HDL Cholesterol</span>
    <span class="value low">36</span>
    <span class="units">mg/dL</span>
    <span class="ref">Male &ge; 40</span>
  </div>
  <div class="panel-row" style="border-bottom:none;">
    <span class="label">Triglycerides</span>
    <span class="value borderline">186</span>
    <span class="units">mg/dL</span>
    <span class="ref">Desirable &lt; 150</span>
  </div>
</div>
<div class="footer">
  Accession: PDL-37-LIP-2026-05-04. Patient fasted &gt;9h. Synthetic data — demo only.
</div>
HTML;
}
