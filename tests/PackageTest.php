<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DOMElement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxWriter;

/**
 * Package integrity: every part is well-formed, relationships are
 * consistent, the ZIP passes libzip's consistency check at every compression
 * level, and an independent reader opens the file.
 */
final class PackageTest extends TestCase
{
    private function sample(int $compression = 6): string
    {
        $book = $this->book($compression);

        $book->addSheet('Summary')
            ->row(['Fund', 'Price', 'Return'], Style::bold())
            ->row(['ABC', new Cell(5.22452, Style::number(6)), new Cell(0.0715, Style::percent(2))])
            ->freeze(1)
            ->autoFilter();

        $book->addSheet('Detail')->row(['x', 1, true]);
        $book->addSheet('Empty');

        return $this->save($book);
    }

    public function testContentTypesComesFirst(): void
    {
        $entries = $this->entries($this->sample());

        self::assertSame('[Content_Types].xml', $entries[0]);
        self::assertSame([
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/styles.xml',
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/sheet2.xml',
            'xl/worksheets/sheet3.xml',
        ], $entries);
    }

    /** @return iterable<string, array{int}> */
    public static function levels(): iterable
    {
        yield 'stored (0)'  => [0];
        yield 'fastest (1)' => [1];
        yield 'default (6)' => [6];
        yield 'smallest (9)' => [9];
    }

    #[DataProvider('levels')]
    public function testEveryCompressionLevelProducesAValidFile(int $level): void
    {
        $file = $this->sample($level);

        foreach ($this->entries($file) as $entry) {
            $this->xpath($this->part($file, $entry));
        }

        self::assertSame([['x', 1, true]], $this->readBack($file)['Detail']);
    }

    public function testCompressionLevelsTradeSizeForSpeed(): void
    {
        $sizes = [];

        foreach ([0, 1, 9] as $level) {
            $book  = $this->book($level);
            $sheet = $book->addSheet('S');

            for ($i = 0; $i < 2000; $i++) {
                $sheet->row([$i, 'row ' . $i, $i * 1.5]);
            }

            $sizes[$level] = (int) filesize($this->save($book, "level-$level.xlsx"));
        }

        self::assertGreaterThan($sizes[1], $sizes[0]);
        self::assertGreaterThanOrEqual($sizes[9], $sizes[1]);
    }

    public function testInvalidCompressionLevelRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->book(10);
    }

    public function testRelationshipsPointAtExistingParts(): void
    {
        $file    = $this->sample();
        $entries = $this->entries($file);

        $types = $this->part($file, '[Content_Types].xml');

        foreach ($entries as $entry) {
            if (str_starts_with($entry, 'xl/') && str_ends_with($entry, '.xml')) {
                self::assertStringContainsString('PartName="/' . $entry . '"', $types, 'no content type for ' . $entry);
            }
        }

        $rels = $this->part($file, 'xl/_rels/workbook.xml.rels');
        preg_match_all('/Id="(rId\d+)"[^>]*Target="([^"]+)"/', $rels, $m, PREG_SET_ORDER);

        $targets = [];

        foreach ($m as [, $id, $target]) {
            self::assertContains('xl/' . $target, $entries);
            $targets[$id] = $target;
        }

        $workbook = $this->xpath($this->part($file, 'xl/workbook.xml'));

        foreach ($workbook->query('//m:sheet') ?: [] as $sheet) {
            self::assertInstanceOf(DOMElement::class, $sheet);
            $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            self::assertArrayHasKey($rid, $targets);
            self::assertStringStartsWith('worksheets/', $targets[$rid]);
        }
    }

    public function testStyleIndexesAreInRange(): void
    {
        $file   = $this->sample();
        $styles = $this->xpath($this->part($file, 'xl/styles.xml'));
        $count  = (int) $this->first($styles, '//m:cellXfs')->getAttribute('count');

        self::assertSame($count, $this->nodeCount($styles, '//m:cellXfs/m:xf'));

        for ($i = 1; $i <= 3; $i++) {
            foreach ($this->sheetXml($file, $i)->query('//m:c[@s]') ?: [] as $cell) {
                self::assertInstanceOf(DOMElement::class, $cell);
                self::assertLessThan($count, (int) $cell->getAttribute('s'));
            }
        }

        foreach ($styles->query('//m:numFmt') ?: [] as $fmt) {
            self::assertInstanceOf(DOMElement::class, $fmt);
            self::assertGreaterThanOrEqual(164, (int) $fmt->getAttribute('numFmtId'));
        }
    }

    public function testIndependentReaderOpensFile(): void
    {
        $sheets = $this->readBack($this->sample());

        self::assertSame(['Summary', 'Detail', 'Empty'], array_keys($sheets));
        self::assertSame([['Fund', 'Price', 'Return'], ['ABC', 5.22452, 0.0715]], $sheets['Summary']);
        self::assertSame([['x', 1, true]], $sheets['Detail']);
        self::assertSame([], $sheets['Empty']);
    }

    public function testManySheetsKeepConsistentIds(): void
    {
        $book = $this->book();

        for ($i = 1; $i <= 12; $i++) {
            $book->addSheet('S' . $i)->row([$i]);
        }

        $sheets = $this->readBack($this->save($book));

        self::assertCount(12, $sheets);
        self::assertSame([[12]], $sheets['S12']);
    }

    /**
     * When LibreOffice is installed (as in CI), the file is opened by a real
     * office suite and converted to CSV, cells as shown. Skipped otherwise.
     */
    public function testOpensInLibreOffice(): void
    {
        $book = $this->book();
        $book->addSheet('S')
            ->row(['Fund', 'Price', 'Total', 'Code'])
            ->row(['ABC', new Cell(5.22452, Style::number(6)), new Cell(1234.5, Style::format('#,##0.00 "₺"')), new Cell(42, Style::format('00000'))]);

        $csv = $this->libreOfficeCsv($this->save($book));

        self::assertStringContainsString('ABC,5.224520', $csv, 'The number format (6 decimals) was not applied.');
        self::assertStringContainsString('1,234.50 ₺', $csv, 'The custom currency format was not applied.');
        self::assertStringContainsString('00042', $csv, 'The custom leading-zeros format was not applied.');
    }

    /**
     * A workbook written entirely as ZIP64. ZIP64 normally starts at 4 GiB;
     * here the threshold is 1 byte, so every entry, offset and the directory
     * use it.
     */
    private function zip64Book(): XlsxWriter
    {
        $book = $this->book();
        (new ReflectionProperty(XlsxWriter::class, 'zip64From'))->setValue($book, 1);

        $book->addSheet('First')->row(['Fund', 'Price'])->row(['ABC', new Cell(5.22452, Style::number(6))]);
        $book->addSheet('Second')->row(['Ş', 'line one' . "\n" . 'line two', true]);

        return $book;
    }

    public function testZip64WorkbookIsReadable(): void
    {
        $file  = $this->save($this->zip64Book());
        $bytes = (string) file_get_contents($file);

        self::assertStringContainsString("PK\x06\x06", $bytes, 'ZIP64 end of central directory record');
        self::assertSame(7, $this->zip($file)->numFiles, 'libzip consistency check');
        self::assertSame(
            ['First' => [['Fund', 'Price'], ['ABC', 5.22452]], 'Second' => [['Ş', "line one\nline two", true]]],
            $this->readBack($file),
        );
    }

    public function testZip64WorkbookOpensInLibreOffice(): void
    {
        $csv = $this->libreOfficeCsv($this->save($this->zip64Book()));

        self::assertStringContainsString('ABC,5.224520', $csv);
    }

    /**
     * Converts the first sheet of `$file` to CSV with LibreOffice; skips the
     * test when LibreOffice is not installed (CI installs it).
     *
     * The CSV filter options ask LibreOffice to write cells as they are shown
     * (option 9), in en-US (option 6, language 1033), so that the CSV proves
     * the number format was applied: without them it writes raw values.
     */
    private function libreOfficeCsv(string $file): string
    {
        $soffice = self::findSoffice();

        if ($soffice === null) {
            self::markTestSkipped('LibreOffice (soffice) not found.');
        }

        $dir     = dirname($file);
        $profile = 'file:///' . ltrim(str_replace('\\', '/', $this->work . '/lo-profile'), '/');
        $filter  = 'csv:Text - txt - csv (StarCalc):44,34,76,1,,1033,false,false,true';
        $command = escapeshellarg($soffice) . ' -env:UserInstallation=' . escapeshellarg($profile)
            . ' --headless --convert-to ' . escapeshellarg($filter)
            . ' --outdir ' . escapeshellarg($dir) . ' ' . escapeshellarg($file) . ' 2>&1';

        exec($command, $output, $code);

        self::assertSame(0, $code, implode("\n", $output));

        $csv = $dir . '/' . pathinfo($file, PATHINFO_FILENAME) . '.csv';
        self::assertFileExists($csv, 'LibreOffice did not convert the file: ' . implode("\n", $output));

        return (string) file_get_contents($csv);
    }

    private static function findSoffice(): ?string
    {
        $candidates = [
            'C:/Program Files/LibreOffice/program/soffice.exe',
            'C:/Program Files (x86)/LibreOffice/program/soffice.exe',
            '/usr/bin/soffice',
            '/usr/bin/libreoffice',
            '/usr/local/bin/soffice',
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
