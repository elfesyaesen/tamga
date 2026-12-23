<?php

declare(strict_types=1);

namespace Tamga\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tamga\XlsxReader;
use Tamga\Internal\ZipInput;
use ZipArchive;

final class ZipInputTest extends ReaderTestCase
{
    private const ROWS = 3_000;

    /** A workbook whose sheet is damaged near its end. */
    private function damaged(): string
    {
        $rows = '';

        for ($i = 1; $i <= self::ROWS; $i++) {
            $rows .= '<row r="' . $i . '"><c r="A' . $i . '"><v>' . $i . '</v></c></row>';
        }

        $file = $this->package($rows);
        $zip  = new ZipArchive();
        $zip->open($file);
        $zip->setCompressionName('xl/worksheets/sheet1.xml', ZipArchive::CM_STORE);
        $zip->close();

        $bytes = (string) file_get_contents($file);
        self::assertSame(1, substr_count($bytes, '<v>3000</v>'));
        file_put_contents($file, str_replace('<v>3000</v>', '<v>3001</v>', $bytes));

        return $file;
    }

    public function testDamageIsReportedAtTheEndOfTheLoop(): void
    {
        $seen = 0;

        try {
            foreach ($this->reader($this->damaged())->sheet()->rows() as $row) {
                $seen++;
            }

            self::fail('The damage went unnoticed.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('CRC mismatch', $e->getMessage());
        }

        self::assertGreaterThan(0, $seen);
    }

    public function testVerifyFindsDamageFirst(): void
    {
        $reader = $this->reader($this->damaged());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CRC mismatch');

        $reader->verify();
    }

    public function testLeavingTheLoopEarlyIsQuietAndClosesTheFile(): void
    {
        $file = $this->damaged();
        $rows = $this->reader($file)->sheet()->rows();

        foreach ($rows as $number => $row) {
            self::assertSame([1], $row);
            break;
        }

        unset($rows);

        // Windows refuses to delete a file that is still open.
        self::assertTrue(unlink($file));
    }

    /** @return iterable<string, array{int}> */
    public static function cuts(): iterable
    {
        foreach ([1, 10, 22, 200, 100_000] as $cut) {
            yield $cut . ' bytes' => [$cut];
        }
    }

    #[DataProvider('cuts')]
    public function testTruncatedFiles(int $cut): void
    {
        $file  = $this->damaged();
        $bytes = (string) file_get_contents($file);
        file_put_contents($file, substr($bytes, 0, max(0, strlen($bytes) - $cut)));

        $this->expectException(RuntimeException::class);

        new XlsxReader($file);
    }

    public function testNotAWorkbook(): void
    {
        $file = $this->work . '/x.xlsx';

        foreach ([
            ''                                          => 'Not an .xlsx file',
            'a;b;c'                                     => 'Not an .xlsx file',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 old file" => 'password-protected or in the old .xls format',
        ] as $content => $message) {
            file_put_contents($file, $content);

            try {
                new XlsxReader($file);
                self::fail('Accepted.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testMissingFile(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new XlsxReader($this->work . '/none.xlsx');
    }

    public function testChangedFileIsRefused(): void
    {
        $file   = $this->package('<row r="1"/>');
        $reader = $this->reader($file);
        file_put_contents($file, 'x', FILE_APPEND);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed');

        iterator_to_array($reader->sheet()->rows());
    }

    public function testEncryptedEntries(): void
    {
        $file = $this->work . '/secret.zip';
        $zip  = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE);
        $zip->addFromString('a.xml', 'secret');
        $zip->setEncryptionName('a.xml', ZipArchive::EM_AES_256, 'password');
        $zip->close();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('encrypted');

        (new ZipInput($file))->contents('a.xml', 1_000);
    }

    /** Patches the declared size of the only entry, in both headers. */
    private function withDeclaredSize(string $content, int $size): string
    {
        $file = $this->work . '/lie.zip';
        $zip  = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE);
        $zip->addFromString('a.xml', $content);
        $zip->close();

        $bytes     = (string) file_get_contents($file);
        $directory = strpos($bytes, "PK\x01\x02");
        self::assertIsInt($directory);
        file_put_contents($file, substr_replace($bytes, pack('V', $size), $directory + 24, 4));

        return $file;
    }

    public function testSizesAreEnforced(): void
    {
        foreach ([[50, 'larger than it declares'], [101, 'truncated'], [5_000, 'limit of 1000 bytes']] as [$size, $message]) {
            @unlink($this->work . '/lie.zip');
            $zip = new ZipInput($this->withDeclaredSize(str_repeat('a', 100), $size));

            try {
                $zip->contents('a.xml', 1_000);
                self::fail('Accepted size ' . $size);
            } catch (RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testBombsDoNotFillMemory(): void
    {
        $file = $this->withDeclaredSize(str_repeat('a', 100_000_000), 100_000_000);
        $zip  = new ZipInput($file);
        self::assertLessThan(200_000, (int) filesize($file));

        memory_reset_peak_usage();
        $before = memory_get_usage();

        foreach ($zip->read('a.xml', PHP_INT_MAX) as $piece) {
            self::assertLessThan(9_000_000, strlen($piece));
        }

        self::assertLessThan(24_000_000, memory_get_peak_usage() - $before);
    }

    public function testEndlessRowIsRefused(): void
    {
        $file = $this->package('<row r="1"><c r="A1" t="str"><v>' . str_repeat('a', 40_000_000) . '</v></c></row>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a row is too long');

        $this->read($file);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function floods(): iterable
    {
        $sheet = static fn (string $rows): array => ['xl/worksheets/sheet1.xml' => '<worksheet><sheetData>' . $rows . '</sheetData></worksheet>'];

        yield 'cells in a row' => [$sheet('<row r="1">' . str_repeat('<c r="A1"/>', 1_300_000) . '</row>'), 'too many cells'];
        yield 'cells without references' => [$sheet('<row r="1">' . str_repeat('<c/>', 3_000_000) . '</row>'), 'too many cells'];
        yield 'attributes' => [$sheet('<row r="1"' . str_repeat(' a=""', 20_000) . '/>'), 'Malformed XML'];
        yield 'styles' => [['xl/styles.xml' => '<styleSheet><cellXfs>' . str_repeat('<xf/>', 1_500_000) . '</cellXfs></styleSheet>'], 'too many cell styles'];
        yield 'tags' => [['xl/styles.xml' => '<styleSheet>' . str_repeat('<a/>', 2_100_000) . '</styleSheet>'], 'too many XML tags'];
        yield 'sheets' => [['xl/workbook.xml' => '<workbook><sheets>' . str_repeat('<sheet r:id="rId1"/>', 100_000) . '</sheets></workbook>'], 'too many sheets'];
        yield 'strings' => [['xl/sharedStrings.xml' => '<sst>' . str_repeat('<si/>', 3_000_000) . '<si></si></sst>'], ''];
    }

    /**
     * Files of a few KB that used to take up to 1 GB.
     *
     * @param array<string, string> $parts
     */
    #[DataProvider('floods')]
    public function testFloodsDoNotFillMemory(array $parts, string $message): void
    {
        $file = $this->package('<row r="1"><c r="A1" t="s"><v>0</v></c></row>', '', $parts);
        self::assertLessThan(150_000, (int) filesize($file));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $error  = '';

        try {
            $this->read($file);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        $message === '' ? self::assertSame('', $error) : self::assertStringContainsString($message, $error);
        self::assertLessThan(80 * 1_048_576, memory_get_peak_usage() - $before);
    }

    public function testWidestRowIsRead(): void
    {
        $file = $this->package('<row r="1">' . str_repeat('<c><v>1</v></c>', 16_384) . '</row>');

        self::assertCount(16_384, $this->read($file)[1]);
    }

    public function testMaxTotalBytes(): void
    {
        $file = $this->package('', parts: ['a.xml' => str_repeat('a', 6_000), 'b.xml' => str_repeat('b', 6_000)]);
        new XlsxReader($file, maxTotalBytes: 20_000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expands to more than the limit of 11000 bytes');

        new XlsxReader($file, maxTotalBytes: 11_000);
    }

    public function testUnsupportedCompression(): void
    {
        $file  = $this->withDeclaredSize('content', 7);
        $bytes = (string) file_get_contents($file);
        $at    = strpos($bytes, "PK\x01\x02");
        self::assertIsInt($at);
        file_put_contents($file, substr_replace($bytes, "\x0C\0", $at + 10, 2));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported compression method 12');

        (new ZipInput($file))->contents('a.xml', 1_000);
    }

    public function testExternalAndEscapingRelationships(): void
    {
        $rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet';
        $rels = static fn (string $target): array => ['xl/_rels/workbook.xml.rels' => '<Relationships><Relationship Id="rId1" Type="' . $rel . '" ' . $target . '/></Relationships>'];

        // `..` cannot leave the package: this is the part /xl/worksheets/sheet1.xml.
        self::assertSame([1 => []], $this->read($this->package('<row r="1"/>', parts: $rels('Target="../../../xl/worksheets/sheet1.xml"'))));

        foreach (['Target="file:///etc/passwd" TargetMode="External"' => 'missing', 'Target="../../etc/passwd"' => 'missing part etc/passwd'] as $target => $message) {
            try {
                $this->read($this->package('', parts: $rels($target)));
                self::fail('Accepted: ' . $target);
            } catch (RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testMaxPartBytes(): void
    {
        $file   = $this->package('<row r="1"><c r="A1" t="str"><v>' . str_repeat('a', 5_000) . '</v></c></row>');
        $reader = new XlsxReader($file, maxPartBytes: 1_000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('limit of 1000 bytes');

        iterator_to_array($reader->sheet()->rows());
    }

    public function testCommentThatLooksLikeTheEndOfTheArchive(): void
    {
        $file = $this->package('<row r="1"/>');
        $zip  = new ZipArchive();
        $zip->open($file);
        $zip->setArchiveComment('hello PK' . "\x05\x06" . ' world, long enough to look like a record');
        $zip->close();

        self::assertSame([1 => []], $this->read($file));
    }

    public function testDuplicateNamesAreRefused(): void
    {
        $file = $this->package('', parts: ['aa.xml' => '1', 'ab.xml' => '2']);
        file_put_contents($file, str_replace('ab.xml', 'AA.xml', (string) file_get_contents($file)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('occurs twice');

        new XlsxReader($file);
    }
}
