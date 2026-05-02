<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertNotNull\\(\\) with DateTime will always evaluate to true\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-comlink-telehealth/tests/Tests/Unit/TeleHealthUserRepositoryTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertNotEmpty\\(\\) with non\\-falsy\\-string will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/ClinicalCoPilot/CoPilotApiIntegrationTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertInstanceOf\\(\\) with \'OpenEMR\\\\\\\\ClinicalCoPilot\\\\\\\\Audit\\\\\\\\ChartWriteResult\' and OpenEMR\\\\ClinicalCoPilot\\\\Audit\\\\ChartWriteResult will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/ChartWriteAuditServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertInstanceOf\\(\\) with \'OpenEMR\\\\\\\\ClinicalCoPilot\\\\\\\\Evidence\\\\\\\\Budget\\\\\\\\SliceCompressor\' and OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\Budget\\\\SliceCompressor will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/SliceRegistryTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertInstanceOf\\(\\) with \'OpenEMR\\\\\\\\ClinicalCoPilot\\\\\\\\Evidence\\\\\\\\Budget\\\\\\\\BudgetedEvidenceBundle\' and OpenEMR\\\\ClinicalCoPilot\\\\Evidence\\\\Budget\\\\BudgetedEvidenceBundle will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method PHPUnit\\\\Framework\\\\Assert\\:\\:assertSame\\(\\) with \'v1\\-chars\\-3\\.6\\-margin…\' and \'v1\\-chars\\-3\\.6\\-margin…\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenCounterTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
