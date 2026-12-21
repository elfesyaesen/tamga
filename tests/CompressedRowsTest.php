<?php

declare(strict_types=1);

namespace Tamga\Tests;

use ReflectionProperty;
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxSheet;
use Tamga\XlsxWriter;
use ZipArchive;

/**
 * Rows are deflated while they are written and joined with the deflated
 * header and footer on save (see XlsxSheet). Every check reads the result
 * with libzip (consistency check and CRC) and, when installed, Python.
 */
final class CompressedRowsTest extends TestCase
{
    private function tempFileSize(XlsxSheet $sheet): int
    {
        $path = (new ReflectionProperty(XlsxSheet::class, 'bodyPath'))->getValue($sheet);
        self::assertIsString($path);
        clearstatcache(true, $path);

        return (int) filesize($path);
    }

    private function rawBytes(XlsxSheet $sheet): int
    {
        $bytes = (new ReflectionProperty(XlsxSheet::class, 'bytes'))->getValue($sheet);
        self::assertIsInt($bytes);

        return $bytes;
    }

    /** Opens with libzip's consistency check and returns the sheet XML (CRC checked on read). */
    private function checkedSheet(string $file, int $index = 1): string
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($file, ZipArchive::CHECKCONS), 'libzip consistency check');
        $xml = $zip->getFromName('xl/worksheets/sheet' . $index . '.xml');
        $zip->close();

        self::assertIsString($xml, 'CRC or data error');
        self::assertNotFalse(simplexml_load_string($xml), 'well-formed XML');

        return $xml;
    }

    public function testTemporaryFileHoldsCompressedRows(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('S');

        for ($i = 1; $i <= 20_000; $i++) {
            $sheet->row([$i, 'Müşteri ' . ($i % 97), 'İstanbul', $i * 1.5]);
        }

        self::assertLessThan($this->rawBytes($sheet) / 5, $this->tempFileSize($sheet), 'temporary file is deflated');

        $file = $this->save($book);
        $xml  = $this->checkedSheet($file);
        $rows = $this->readBack($file)['S'];

        self::assertCount(20_000, $rows);
        self::assertSame([1, 'Müşteri 1', 'İstanbul', 1.5], $rows[0]);
        self::assertSame([20_000, 'Müşteri ' . (20_000 % 97), 'İstanbul', 30_000], $rows[19_999]);
        $this->assertPythonReads($file, ['xl/worksheets/sheet1.xml' => strlen($xml)]);
    }

    public function testStoredWorkbookKeepsRawRows(): void
    {
        $book  = $this->book(0);
        $sheet = $book->addSheet('S');

        for ($i = 1; $i <= 2_000; $i++) {
            $sheet->row([$i, 'text ' . $i]);
        }

        $buffer = (new ReflectionProperty(XlsxSheet::class, 'buffer'))->getValue($sheet);
        self::assertIsString($buffer);
        self::assertSame($this->rawBytes($sheet), $this->tempFileSize($sheet) + strlen($buffer), 'raw XML on disk, the rest buffered');
        self::assertCount(2_000, $this->readBack($this->save($book))['S']);
    }

    /**
     * Empty sheets, a single row, rows that end exactly on the buffer size and
     * rows larger than the buffer: each ends its row stream differently.
     */
    public function testRowStreamsJoinAtEveryBoundary(): void
    {
        $buffer = 65_536;
        $book   = $this->book();

        $book->addSheet('Empty');
        $book->addSheet('One')->row(['only']);

        // One cell of N bytes of text is a row of N + 64 bytes of XML
        // (`<row r="1"><c r="A1" t="inlineStr"><is><t>…</t></is></c></row>`).
        $exact = $book->addSheet('Exact');
        $exact->row([str_repeat('a', $buffer / 2 - 64)]);
        $exact->row([str_repeat('b', $buffer / 2 - 64)]);
        $exact->row(['after']);

        $huge = $book->addSheet('Huge');
        $huge->row([str_repeat('c', 30_000), str_repeat('d', 30_000), str_repeat('e', 30_000)]);
        $huge->row(['small']);
        $huge->row([str_repeat('f', 32_000), str_repeat('g', 32_000)]);

        $file  = $this->save($book);
        $sheets = $this->readBack($file);
        $sizes  = [];

        foreach ([1, 2, 3, 4] as $index) {
            $sizes['xl/worksheets/sheet' . $index . '.xml'] = strlen($this->checkedSheet($file, $index));
        }

        self::assertSame([], $sheets['Empty'] ?? []);
        self::assertSame([['only']], $sheets['One']);
        self::assertSame(['after'], $sheets['Exact'][2]);
        self::assertSame(str_repeat('b', $buffer / 2 - 64), $sheets['Exact'][1][0]);
        self::assertSame('small', $sheets['Huge'][1][0]);
        self::assertSame(str_repeat('g', 32_000), $sheets['Huge'][2][1]);
        $this->assertPythonReads($file, $sizes);
    }

    public function testJoinedSheetsUseZip64WhenLarge(): void
    {
        $book = $this->book();
        (new ReflectionProperty(XlsxWriter::class, 'zip64From'))->setValue($book, 100);

        $sheet = $book->addSheet('S');

        for ($i = 1; $i <= 5_000; $i++) {
            $sheet->row([$i, 'row ' . $i]);
        }

        $book->addSheet('After')->row(['last']);

        $file = $this->save($book);
        $xml  = $this->checkedSheet($file);

        self::assertStringContainsString("PK\x06\x06", (string) file_get_contents($file), 'ZIP64 end of central directory');
        self::assertSame([['last']], $this->readBack($file)['After']);
        $this->assertPythonReads($file, ['xl/worksheets/sheet1.xml' => strlen($xml)]);
    }

    public function testEveryLevelJoinsCleanly(): void
    {
        foreach ([1, 6, 9] as $level) {
            $book  = $this->book($level);
            $sheet = $book->addSheet('S');

            for ($i = 1; $i <= 3_000; $i++) {
                $sheet->row([$i, new Cell($i / 7, Style::number(3)), 'Çağrı ' . $i]);
            }

            $file = $this->save($book, 'level' . $level . '.xlsx');
            $this->checkedSheet($file);
            self::assertSame([3_000, 'Çağrı 3000'], [$this->readBack($file)['S'][2_999][0], $this->readBack($file)['S'][2_999][2]], 'level ' . $level);
        }
    }

    /**
     * Regression guard: a deflate context takes about 256 KB, so one per
     * sheet made 500 small sheets cost about 130 MB.
     */
    public function testManySmallSheetsUseLittleMemory(): void
    {
        $book   = $this->book();
        $before = memory_get_usage();

        for ($i = 0; $i < 500; $i++) {
            $book->addSheet('S' . $i)->row([$i, 'Şube ' . $i, 1.5]);
        }

        $used = memory_get_usage() - $before;
        self::assertLessThan(10 * 1_048_576, $used, sprintf('500 sheets took %.1f MB', $used / 1_048_576));

        $file = $this->save($book);
        self::assertSame([[499, 'Şube 499', 1.5]], $this->readBack($file)['S499']);
    }

    /**
     * Large sheets written in turns share one deflate context: each sheet's
     * rows become several joined streams, and only one context is alive.
     */
    public function testInterleavedLargeSheetsShareOneContext(): void
    {
        $book   = $this->book();
        $sheets = [];
        $before = memory_get_usage();

        for ($s = 0; $s < 30; $s++) {
            $sheets[] = $book->addSheet('S' . $s);
        }

        for ($r = 1; $r <= 1_500; $r++) {
            foreach ($sheets as $s => $sheet) {
                $sheet->row([$r, 'Müşteri ' . ($r * 31 % 997), 'sheet ' . $s]);
            }
        }

        // 30 contexts would be about 7.5 MB; one context plus 30 buffers of
        // at most 64 KB stays well under that.
        $used = memory_get_usage() - $before;
        self::assertLessThan(4 * 1_048_576, $used, sprintf('30 large sheets took %.1f MB', $used / 1_048_576));

        foreach ($sheets as $sheet) {
            self::assertLessThan($this->rawBytes($sheet) / 4, $this->tempFileSize($sheet), 'rows are deflated');
        }

        $file   = $this->save($book);
        $sizes  = [];
        $values = $this->readBack($file);

        foreach ([1, 15, 30] as $index) {
            $sizes['xl/worksheets/sheet' . $index . '.xml'] = strlen($this->checkedSheet($file, $index));
            self::assertCount(1_500, $values['S' . ($index - 1)]);
            self::assertSame([1_500, 'Müşteri ' . (1_500 * 31 % 997), 'sheet ' . ($index - 1)], $values['S' . ($index - 1)][1_499]);
        }

        $this->assertPythonReads($file, $sizes);
    }
}
