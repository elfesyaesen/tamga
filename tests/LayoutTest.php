<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DOMElement;
use InvalidArgumentException;
use OverflowException;
use ReflectionProperty;
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxSheet;

final class LayoutTest extends TestCase
{
    /** @return array<int, string> column (from 1) → width */
    private function widths(string $file): array
    {
        $out   = [];
        $nodes = $this->sheetXml($file)->query('//m:col');

        foreach ($nodes ?: [] as $col) {
            if ($col instanceof DOMElement) {
                $out[(int) $col->getAttribute('min')] = $col->getAttribute('width');
            }
        }

        return $out;
    }

    public function testFixedWidthsAreAppliedExactly(): void
    {
        $book = $this->book();
        $book->addSheet('S')
            ->row(['short', 'short', 'short'])
            ->columnWidths([0 => 100, 1 => 3, 2 => 12.5]);

        // Old bug: 100 → 60 (clamped), 3 → 6, 12.5 → 14.5.
        self::assertSame([1 => '100', 2 => '3', 3 => '12.5'], $this->widths($this->save($book)));
    }

    public function testInvalidFixedWidthRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->book()->addSheet('S')->columnWidths([0 => 300]);
    }

    /** Fixed columns are not measured, whatever their content; the others still are. */
    public function testFixedColumnsSkipMeasuringOthersDoNot(): void
    {
        $book = $this->book();
        $book->addSheet('S')
            ->columnWidths([0 => 10, 1 => 11])
            ->row([str_repeat('ş', 50), new Cell(123456789.5, Style::number(2)), str_repeat('ğ', 20), new Cell(-1234.5, Style::number(2))]);

        $widths = $this->widths($this->save($book));

        self::assertSame('10', $widths[1]);
        self::assertSame('11', $widths[2]);
        self::assertSame('22', $widths[3], 'characters, not bytes, + 2');
        self::assertSame((string) (strlen('-1,234.50') + 2), $widths[4]);
    }

    public function testAutoWidthsClampAndUseLongestLine(): void
    {
        $book = $this->book();
        $book->addSheet('S')
            ->row(['a', str_repeat('x', 200), "short\n" . str_repeat('y', 20) . "\nshort", new Cell(1234567.5, Style::number(2)), 'Şirket'])
            ->row([null, null, null, new Cell(-9999999.5, Style::number(2))]);

        $widths = $this->widths($this->save($book));

        self::assertSame('6', $widths[1], 'lower bound');
        self::assertSame('60', $widths[2], 'upper bound');
        self::assertSame('22', $widths[3], 'longest line (20) + 2');
        self::assertSame((string) (strlen('-9,999,999.50') + 2), $widths[4], 'formatted, sign included');
        self::assertSame('8', $widths[5], 'characters, not bytes');
    }

    public function testFreezeHeaderRow(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['header'])->freeze(1);

        $pane = $this->first($this->sheetXml($this->save($book)), '//m:sheetView/m:pane');

        self::assertSame('1', $pane->getAttribute('ySplit'));
        self::assertFalse($pane->hasAttribute('xSplit'));
        self::assertSame('A2', $pane->getAttribute('topLeftCell'));
        self::assertSame('bottomLeft', $pane->getAttribute('activePane'));
        self::assertSame('frozen', $pane->getAttribute('state'));
    }

    public function testFreezeRowsAndColumns(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['a'])->freeze(2, 1);

        $pane = $this->first($this->sheetXml($this->save($book)), '//m:sheetView/m:pane');

        self::assertSame('1', $pane->getAttribute('xSplit'));
        self::assertSame('2', $pane->getAttribute('ySplit'));
        self::assertSame('B3', $pane->getAttribute('topLeftCell'));
        self::assertSame('bottomRight', $pane->getAttribute('activePane'));
    }

    public function testAutoFilterCoversDataAndIsRegisteredInWorkbook(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet("O'Brien");
        $sheet->row(['Report title'])->blank();
        $sheet->row(['A', 'B', 'C'])->autoFilter(3);
        $sheet->row([1, 2, 3])->row([4, 5, 6]);

        $file = $this->save($book);

        self::assertSame('A3:C5', $this->first($this->sheetXml($file), '//m:autoFilter')->getAttribute('ref'));

        $name = $this->first($this->xpath($this->part($file, 'xl/workbook.xml')), '//m:definedName');
        self::assertSame('_xlnm._FilterDatabase', $name->getAttribute('name'));
        self::assertSame('0', $name->getAttribute('localSheetId'));
        self::assertSame("'O''Brien'!\$A\$3:\$C\$5", $name->textContent);
    }

    public function testDimensionAndElementOrder(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['a', 'b'])->row([1])->freeze(1)->autoFilter()->columnWidths([0 => 10]);

        $xml = $this->part($this->save($book), 'xl/worksheets/sheet1.xml');

        self::assertStringContainsString('<dimension ref="A1:B2"/>', $xml);

        // CT_Worksheet order: dimension, sheetViews, cols, sheetData, autoFilter.
        $order  = array_map(static fn (string $tag): int => (int) strpos($xml, '<' . $tag), ['dimension', 'sheetViews', 'cols', 'sheetData', 'autoFilter']);
        $sorted = $order;
        sort($sorted);

        self::assertSame($sorted, $order);
    }

    public function testEmptyRowsAreNotWrittenButAdvanceNumbering(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['a'])->blank()->row([null, ''])->row(['d']);

        $xp = $this->sheetXml($this->save($book));

        self::assertSame(2, $this->nodeCount($xp, '//m:row'));
        self::assertNotNull($this->cell($xp, 'A4'));
    }

    public function testColumnLimit(): void
    {
        $sheet = $this->book()->addSheet('S');

        try {
            $sheet->row(array_fill(0, XlsxSheet::MAX_COLUMNS + 1, 1));
            self::fail('The column limit must be enforced');
        } catch (OverflowException) {
            self::assertSame(0, $sheet->rowCount());
        }

        $sheet->row(array_fill(0, XlsxSheet::MAX_COLUMNS, 1));
        self::assertSame(1, $sheet->rowCount());
    }

    public function testSheetSizeLimitOnlyOn32BitPhp(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('Big');
        $sheet->row(['first']);

        // Writing 4 GiB is not practical in a test: pretend the sheet is
        // almost full.
        $bytes = new ReflectionProperty(XlsxSheet::class, 'bytes');
        $bytes->setValue($sheet, XlsxSheet::MAX_SHEET_BYTES - 40);

        $sheet->row([1]);         // <row r="2"><c r="A2"><v>1</v></c></row>: 39 bytes, still fits
        $sheet->row([]);          // an empty row writes nothing

        if (PHP_INT_SIZE >= 8) {
            // 64-bit PHP writes larger sheets as ZIP64: no limit.
            $sheet->row(['beyond 4 GiB']);
            self::assertSame(4, $sheet->rowCount());
            self::assertSame([['first'], [1], ['beyond 4 GiB']], $this->readBack($this->save($book))['Big']);

            return;
        }

        try {
            $sheet->row(['does not fit']);
            self::fail('The sheet size limit must be enforced when the row is written');
        } catch (OverflowException $e) {
            self::assertStringContainsString('"Big"', $e->getMessage());
            self::assertStringContainsString('row 4', $e->getMessage());
            self::assertSame(3, $sheet->rowCount(), 'The row that does not fit is not counted');
        }

        // The rows that fitted are saved normally.
        $file = $this->save($book);
        self::assertSame([['first'], [1]], $this->readBack($file)['Big']);
    }
}
