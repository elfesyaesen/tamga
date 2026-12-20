<?php

declare(strict_types=1);

namespace Tamga\Tests;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tamga\XlsxWriter;

final class LifecycleTest extends TestCase
{
    public function testSecondSaveFailsWithLogicException(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['a']);
        $this->save($book);

        self::assertTrue($book->isClosed());

        // Old bug: TypeError (fclose on a closed resource).
        $this->expectException(LogicException::class);
        $book->save($this->out('second.xlsx'));
    }

    public function testRowAfterSaveFails(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('S');
        $this->save($book);

        $this->expectException(LogicException::class);
        $sheet->row(['late']);
    }

    public function testAddSheetAfterSaveFails(): void
    {
        $book = $this->book();
        $book->addSheet('S');
        $this->save($book);

        $this->expectException(LogicException::class);
        $book->addSheet('T');
    }

    public function testEmptyBookCanStillBeFixed(): void
    {
        $book = $this->book();

        try {
            $book->save($this->out());
            self::fail('A workbook without sheets must not be saved');
        } catch (LogicException) {
            self::assertFalse($book->isClosed(), 'adding a sheet and retrying must be possible');
        }

        $book->addSheet('S')->row(['a']);
        $book->save($this->out());

        self::assertFileExists($this->out());
    }

    public function testTempFilesRemovedAfterSave(): void
    {
        $book = $this->book();
        $book->addSheet('A')->row(['1']);
        $book->addSheet('B')->row(['2']);

        self::assertCount(2, $this->leftovers(), 'one row file per sheet');

        $this->save($book);

        self::assertSame([], $this->leftovers());
        self::assertSame(['book.xlsx'], array_values(array_diff(scandir(dirname($this->out())) ?: [], ['.', '..'])));
    }

    public function testTempFilesRemovedWhenBookIsAbandoned(): void
    {
        $book = $this->book();
        $book->addSheet('A')->row(['1']);

        self::assertCount(1, $this->leftovers());

        unset($book);
        gc_collect_cycles();

        self::assertSame([], $this->leftovers());
    }

    public function testHeldSheetSurvivesItsWorkbookObject(): void
    {
        $sheet = $this->book()->addSheet('S');

        // The workbook object is gone; the sheet must not have been closed by it.
        $sheet->row(['still writable']);

        self::assertSame(1, $sheet->rowCount());
    }

    public function testTempFilesRemovedWhenSaveFails(): void
    {
        $book = $this->book();
        $book->addSheet('A')->row(['1']);

        // The target is a directory: the final rename fails.
        $target = $this->out('target-dir');
        mkdir($target, 0777, true);
        file_put_contents($target . '/content.txt', 'x');

        try {
            $book->save($target);
            self::fail('A directory must not be overwritten');
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->leftovers());
        self::assertSame(['target-dir'], array_values(array_diff(scandir(dirname($target)) ?: [], ['.', '..'])), 'no half-written file may remain');
        self::assertTrue($book->isClosed());
    }

    public function testOverwritesExistingFile(): void
    {
        mkdir(dirname($this->out()), 0777, true);
        file_put_contents($this->out(), 'old content');

        $book = $this->book();
        $book->addSheet('S')->row(['new']);
        $this->save($book);

        self::assertSame([['new']], $this->readBack($this->out())['S']);
    }

    public function testSavedFileHasTheUsualPermissions(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file permissions do not apply on Windows.');
        }

        $old = umask(0022);

        try {
            $book = $this->book();
            $book->addSheet('S')->row(['a']);
            $this->save($book);

            // Not tempnam's 0600: a web server running as another user must
            // be able to read the file.
            self::assertSame(0644, fileperms($this->out()) & 0777);

            umask(0002);
            $book = $this->book();
            $book->addSheet('S')->row(['b']);
            $this->save($book);   // replaces the existing file

            self::assertSame(0664, fileperms($this->out()) & 0777);
        } finally {
            umask($old);
        }
    }

    public function testCreatesMissingDirectories(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['a']);
        $book->save($this->out('sub/dir/book.xlsx'));

        self::assertFileExists($this->out('sub/dir/book.xlsx'));
    }

    public function testWriteToStreamsWithoutTemporaryArchive(): void
    {
        $book = $this->book();
        $book->addSheet('S')->row(['stream', 1]);

        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);

        $book->writeTo($stream);
        rewind($stream);

        $bytes = (string) stream_get_contents($stream);
        fclose($stream);

        self::assertStringStartsWith("PK\x03\x04", $bytes);
        self::assertSame([], $this->leftovers());

        mkdir(dirname($this->out()), 0777, true);
        file_put_contents($this->out(), $bytes);

        self::assertSame([['stream', 1]], $this->readBack($this->out())['S']);
    }

    public function testWriteToRejectsClosedStream(): void
    {
        $book = $this->book();
        $book->addSheet('S');

        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fclose($stream);

        $this->expectException(InvalidArgumentException::class);
        $book->writeTo($stream);
    }

    public function testRejectsUnwritableTempDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new XlsxWriter($this->work . '/missing');
    }
}
