<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Match expression does not handle remaining values\\: OpenEMR\\\\ClinicalCoPilot\\\\Verification\\\\ClaimFlagKind\\:\\:DrugAllergyConflict\\|OpenEMR\\\\ClinicalCoPilot\\\\Verification\\\\ClaimFlagKind\\:\\:HighRiskMedication$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Validation/PostGenerationValidator.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
