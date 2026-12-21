<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Tamga\XlsxWriter;
use ZipArchive;

/**
 * Every test runs in its own directory:
 *   {work}/tmp  → the writer's temporary files (must be EMPTY at the end)
 *   {work}/out  → generated .xlsx files
 */
abstract class TestCase extends BaseTestCase
{
    protected const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    protected string $work;

    /** @var non-empty-string */
    protected string $tmp;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tamga-test-' . bin2hex(random_bytes(6));
        $this->tmp  = $this->work . DIRECTORY_SEPARATOR . 'tmp';

        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->work);
    }

    protected function book(int $compression = XlsxWriter::DEFAULT_COMPRESSION): XlsxWriter
    {
        return new XlsxWriter($this->tmp, $compression);
    }

    protected function out(string $name = 'book.xlsx'): string
    {
        return $this->work . DIRECTORY_SEPARATOR . 'out' . DIRECTORY_SEPARATOR . $name;
    }

    protected function save(XlsxWriter $book, string $name = 'book.xlsx'): string
    {
        $path = $this->out($name);
        $book->save($path);

        return $path;
    }

    /** @return list<string> files left in the temporary directory */
    protected function leftovers(): array
    {
        return array_values(array_diff(scandir($this->tmp) ?: [], ['.', '..']));
    }

    /** Opens with libzip's consistency check (central directory, local headers, CRCs). */
    protected function zip(string $file): ZipArchive
    {
        $zip    = new ZipArchive();
        $result = $zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS);

        self::assertTrue($result === true, 'Not a consistent ZIP archive (' . var_export($result, true) . '): ' . $file);

        return $zip;
    }

    protected function part(string $file, string $name): string
    {
        $zip     = $this->zip($file);
        $content = $zip->getFromName($name);
        $zip->close();

        self::assertIsString($content, 'Missing part: ' . $name);

        return $content;
    }

    /** @return list<string> */
    protected function entries(string $file): array
    {
        $zip   = $this->zip($file);
        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }

        $zip->close();

        return $names;
    }

    protected function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument();
        self::assertTrue($doc->loadXML($xml), 'XML is not well-formed');

        $xp = new DOMXPath($doc);
        $xp->registerNamespace('m', self::NS);
        $xp->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        return $xp;
    }

    protected function sheetXml(string $file, int $index = 1): DOMXPath
    {
        return $this->xpath($this->part($file, 'xl/worksheets/sheet' . $index . '.xml'));
    }

    protected function nodeCount(DOMXPath $xp, string $query): int
    {
        $nodes = $xp->query($query);
        self::assertNotFalse($nodes, 'Invalid XPath: ' . $query);

        return $nodes->length;
    }

    protected function cell(DOMXPath $sheet, string $ref): ?DOMElement
    {
        $nodes = $sheet->query('//m:c[@r="' . $ref . '"]');
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    protected function mustCell(DOMXPath $sheet, string $ref): DOMElement
    {
        $cell = $this->cell($sheet, $ref);
        self::assertNotNull($cell, 'No cell at ' . $ref);

        return $cell;
    }

    protected function first(DOMXPath $xp, string $query): DOMElement
    {
        $nodes = $xp->query($query);
        self::assertNotFalse($nodes, 'Invalid XPath: ' . $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, 'Not found: ' . $query);

        return $node;
    }

    /** `numFmtId` of the `cellXfs` entry the cell's `s` attribute points at. */
    protected function numFmtIdOf(string $file, DOMElement $cell): int
    {
        $styles = $this->xpath($this->part($file, 'xl/styles.xml'));
        $index  = (int) ($cell->getAttribute('s') ?: '0');

        return (int) $this->first($styles, '//m:cellXfs/m:xf[' . ($index + 1) . ']')->getAttribute('numFmtId');
    }

    /** Custom format code of the cell; null for General and built-in formats. */
    protected function formatOf(string $file, DOMElement $cell): ?string
    {
        $id = $this->numFmtIdOf($file, $cell);

        if ($id < 164) {
            return null;
        }

        $styles = $this->xpath($this->part($file, 'xl/styles.xml'));

        return $this->first($styles, '//m:numFmt[@numFmtId="' . $id . '"]')->getAttribute('formatCode');
    }

    protected function isBold(string $file, DOMElement $cell): bool
    {
        $styles = $this->xpath($this->part($file, 'xl/styles.xml'));
        $index  = (int) ($cell->getAttribute('s') ?: '0');
        $fontId = (int) $this->first($styles, '//m:cellXfs/m:xf[' . ($index + 1) . ']')->getAttribute('fontId');

        return $this->nodeCount($styles, '//m:fonts/m:font[' . ($fontId + 1) . ']/m:b') > 0;
    }

    /**
     * Reads the file back with an independent reader (OpenSpout 4 or 5).
     *
     * @return array<string, list<list<mixed>>> sheet name → rows
     */
    protected function readBack(string $file): array
    {
        $reader = new Reader();
        $reader->open($file);

        $out = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];

            foreach ($sheet->getRowIterator() as $row) {
                // OpenSpout 4 returns a list, 5 a column-indexed array: normalise.
                $cells = [];

                foreach ($row->toArray() as $value) {
                    $cells[] = $value;
                }

                $rows[] = $cells;
            }

            $out[$sheet->getName()] = $rows;
        }

        $reader->close();

        return $out;
    }

    /**
     * Second, independent reader: Python's zipfile, with CRC checks. Skipped
     * when Python is not installed.
     *
     * @param array<string, int> $sizes entry → uncompressed size
     */
    protected function assertPythonReads(string $file, array $sizes): void
    {
        $python = null;

        foreach (['python3', 'python'] as $candidate) {
            exec($candidate . ' --version 2>&1', $out, $code);

            if ($code === 0) {
                $python = $candidate;
                break;
            }
        }

        if ($python === null) {
            return;
        }

        // No double quotes: Windows' escapeshellarg() would turn them into spaces.
        $script = 'import json, sys, zipfile; z = zipfile.ZipFile(sys.argv[1]); '
            . 'print(json.dumps(dict(bad=z.testzip(), sizes={i.filename: i.file_size for i in z.infolist()})))';

        exec($python . ' -c ' . escapeshellarg($script) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        $result = json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertNull($result['bad'], 'Python found a bad CRC');
        self::assertIsArray($result['sizes']);

        foreach ($sizes as $name => $size) {
            self::assertSame($size, $result['sizes'][$name] ?? null, 'Python: size of ' . $name);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? self::removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
