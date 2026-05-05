<?php

/**
 * DocumentExtractorClient — narrow interface around the W2 document extraction
 * call. Lets {@see \OpenEMR\ClinicalCoPilot\W2\Worker\IntakeExtractor} accept a
 * fake in isolated tests without pulling in the entire AnthropicClient surface.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\Llm;

use OpenEMR\ClinicalCoPilot\Exception\CoPilotException;

interface DocumentExtractorClient
{
    /**
     * @param array{name: string, strict: bool, schema: array<string, mixed>} $responseSchema
     * @throws CoPilotException
     */
    public function extractFromDocument(
        string $filePath,
        array $responseSchema,
        string $extractionPrompt,
        int $maxOutputTokens = 4096,
    ): ExtractFromDocumentResult;
}
