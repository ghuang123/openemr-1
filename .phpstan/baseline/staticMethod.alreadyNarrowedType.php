<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertInstanceOf\\(\\) with \'OpenEMR\\\\\\\\ClinicalCoPilot\\\\\\\\Recording\\\\\\\\SttResult\' and OpenEMR\\\\ClinicalCoPilot\\\\Recording\\\\SttResult will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Recording/SttServiceFakeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'generated\' and array\\{generated\\: int, accepted\\: int, edited\\: int, dismissed\\: int, pending\\: int\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Recording/VoiceScribeServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertInstanceOf\\(\\) with \'OpenEMR\\\\\\\\ClinicalCoPilot\\\\\\\\Recording\\\\\\\\VoiceScribeReviewResult\' and OpenEMR\\\\ClinicalCoPilot\\\\Recording\\\\VoiceScribeReviewResult will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Recording/VoiceScribeServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertSame\\(\\) with array\\{\'pending\', \'accepted\', \'edited\', \'dismissed\'\\} and array\\{\'pending\', \'accepted\', \'edited\', \'dismissed\'\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Recording/VoiceScribeServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'attention\' and array\\{today\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, attention\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, key_context\\: array\\{active_problems\\: list\\<string\\>, active_meds\\: list\\<string\\>, allergies\\: list\\<array\\{name\\: string, severity\\: string\\}\\>, last_vitals\\: array\\{date\\: string\\|null, bp\\: string\\|null, trend_summary\\: string\\|null\\}\\|null, last_encounter_date\\: string\\|null\\}\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Validation/FallbackJsonShapeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'key_context\' and array\\{today\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, attention\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, key_context\\: array\\{active_problems\\: list\\<string\\>, active_meds\\: list\\<string\\>, allergies\\: list\\<array\\{name\\: string, severity\\: string\\}\\>, last_vitals\\: array\\{date\\: string\\|null, bp\\: string\\|null, trend_summary\\: string\\|null\\}\\|null, last_encounter_date\\: string\\|null\\}\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Validation/FallbackJsonShapeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertArrayHasKey\\(\\) with \'today\' and array\\{today\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, attention\\: list\\<array\\{id\\: string, tier\\: string, text\\: string, source_flag_kind\\: string, source_record_id\\: int\\|null\\}\\>, key_context\\: array\\{active_problems\\: list\\<string\\>, active_meds\\: list\\<string\\>, allergies\\: list\\<array\\{name\\: string, severity\\: string\\}\\>, last_vitals\\: array\\{date\\: string\\|null, bp\\: string\\|null, trend_summary\\: string\\|null\\}\\|null, last_encounter_date\\: string\\|null\\}\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Validation/FallbackJsonShapeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertSame\\(\\) with array\\{\'active_problems\', \'active_meds\', \'allergies\', \'last_vitals\', \'last_encounter_date\'\\} and array\\{\'active_problems\', \'active_meds\', \'allergies\', \'last_vitals\', \'last_encounter_date\'\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Validation/FallbackJsonShapeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to static method PHPUnit\\\\Framework\\\\Assert\\:\\:assertSame\\(\\) with array\\{\'today\', \'attention\', \'key_context\'\\} and array\\{\'today\', \'attention\', \'key_context\'\\} will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Validation/FallbackJsonShapeTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
