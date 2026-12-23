<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;
use Tamga\Cell;
use Tamga\Import;
use Tamga\Style;

/**
 * Reads workbooks saved by LibreOffice Calc. Skipped when it is not installed.
 */
final class LibreOfficeTest extends ReaderTestCase
{
    private const XLSX = 'xlsx:Calc MS Excel 2007 XML';

    public function testReadsAWorkbookSavedByLibreOffice(): void
    {
        $day  = new DateTimeImmutable('2026-01-15');
        $time = new DateTimeImmutable('2026-01-15 14:30:00');
        $book = $this->book();
        $book->addSheet('Siparişler')
            ->row(['Order', 'Date', 'Time', 'Customer', 'Total', 'Paid', 'Note'])
            ->row([1001, new Cell($day, Style::date()), new Cell($time, Style::dateTime()), 'Ayşe & Çağrı <ığ>', new Cell(49.9, Style::number(2)), true, "line one\nline two"])
            ->row([1002, new Cell($day, Style::date('yyyy-mm-dd')), $time, 'Ayşe & Çağrı <ığ>', -5, false, null]);

        $reader = $this->reader($this->libreOffice($this->save($book), self::XLSX));
        $reader->verify();

        self::assertSame(['Siparişler'], $reader->sheetNames());

        $orders = Import::from($reader->sheet())
            ->int('id', 'Order')
            ->date('date', 'Date')
            ->date('time', 'Time')
            ->string('customer', 'Customer')
            ->float('total', 'Total')
            ->bool('paid', 'Paid')
            ->string('note', 'Note', nullable: true);

        $same = ['date' => '2026-01-15 00:00:00.000', 'time' => '2026-01-15 14:30:00.000', 'customer' => 'Ayşe & Çağrı <ığ>'];

        self::assertSame([
            2 => ['id' => 1001, ...$same, 'total' => 49.9, 'paid' => true, 'note' => "line one\nline two"],
            3 => ['id' => 1002, ...$same, 'total' => -5.0, 'paid' => false, 'note' => null],
        ], self::plain(iterator_to_array($orders->rows())));
    }

    public function testReadsFormulasErrorsAndRichTextSavedByLibreOffice(): void
    {
        $file = $this->package(
            '<row r="1"><c r="A1"><v>2</v></c><c r="B1"><f>A1*3</f><v>6</v></c><c r="C1" t="e"><f>NA()</f><v>#N/A</v></c>'
            . '<c r="D1" t="s"><v>0</v></c><c r="E1" t="str"><f>"a"&amp;"b"</f><v>ab</v></c></row><row r="4"><c r="B4"><v>0.5</v></c></row>',
            '<si><r><t xml:space="preserve">rich </t></r><r><rPr><b/></rPr><t>text</t></r></si>',
            ['[Content_Types].xml' => self::contentTypes()],   // Tamga does not need it, LibreOffice does
        );

        $rows = self::plain($this->read($this->libreOffice($file, self::XLSX)));
        self::assertIsArray($rows);

        self::assertSame([2, 6, 'error #N/A', 'rich text', 'ab'], $rows[1]);
        self::assertIsArray($rows[4]);
        self::assertSame([null, 0.5], array_slice($rows[4], 0, 2));
    }

    private static function contentTypes(): string
    {
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';

        return '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $type . 'sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="' . $type . 'worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="' . $type . 'styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="' . $type . 'sharedStrings+xml"/></Types>';
    }
}
