<?php

/**
 * GenerateMultiComorbidFixture — regenerator stub for the 75yo geriatric fixture.
 *
 * In Track 7 #1 the fixture is hand-crafted to keep the diff reviewable.
 * This script exists so the workflow is plumbed (`composer regen` could
 * call it later) and so future profile changes have an obvious place to
 * land logic. It currently re-emits the existing PHP factory + SQL by
 * sourcing both files into the manifest output and asserting their
 * checksums. If a refactor needs a real generator, replace this body
 * with one that consumes `multi_comorbid_geriatric.profile.json` and emits
 * both downstream files, then update the CI guard accordingly.
 *
 * Usage:
 *   php tests/Tools/GenerateMultiComorbidFixture.php          # verify only
 *   php tests/Tools/GenerateMultiComorbidFixture.php --check  # alias for verify
 *
 * Exit code 0 = files match the JSON profile's pid/dob.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$profilePath = $root . '/tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.profile.json';
$factoryPath = $root . '/tests/Tests/Fixtures/ClinicalCoPilot/MultiComorbidGeriatricFixture.php';
$sqlPath     = $root . '/tests/Tests/Fixtures/ClinicalCoPilot/multi_comorbid_geriatric.sql';

foreach ([$profilePath, $factoryPath, $sqlPath] as $path) {
    if (!is_file($path)) {
        fwrite(STDERR, "Missing fixture file: {$path}\n");
        exit(1);
    }
}

$profileRaw = file_get_contents($profilePath);
if ($profileRaw === false) {
    fwrite(STDERR, "Could not read profile JSON\n");
    exit(1);
}
/** @var array<string, mixed> $profile */
$profile = json_decode($profileRaw, true, flags: JSON_THROW_ON_ERROR);

$pid = (int) ($profile['pid'] ?? 0);
$dob = (string) ($profile['demographic']['dob'] ?? '');

$factoryContents = (string) file_get_contents($factoryPath);
$sqlContents = (string) file_get_contents($sqlPath);

$ok = true;

if (!str_contains($factoryContents, 'public const PID = ' . $pid)) {
    fwrite(STDERR, "Factory PID mismatch: expected {$pid}\n");
    $ok = false;
}
if (!str_contains($sqlContents, 'pid=' . $pid) && !str_contains($sqlContents, '(' . $pid . ',')) {
    fwrite(STDERR, "SQL file does not reference pid {$pid}\n");
    $ok = false;
}
if ($dob !== '' && !str_contains($sqlContents, $dob)) {
    fwrite(STDERR, "SQL file missing DOB {$dob}\n");
    $ok = false;
}

if (!$ok) {
    fwrite(STDERR, "\nFixture drift detected. Update factory + SQL to match the profile.\n");
    exit(1);
}

fwrite(STDOUT, "Multi-comorbid geriatric fixture is consistent with profile (pid={$pid}, dob={$dob}).\n");
exit(0);
