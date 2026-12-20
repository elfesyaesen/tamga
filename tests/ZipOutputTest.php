<?php

declare(strict_types=1);

namespace Tamga\Tests;

use LogicException;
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

    private function archive(callable $build, int $level): string
    {
        $stream = $this->memory();
        $zip    = new ZipOutput($stream, $level);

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
