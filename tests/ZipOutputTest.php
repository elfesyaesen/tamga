<?php

declare(strict_types=1);

namespace Tamga\Tests;

use LogicException;
use OverflowException;
use Tamga\ZipOutput;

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

    /**
     * Second, independent reader: Python's zipfile, with CRC checks. Skipped
     * when Python is not installed.
     *
     * @param array<string, int> $sizes entry → uncompressed size
     */
    private function assertPythonReads(string $file, array $sizes): void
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
}
