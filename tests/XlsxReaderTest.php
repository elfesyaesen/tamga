<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tamga\Cell;
use Tamga\CellError;
use Tamga\Style;
use Tamga\XlsxReader;
use Tamga\XlsxWriter;

final class XlsxReaderTest extends ReaderTestCase
{
    /** @return iterable<string, array{int, bool, int|null}> */
    public static function packagings(): iterable
    {
        yield 'stored' => [0, false, null];
        yield 'fast' => [1, false, null];
        yield 'best' => [9, false, null];
        yield 'zip64' => [1, true, null];
        yield 'byte by byte' => [1, false, 1];
        yield 'stored, byte by byte' => [0, false, 1];
        yield 'seven bytes' => [6, false, 7];
    }

    #[DataProvider('packagings')]
    public function testReadsBackWhatTamgaWrites(int $compression, bool $zip64, ?int $chunk): void
    {
        $values = [
            ['Text', 'Ürün 😀', ' padded ', "two\nlines", '<a href="x">&amp;</a>', '=1+1'],
            [1, -5, 0, 999_999_999_999_999, 0.1, -1234.5678, 1.5e-9, 1.0E+25],
            [true, false, null, 'after a gap'],
            ['_x000D_', '_x005F_', 'a_x0041_x0042_b', '_xyz', '1234567890123456789'],
        ];

        $book = $this->book($compression);

        if ($zip64) {
            (new ReflectionProperty(XlsxWriter::class, 'zip64From'))->setValue($book, 1);
        }

        $sheet = $book->addSheet('Değerler');
        $sheet->rows($values);
        $sheet->blank();
        $sheet->row([
            new DateTimeImmutable('2026-01-15'),
            new DateTimeImmutable('2026-01-15 14:30:05.250'),
            new Cell(new DateTimeImmutable('1900-03-01'), Style::date('yyyy-mm-dd')),
            new Cell(new DateTimeImmutable('9999-12-31 23:59:59'), Style::format('dd.mm.yyyy hh:mm')),
            new Cell(0.0715, Style::percent()),
        ]);
        $book->addSheet('Second')->row(['x']);

        $reader = $this->reader($this->save($book), chunk: $chunk);
        $reader->verify();

        self::assertSame(['Değerler', 'Second'], $reader->sheetNames());
        self::assertSame([1 => ['x']], iterator_to_array($reader->sheet('Second')->rows()));
        self::assertSame([1 => ['x']], iterator_to_array($reader->sheet(1)->rows()));

        $rows = self::plain(iterator_to_array($reader->sheet('Değerler')->rows()));

        self::assertSame([
            1 => $values[0],
            2 => $values[1],
            3 => $values[2],
            4 => $values[3],
            6 => ['2026-01-15 00:00:00.000', '2026-01-15 14:30:05.250', '1900-03-01 00:00:00.000', '9999-12-31 23:59:59.000', 0.0715],
        ], $rows);
    }

    public function testReadsWhatOpenSpoutWrites(): void
    {
        $file   = $this->work . DIRECTORY_SEPARATOR . 'openspout.xlsx';
        $writer = new Writer();
        $writer->openToFile($file);
        $writer->addRow(Row::fromValues(['Name', 'Ümit & <co>', 12, 3.25, true]));
        $writer->addRow(Row::fromValues(['', 'x']));
        $writer->close();

        $expected = $this->readBack($file);
        $rows     = array_values($this->read($file));

        self::assertSame(['Name', 'Ümit & <co>', 12, 3.25, true], $rows[0]);
        self::assertSame('x', $rows[1][1]);
        self::assertSame(array_values($expected)[0][0], $rows[0]);
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function rowsInAnyForm(): iterable
    {
        $expected = [1, 'shared', null, 'rich text', true, 'error #N/A', '2026-01-15 00:00:00.000', 'inline & <x>', 2.5, null];

        $cells = '<c r="A1"><v>1</v></c><c r="B1" s="4" t="s"><v>0</v></c><c r="D1" t="s"><v>1</v></c>'
            . '<c r="E1" t="b"><v>1</v></c><c r="F1" t="e"><f>NA()</f><v>#N/A</v></c><c r="G1" s="1"><v>46037</v></c>'
            . '<c r="H1" t="inlineStr"><is><t>inline &amp; &#60;x&#x3E;</t></is></c><c r="I1"><f t="shared" ref="I1" si="0">A1*2.5</f><v>2.5</v></c>'
            . '<c r="J1" s="1"/>';

        yield 'as Excel writes it' => ['<row r="1" spans="1:10" ht="15" customHeight="1">' . $cells . '</row>', $expected];
        yield 'type before style' => ['<row r="1">' . str_replace('s="4" t="s"', 't="s" s="4"', $cells) . '</row>', $expected];
        yield 'both orders' => ['<row r="1">' . str_replace('t="e"', 't="e" s="0"', $cells) . '</row>', $expected];
        yield 'single quotes' => ["<row r='1'>" . str_replace('"', "'", $cells) . '</row>', $expected];
        yield 'pretty-printed' => ["\n <row r=\"1\">\n" . str_replace(['<c', '</c>', '<v>'], ["\n  <c", "\n  </c >\n", "\n   <v >"], $cells) . "\n </row>\n", $expected];
        yield 'space in the end tag' => ['<row r="1">' . $cells . '</row >', $expected];
        yield 'comments' => ['<!-- </row> --><row r="1">' . str_replace('</c>', '<!-- <c> --></c><?pi </row>?>', $cells) . '</row>', $expected];
        yield 'CDATA' => ['<row r="1">' . str_replace('inline &amp; &#60;x&#x3E;', '<![CDATA[inline & <x>]]>', $cells) . '</row>', $expected];
        yield 'without references' => [
            '<row>' . preg_replace('/ r="[A-Z]1"/', '', str_replace('<c r="D1"', '<c/><c r="D1"', $cells)) . '</row>',
            $expected,
        ];
        yield 'unknown attributes and elements' => ['<row r="1">' . str_replace(['<c r="A1">', '<c r="J1" s="1"/>'], ['<c r="A1" cm="1" vm="2">', '<c r="J1"><extLst><ext uri="u"/></extLst></c>'], $cells) . '</row>', $expected];
    }

    /** @param list<mixed> $expected */
    #[DataProvider('rowsInAnyForm')]
    public function testFastAndSlowPathAgree(string $xml, array $expected): void
    {
        $strings = '<si><t>shared</t></si><si><r><t>rich</t></r><r><rPr><b/></rPr><t xml:space="preserve"> text</t></r><rPh sb="0" eb="1"><t>furigana</t></rPh></si>';
        $file    = $this->package($xml, $strings);

        foreach ([null, 1, 5] as $chunk) {
            self::assertSame([1 => $expected], self::plain($this->read($file, $chunk)));
        }
    }

    public function testNamespacePrefixes(): void
    {
        $file = $this->package('', parts: [
            'xl/worksheets/sheet1.xml' => '<x:worksheet xmlns:x="' . self::NS . '"><x:sheetData><x:row r="2"><x:c r="B2" t="s"><x:v>0</x:v></x:c></x:row></x:sheetData></x:worksheet>',
            'xl/sharedStrings.xml'     => '<x:sst xmlns:x="' . self::NS . '"><x:si><x:t>a</x:t></x:si></x:sst>',
        ], strings: '');

        self::assertSame([2 => [null, 'a']], $this->read($file));
    }

    public function testEmptyRowsAndSheets(): void
    {
        self::assertSame([], $this->read($this->package('')));
        self::assertSame([], $this->read($this->package('', parts: ['xl/worksheets/sheet1.xml' => '<worksheet><sheetData/></worksheet>'])));
        self::assertSame(
            [2 => [], 3 => [1], 4 => [], 9 => []],
            $this->read($this->package('<row r="2"/><row r="3"><c r="A3"><v>1</v></c></row><row r="4"></row><row r="9"/>')),
        );
    }

    public function testFormulaResults(): void
    {
        $rows = $this->read($this->package(
            '<row r="1"><c r="A1"><f>1+1</f></c><c r="B1" t="str"><f>""</f><v></v></c><c r="C1" t="str"><f>"a"</f><v>a_x000A_b</v></c><c r="D1"><f ca="1"/><v>3</v></c></row>',
        ));

        self::assertSame([1 => [null, '', "a\nb", 3]], $rows);
    }

    public function testWholeNumbersAreIntegersHoweverTheyAreWritten(): void
    {
        $cells = '';

        foreach (['5', '5.0', '-419.0', '5E3', '0.0', '-0.0', '5.5', '999999999999999.0', '1E+15', '1E+300'] as $i => $value) {
            $cells .= '<c r="' . 'ABCDEFGHIJ'[$i] . '1"><v>' . $value . '</v></c>';
        }

        $expected = [1 => [5, 5, -419, 5000, 0, 0, 5.5, 999_999_999_999_999, 1.0E+15, 1.0E+300]];

        self::assertSame($expected, $this->read($this->package('<row r="1">' . $cells . '</row>')));
        self::assertSame($expected, $this->read($this->package('<row  r="1">' . str_replace('<v>', '<v >', $cells) . '</row>')), 'tag by tag');
    }

    public function testErrorsAreValues(): void
    {
        $row = $this->read($this->package('<row r="1"><c r="A1" t="e"><v>#DIV/0!</v></c></row>'))[1];

        self::assertInstanceOf(CellError::class, $row[0]);
        self::assertSame('#DIV/0!', $row[0]->code);
        self::assertSame('#DIV/0!', (string) $row[0]);
    }

    /** @return iterable<string, array{string, string, bool, mixed}> value, style, 1904, expected */
    public static function serials(): iterable
    {
        yield 'first day' => ['1', '1', false, '1900-01-01 00:00:00.000'];
        yield 'before the leap-year bug' => ['59', '1', false, '1900-02-28 00:00:00.000'];
        yield 'the day that never was' => ['60', '1', false, 60];
        yield 'after it' => ['61', '1', false, '1900-03-01 00:00:00.000'];
        yield 'time only' => ['0.5', '2', false, 0.5];
        yield 'zero' => ['0', '1', false, 0];
        yield 'negative' => ['-1', '1', false, -1];
        yield 'last day' => ['2958465', '1', false, '9999-12-31 00:00:00.000'];
        yield 'after the last day' => ['2958466', '1', false, 2_958_466];
        yield 'rounds to midnight' => ['46036.999999999', '2', false, '2026-01-15 00:00:00.000'];
        yield 'fifteen digits' => ['46037.6041666667', '2', false, '2026-01-15 14:30:00.000'];
        yield 'elapsed time' => ['46037.5', '3', false, 46037.5];
        yield 'number format' => ['46037', '4', false, 46037];
        yield 'exponent' => ['4.6037E4', '1', false, '2026-01-15 00:00:00.000'];
        yield '1904: day zero' => ['0', '1', true, '1904-01-01 00:00:00.000'];
        yield '1904: today' => ['44575', '1', true, '2026-01-15 00:00:00.000'];
        yield '1904: negative' => ['-1', '1', true, -1];
    }

    #[DataProvider('serials')]
    public function testSerialNumbers(string $value, string $style, bool $date1904, mixed $expected): void
    {
        $file = $this->package('<row r="1"><c r="A1" s="' . $style . '"><v>' . $value . '</v></c></row>', workbookPr: $date1904 ? '<workbookPr date1904="1"/>' : '');

        self::assertSame($expected, self::plain($this->read($file)[1][0]));
    }

    public function testIsoDates(): void
    {
        $cells = '';

        foreach (['2026-01-15', '2026-01-15T14:30:05.25Z', 'T12:00:00'] as $i => $value) {
            $cells .= '<c r="' . 'ABC'[$i] . '1" t="d"><v>' . $value . '</v></c>';
        }

        self::assertSame(
            ['2026-01-15 00:00:00.000', '2026-01-15 14:30:05.250', 0.5],
            self::plain($this->read($this->package('<row r="1">' . $cells . '</row>'))[1]),
        );
    }

    public function testTimezone(): void
    {
        $file = $this->package('<row r="1"><c r="A1" s="2"><v>46037.6041666667</v></c></row>');

        foreach (['UTC', 'Asia/Tokyo'] as $zone) {
            $date = iterator_to_array((new XlsxReader($file, timezone: new DateTimeZone($zone)))->sheet()->rows())[1][0];

            self::assertInstanceOf(DateTimeImmutable::class, $date);
            self::assertSame('2026-01-15 14:30 ' . $zone, $date->format('Y-m-d H:i e'));
        }
    }

    public function testRowsCanBeReadTwiceAndSideBySide(): void
    {
        $book = $this->book();
        $book->addSheet('A')->rows([[1], [2]]);
        $book->addSheet('B')->rows([[3], [4]]);
        $reader = $this->reader($this->save($book));

        $seen = [];

        foreach ($reader->sheet('A')->rows() as $a) {
            foreach ($reader->sheet('B')->rows() as $b) {
                $seen[] = [$a[0], $b[0]];
            }
        }

        self::assertSame([[1, 3], [1, 4], [2, 3], [2, 4]], $seen);
    }

    public function testUnknownSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no sheet "Nope"; its sheets are: Data.');

        $this->reader($this->package(''))->sheet('Nope');
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenRows(): iterable
    {
        yield 'invalid number' => ['<row r="1"><c r="B1"><v>12abc</v></c></row>', 'Data!B1: invalid number "12abc"'];
        yield 'missing shared string' => ['<row r="1"><c r="A1" t="s"><v>7</v></c></row>', 'Data!A1: shared string 7 does not exist'];
        yield 'unknown style' => ['<row r="1"><c r="A1" s="99"><v>7</v></c></row>', 'Data!A1: unknown cell style'];
        yield 'unknown type' => ['<row r="1"><c r="A1" t="zz"><v>7</v></c></row>', 'unknown cell type "zz"'];
        yield 'invalid boolean' => ['<row r="1"><c r="A1" t="b"><v>7</v></c></row>', 'invalid boolean'];
        yield 'invalid date' => ['<row r="1"><c r="A1" t="d"><v>2026-02-30</v></c></row>', 'invalid date'];
        yield 'cells out of order' => ['<row r="1"><c r="B1"><v>1</v></c><c r="A1"><v>1</v></c></row>', 'out of order'];
        yield 'same cell twice' => ['<row r="1"><c r="A1"><v>1</v></c><c r="A1"><v>1</v></c></row>', 'out of order'];
        yield 'rows out of order' => ['<row r="2"><c r="A2"><v>1</v></c></row><row r="1"><c r="A1"><v>1</v></c></row>', 'invalid row number "1"'];
        yield 'row beyond the limit' => ['<row r="1048577"><c r="A1"><v>1</v></c></row>', 'invalid row number'];
        yield 'column beyond the limit' => ['<row r="1"><c r="XFE1"><v>1</v></c></row>', 'invalid column "XFE"'];
        yield 'unknown entity' => ['<row r="1"><c r="A1" t="str"><v>&evil;</v></c></row>', 'Unknown XML entity'];
        yield 'stray ampersand' => ['<row r="1"><c r="A1" t="str"><v>a & b</v></c></row>', 'stray "&"'];
        yield 'invalid UTF-8' => ["<row r=\"1\"><c r=\"A1\" t=\"str\"><v>\xFF</v></c></row>", 'not valid UTF-8'];
        yield 'broken tag' => ['<row r="1"><c r="A1"><v>1</v></c><c r=></row>', 'Malformed XML'];
        yield 'cell outside a row' => ['<c r="A1"><v>1</v></c></row>', 'misplaced cell'];
        yield 'missing <v>' => ['<row r="1"><c r="A1">1</v></c></row>', 'stray text'];
        yield 'missing <c>' => ['<row r="1">A1"><v>1</v></c></row>', 'stray text'];
        yield 'missing </v>' => ['<row r="1"><c r="A1"><v>1</c></row>', 'Malformed XML'];
        yield 'damaged reference' => ['<row r="1"><c <="C1"><v>1</v></c></row>', 'Malformed XML'];
        yield 'attributes on an end tag' => ['<row r="1"><c r="A1"><v>1</v></c r="B1"><v>2</v></row>', 'Malformed XML'];
        yield 'cell in a cell' => ['<row r="1"><c r="A1"><c r="B1"><v>1</v></c></c></row>', 'misplaced cell'];
        yield 'text after a cell' => ['<row r="1"><c r="A1"><v>1</v></c>2</row>', 'Malformed XML'];
        yield 'open row' => ['<row r="1"><c r="A1"><v>1</v></c>', 'truncated'];
        yield 'open comment' => ['<row r="1"></row><!-- ', 'Malformed XML'];
    }

    #[DataProvider('brokenRows')]
    public function testBrokenRowsAreRefused(string $xml, string $message): void
    {
        $file = $this->package($xml);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->read($file);
    }

    public function testDoctypeIsRefused(): void
    {
        $file = $this->package('', parts: [
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><worksheet><sheetData/></worksheet>',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Document type declarations are not allowed');

        $this->read($file);
    }

    public function testOtherEncodingsAreRefused(): void
    {
        $file = $this->package('', parts: ['xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="ISO-8859-9"?><worksheet><sheetData/></worksheet>']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ISO-8859-9');

        $this->read($file);
    }

    public function testMissingSheetData(): void
    {
        $file = $this->package('', parts: ['xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row r="1"></row>']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('truncated');

        $this->read($file);
    }
}
