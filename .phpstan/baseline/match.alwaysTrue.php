<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Match arm comparison between \'dismissed\' and \'dismissed\' is always true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/clinical_copilot_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^Match arm comparison between \'rejected\' and \'rejected\' is always true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/clinical_copilot_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^Match arm comparison between \'temperature\' and \'temperature\' is always true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Llm/PromptRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^Match arm comparison between \'temperature\' and \'temperature\' is always true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Validation/PostGenerationValidator.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
