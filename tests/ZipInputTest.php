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
        $file = $this->package('<row r="1"><c r="A1" t="str"><v>' . str_repeat('a', 80_000_000) . '</v></c></row>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a row is too long');

        $this->read($file);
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
