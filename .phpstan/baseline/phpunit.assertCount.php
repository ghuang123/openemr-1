<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^You should use assertCount\\(\\$expectedCount, \\$variable\\) instead of assertSame\\(\\$expectedCount, count\\(\\$variable\\)\\)\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Evidence/Budget/TokenBudgetAllocatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^You should use assertCount\\(\\$expectedCount, \\$variable\\) instead of assertSame\\(\\$expectedCount, count\\(\\$variable\\)\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/ClinicalCoPilot/Recording/InsightGeneratorTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
