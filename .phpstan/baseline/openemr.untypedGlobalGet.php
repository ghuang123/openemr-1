<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Use getBoolean\\(\'audit_events_query\'\\) instead of get\\(\'audit_events_query\'\\) for boolean globals\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Support/LoggingSafetyGate.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
