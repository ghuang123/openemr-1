<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Function smarty_function_pc_popup\\(\\) returns void but does not have any side effects\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/plugins/function.pc_popup.php',
];
$ignoreErrors[] = [
    'message' => '#^Method OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\HybridEvidenceSource\\:\\:assertRemindersFromSql\\(\\) returns void but does not have any side effects\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Evidence/HybridEvidenceSource.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
