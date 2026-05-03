<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Type alias AllergyRecord already exists as a class in scope of OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\EvidenceBundle\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Evidence/EvidenceBundle.php',
];
$ignoreErrors[] = [
    'message' => '#^Type alias EncounterRecord already exists as a class in scope of OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\EvidenceBundle\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Evidence/EvidenceBundle.php',
];
$ignoreErrors[] = [
    'message' => '#^Type alias MedicationRecord already exists as a class in scope of OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\EvidenceBundle\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Evidence/EvidenceBundle.php',
];
$ignoreErrors[] = [
    'message' => '#^Type alias NoteRecord already exists as a class in scope of OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\EvidenceBundle\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Evidence/EvidenceBundle.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
