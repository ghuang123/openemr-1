<?php

/**
 * Citation — the W2 spec's 5-field citation contract.
 *
 * Every clinical claim emitted by the W2 pipeline (extraction or briefing)
 * carries one of these. The shape is verbatim from the W2 spec section 5
 * and is enforced by the eval gate's `citation_present` rubric.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Dto;

final readonly class Citation
{
    public const SOURCE_LAB_PDF     = 'lab_pdf';
    public const SOURCE_INTAKE_FORM = 'intake_form';
    public const SOURCE_GUIDELINE   = 'guideline';
    public const SOURCE_CHART       = 'chart';

    private const ALLOWED_SOURCE_TYPES = [
        self::SOURCE_LAB_PDF,
        self::SOURCE_INTAKE_FORM,
        self::SOURCE_GUIDELINE,
        self::SOURCE_CHART,
    ];

    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $pageOrSection,
        public string $fieldOrChunkId,
        public string $quoteOrValue,
    ) {
        if (!in_array($sourceType, self::ALLOWED_SOURCE_TYPES, true)) {
            throw new \DomainException('Citation: invalid source_type ' . $sourceType);
        }
        if ($sourceId === '' || $pageOrSection === '' || $fieldOrChunkId === '' || $quoteOrValue === '') {
            throw new \DomainException('Citation: all five fields must be non-empty');
        }
    }

    /**
     * Constructs a Citation from a JSON-derived array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sourceType:     self::stringField($data, 'source_type'),
            sourceId:       self::stringField($data, 'source_id'),
            pageOrSection:  self::stringField($data, 'page_or_section'),
            fieldOrChunkId: self::stringField($data, 'field_or_chunk_id'),
            quoteOrValue:   self::stringField($data, 'quote_or_value'),
        );
    }

    /**
     * @return array{
     *     source_type: string,
     *     source_id: string,
     *     page_or_section: string,
     *     field_or_chunk_id: string,
     *     quote_or_value: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'source_type'       => $this->sourceType,
            'source_id'         => $this->sourceId,
            'page_or_section'   => $this->pageOrSection,
            'field_or_chunk_id' => $this->fieldOrChunkId,
            'quote_or_value'    => $this->quoteOrValue,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new \DomainException('Citation: missing or non-string field ' . $key);
        }
        return $value;
    }
}
