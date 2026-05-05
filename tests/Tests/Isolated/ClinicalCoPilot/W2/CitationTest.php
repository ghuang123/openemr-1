<?php

/**
 * CitationTest — locks down the W2 spec's 5-field citation contract.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalCoPilot\W2;

use OpenEMR\ClinicalCoPilot\W2\Dto\Citation;
use PHPUnit\Framework\TestCase;

final class CitationTest extends TestCase
{
    public function testRoundTripsThroughArray(): void
    {
        $citation = new Citation(
            sourceType: Citation::SOURCE_LAB_PDF,
            sourceId: '4242',
            pageOrSection: 'p2 §3',
            fieldOrChunkId: '/tests/0/value',
            quoteOrValue: '142 mg/dL',
        );

        $arr = $citation->toArray();
        self::assertSame([
            'source_type'       => 'lab_pdf',
            'source_id'         => '4242',
            'page_or_section'   => 'p2 §3',
            'field_or_chunk_id' => '/tests/0/value',
            'quote_or_value'    => '142 mg/dL',
        ], $arr);

        $rebuilt = Citation::fromArray($arr);
        self::assertEquals($citation, $rebuilt);
    }

    public function testRejectsUnknownSourceType(): void
    {
        $this->expectException(\DomainException::class);
        new Citation(
            sourceType: 'pdf',
            sourceId: '1',
            pageOrSection: 'p1',
            fieldOrChunkId: '/x',
            quoteOrValue: 'x',
        );
    }

    public function testRejectsEmptyField(): void
    {
        $this->expectException(\DomainException::class);
        new Citation(
            sourceType: Citation::SOURCE_INTAKE_FORM,
            sourceId: '',
            pageOrSection: 'p1',
            fieldOrChunkId: '/x',
            quoteOrValue: 'x',
        );
    }

    public function testFromArrayRejectsMissingField(): void
    {
        $this->expectException(\DomainException::class);
        Citation::fromArray([
            'source_type'   => 'lab_pdf',
            'source_id'     => '1',
            'page_or_section' => 'p1',
            'field_or_chunk_id' => '/x',
            // quote_or_value missing
        ]);
    }
}
