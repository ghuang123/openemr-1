<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @var with type int\\|null is not subtype of native type int\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/procedure_order/templates/procedure_specimen_row.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @var with type OpenEMR\\\\Services\\\\Qdm\\\\PopulationSet is not subtype of native type array\\|null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Qdm/ResultsCalculator.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
