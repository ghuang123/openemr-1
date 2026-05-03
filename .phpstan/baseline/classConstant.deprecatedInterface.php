<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Fetching class constant DEPLOYMENT_ENVIRONMENT_NAME of deprecated interface OpenTelemetry\\\\SemConv\\\\ResourceAttributes\\:
Use \\{@see OpenTelemetry\\\\SemConv\\\\Attributes\\}\\\\\\* or \\{@see OpenTelemetry\\\\SemConv\\\\Incubating\\\\Attributes\\}\\\\\\* instead\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php',
];
$ignoreErrors[] = [
    'message' => '#^Fetching class constant SERVICE_NAME of deprecated interface OpenTelemetry\\\\SemConv\\\\ResourceAttributes\\:
Use \\{@see OpenTelemetry\\\\SemConv\\\\Attributes\\}\\\\\\* or \\{@see OpenTelemetry\\\\SemConv\\\\Incubating\\\\Attributes\\}\\\\\\* instead\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php',
];
$ignoreErrors[] = [
    'message' => '#^Fetching class constant SERVICE_NAMESPACE of deprecated interface OpenTelemetry\\\\SemConv\\\\ResourceAttributes\\:
Use \\{@see OpenTelemetry\\\\SemConv\\\\Attributes\\}\\\\\\* or \\{@see OpenTelemetry\\\\SemConv\\\\Incubating\\\\Attributes\\}\\\\\\* instead\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Observability/LangfuseObservabilityFactory.php',
];
$ignoreErrors[] = [
    'message' => '#^Access to constant on deprecated interface OpenTelemetry\\\\SemConv\\\\TraceAttributeValues\\:
Use \\{@see OpenTelemetry\\\\SemConv\\\\Attributes\\}\\\\\\* or \\{@see OpenTelemetry\\\\SemConv\\\\Incubating\\\\Attributes\\}\\\\\\* instead\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Service/CoPilotService.php',
];
$ignoreErrors[] = [
    'message' => '#^Access to constant on deprecated interface OpenTelemetry\\\\SemConv\\\\TraceAttributes\\:
Use \\{@see OpenTelemetry\\\\SemConv\\\\Attributes\\}\\\\\\* or \\{@see OpenTelemetry\\\\SemConv\\\\Incubating\\\\Attributes\\}\\\\\\* instead\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/ClinicalCoPilot/Service/CoPilotService.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
