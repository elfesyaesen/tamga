<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;
use ReflectionProperty;
use Tamga\CellError;
use Tamga\XlsxReader;
use Tamga\Internal\ZipInput;
use ZipArchive;

/**
 * Builds .xlsx packages from raw XML, for what Tamga's own writer never writes.
 */
abstract class ReaderTestCase extends TestCase
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    /**
     * @param array<string, string> $parts replaces or adds parts
     */
    protected function package(string $sheetData, ?string $strings = null, array $parts = [], string $workbookPr = ''): string
    {
        $ns   = 'xmlns="' . self::NS . '"';
        $rels = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        $parts += [
            '_rels/.rels'     => $rels . '<Relationship Id="rId1" Type="' . self::REL . 'officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook ' . $ns . ' xmlns:r="' . rtrim(self::REL, '/') . '">' . $workbookPr
                . '<sheets><sheet name="Data" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $rels
                . '<Relationship Id="rId1" Type="' . self::REL . 'worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="' . self::REL . 'styles" Target="/xl/styles.xml"/>'
                . ($strings === null ? '' : '<Relationship Id="rId3" Type="' . self::REL . 'sharedStrings" Target="sharedStrings.xml"/>')
                . '</Relationships>',
            // Styles: 0 General, 1 date, 2 date + time, 3 elapsed time, 4 number.
            'xl/styles.xml' => '<styleSheet ' . $ns . '><numFmts count="1"><numFmt numFmtId="164" formatCode="[h]:mm"/></numFmts>'
                . '<cellStyleXfs><xf numFmtId="14"/></cellStyleXfs>'
                . '<cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="22"/><xf numFmtId="164"/><xf numFmtId="4"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?>' . "\r\n" . '<worksheet ' . $ns . '><sheetData>' . $sheetData . '</sheetData></worksheet>',
        ];

        if ($strings !== null) {
            $parts += ['xl/sharedStrings.xml' => '<sst ' . $ns . '>' . $strings . '</sst>'];
        }

        $file = $this->work . DIRECTORY_SEPARATOR . 'package-' . bin2hex(random_bytes(4)) . '.xlsx';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($file, ZipArchive::CREATE));

        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $file;
    }

    protected function reader(string $file, int $stringMemory = XlsxReader::DEFAULT_STRING_MEMORY, ?int $chunk = null): XlsxReader
    {
        $reader = new XlsxReader($file, $this->tmp, stringMemory: $stringMemory);

        if ($chunk !== null) {
            $zip = (new ReflectionProperty(XlsxReader::class, 'zip'))->getValue($reader);
            self::assertInstanceOf(ZipInput::class, $zip);
            (new ReflectionProperty(ZipInput::class, 'chunk'))->setValue($zip, $chunk);
        }

        return $reader;
    }

    /** @return array<int, list<string|int|float|bool|DateTimeImmutable|CellError|null>> */
    protected function read(string $file, ?int $chunk = null): array
    {
        return iterator_to_array($this->reader($file, chunk: $chunk)->sheet()->rows());
    }

    /** Dates as text, so that `assertSame` can compare rows. */
    protected static function plain(mixed $value): mixed
    {
        return match (true) {
            is_array($value)                    => array_map(self::plain(...), $value),
            $value instanceof DateTimeImmutable => $value->format('Y-m-d H:i:s.v'),
            $value instanceof CellError         => 'error ' . $value->code,
            default                             => $value,
        };
    }
}
