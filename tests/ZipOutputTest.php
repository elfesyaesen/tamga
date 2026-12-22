<?php

declare(strict_types=1);

namespace Tamga\Tests;

use LogicException;
use OverflowException;
use Tamga\Internal\ZipOutput;

final class ZipOutputTest extends TestCase
{
    /** @return resource */
    private function memory()
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        return $stream;
    }

    private function archive(callable $build, int $level, int $zip64From = ZipOutput::LIMIT): string
    {
        $stream = $this->memory();
        $zip    = new ZipOutput($stream, $level, $zip64From);

        $build($zip);
        $zip->finish();

        rewind($stream);
        $bytes = (string) stream_get_contents($stream);
        fclose($stream);

        if (!is_dir(dirname($this->out()))) {
            mkdir(dirname($this->out()), 0777, true);
        }

        file_put_contents($this->out('archive.zip'), $bytes);

        return $this->out('archive.zip');
    }

    public function testStreamedAndStringEntriesRoundTrip(): void
    {
        $payload = str_repeat("line with ŞĞÜ 😀 and numbers 12345\n", 50_000);

        foreach ([0, 1, 9] as $level) {
            $file = $this->archive(static function (ZipOutput $zip) use ($payload, $level): void {
                $zip->addString('a.txt', 'small');

                if ($level === 0) {
                    $zip->begin('big.txt', crc32($payload), strlen($payload));
                } else {
                    $zip->begin('big.txt');
                }

                foreach (str_split($payload, 7_919) as $chunk) {
                    $zip->write($chunk);
                }

                $zip->end();
                $zip->addString('empty.txt', '');
            }, $level);

            self::assertSame('small', $this->part($file, 'a.txt'));
            self::assertSame($payload, $this->part($file, 'big.txt'), 'level ' . $level);
            self::assertSame('', $this->part($file, 'empty.txt'));
        }
    }

    /**
     * ZIP64 is exercised with a low threshold: every size and offset from
     * 100 bytes on is written the ZIP64 way, exactly as it would be from
     * 4 GiB on.
     */
    public function testZip64EntriesOffsetsAndDirectory(): void
    {
        $payload = str_repeat("row with ŞĞÜ 😀 12345\n", 20_000);

        foreach ([0, 1, 9] as $level) {
            $file = $this->archive(static function (ZipOutput $zip) use ($payload, $level): void {
                $zip->addString('a.txt', 'small');   // plain entry at offset 0

                // Announced as large: ZIP64 local header (and descriptor).
                $zip->begin('big.txt', $level === 0 ? crc32($payload) : null, strlen($payload));

                foreach (str_split($payload, 7_919) as $chunk) {
                    $zip->write($chunk);
                }

                $zip->end();
                $zip->addString('late.txt', 'after the big one');   // offset needs ZIP64
            }, $level, 100);

            self::assertSame('small', $this->part($file, 'a.txt'));
            self::assertSame($payload, $this->part($file, 'big.txt'), 'level ' . $level);
            self::assertSame('after the big one', $this->part($file, 'late.txt'));

            $bytes = (string) file_get_contents($file);
            self::assertStringContainsString("PK\x06\x06", $bytes, 'ZIP64 end of central directory record');
            self::assertStringContainsString("PK\x06\x07", $bytes, 'ZIP64 end of central directory locator');

            $this->assertPythonReads($file, ['a.txt' => 5, 'big.txt' => strlen($payload), 'late.txt' => 17]);
        }
    }

    public function testManyEntriesUseZip64Count(): void
    {
        $file = $this->archive(static function (ZipOutput $zip): void {
            for ($i = 0; $i < 30; $i++) {
                $zip->addString('f' . $i . '.txt', 'x');
            }
        }, 6, 20);

        self::assertSame(30, $this->zip($file)->numFiles);
        self::assertStringContainsString("PK\x06\x06", (string) file_get_contents($file));
        $this->assertPythonReads($file, ['f0.txt' => 1, 'f29.txt' => 1]);
    }

    public function testSmallArchivesStayPlainZip(): void
    {
        $file = $this->archive(static function (ZipOutput $zip): void {
            $zip->addString('a.txt', 'small');
            $zip->begin('b.txt', null, 3);
            $zip->write('abc');
            $zip->end();
        }, 6);

        $bytes = (string) file_get_contents($file);

        self::assertStringNotContainsString("PK\x06\x06", $bytes);
        self::assertStringNotContainsString("PK\x06\x07", $bytes);
        self::assertStringNotContainsString(pack('vv', 0x0001, 16), $bytes, 'no ZIP64 extra field');
        self::assertSame('abc', $this->part($file, 'b.txt'));
    }

    public function testUnannouncedLargeEntryIsRefused(): void
    {
        $zip = new ZipOutput($this->memory(), 6, 100);
        $zip->begin('big.txt');   // size not given: written as a plain entry

        $this->expectException(OverflowException::class);
        $this->expectExceptionMessage('without being announced as large');

        $zip->write(str_repeat('x', 200));
    }

    public function testStoredEntryNeedsCrcAndSize(): void
    {
        $zip = new ZipOutput($this->memory(), 0);

        $this->expectException(LogicException::class);
        $zip->begin('x');
    }

    public function testStoredEntryMustMatchAnnouncedSize(): void
    {
        $zip = new ZipOutput($this->memory(), 0);
        $zip->begin('x', crc32('abc'), 3);
        $zip->write('ab');

        $this->expectException(LogicException::class);
        $zip->end();
    }

    public function testWriteWithoutOpenEntryFails(): void
    {
        $this->expectException(LogicException::class);
        (new ZipOutput($this->memory(), 6))->write('x');
    }

    public function testFinishWithOpenEntryFails(): void
    {
        $zip = new ZipOutput($this->memory(), 6);
        $zip->begin('x');

        $this->expectException(LogicException::class);
        $zip->finish();
    }

    public function testCrcCombineMatchesCrcOfJoinedData(): void
    {
        $cases = [
            ['', ''],
            ['a', ''],
            ['', 'b'],
            ['abc', 'defgh'],
            [str_repeat('x', 1_000), random_bytes(12_345)],
            [random_bytes(7), random_bytes(1_048_576 + 3)],
        ];

        foreach ($cases as [$a, $b]) {
            self::assertSame(crc32($a . $b), ZipOutput::crcCombine(crc32($a), crc32($b), strlen($b)), strlen($a) . ' + ' . strlen($b));
        }
    }

    /**
     * Three deflate streams (sync flush, sync flush, finish) joined into one
     * entry, as sheets are written: readers see one valid entry.
     */
    public function testEntryDeflatedInAdvanceIsCopiedAsIs(): void
    {
        $parts = ['<head>', str_repeat("row with ŞĞÜ 😀 12345\n", 20_000), '<foot>'];

        foreach ([ZipOutput::LIMIT, 100] as $zip64From) {
            $file = $this->archive(static function (ZipOutput $zip) use ($parts): void {
                $streams = [];
                $crc     = 0;
                $size    = 0;

                foreach ($parts as $i => $part) {
                    $context = deflate_init(ZLIB_ENCODING_RAW, ['level' => 1]);
                    self::assertNotFalse($context);
                    $stream = deflate_add($context, $part, $i === 2 ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                    self::assertIsString($stream);
                    $streams[] = $stream;
                    $crc       = $i === 0 ? crc32($part) : ZipOutput::crcCombine($crc, crc32($part), strlen($part));
                    $size     += strlen($part);
                }

                $zip->addString('a.txt', 'small');
                $zip->beginCompressed('joined.txt', $crc, $size, strlen(implode('', $streams)));

                foreach ($streams as $stream) {
                    $zip->write($stream);
                }

                $zip->end();
                $zip->addString('late.txt', 'after');
            }, 1, $zip64From);

            self::assertSame(implode('', $parts), $this->part($file, 'joined.txt'));
            self::assertSame('after', $this->part($file, 'late.txt'));
            $this->assertPythonReads($file, ['joined.txt' => strlen(implode('', $parts)), 'late.txt' => 5]);
        }
    }

    public function testEntryDeflatedInAdvanceMustMatchAnnouncedSize(): void
    {
        $zip = new ZipOutput($this->memory(), 1);
        $zip->beginCompressed('x', crc32('abc'), 3, 10);
        $zip->write('short');

        $this->expectException(LogicException::class);
        $zip->end();
    }

    public function testStoredArchiveRefusesDeflatedEntry(): void
    {
        $this->expectException(LogicException::class);
        (new ZipOutput($this->memory(), 0))->beginCompressed('x', 0, 0, 0);
    }
}
