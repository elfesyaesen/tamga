<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DomainException;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use RuntimeException;
use Tamga\Exception\FileAccessException;
use Tamga\Exception\ImportException;
use Tamga\Exception\InvalidFileException;
use Tamga\Exception\InvalidStateException;
use Tamga\Exception\InvalidValueException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\TamgaException;
use Tamga\Exception\UnsupportedFileException;
use Tamga\Import;
use Tamga\Style;
use Tamga\XlsxReader;
use Throwable;
use UnexpectedValueException;

final class ExceptionTest extends ReaderTestCase
{
    /** Code that caught PHP's own exceptions before 0.8 must keep working. */
    public function testParentsStayTheSame(): void
    {
        foreach ([
            InvalidValueException::class    => InvalidArgumentException::class,
            InvalidStateException::class    => LogicException::class,
            FileAccessException::class      => RuntimeException::class,
            InvalidFileException::class     => RuntimeException::class,
            UnsupportedFileException::class => RuntimeException::class,
            LimitExceededException::class   => OverflowException::class,
            ImportException::class          => UnexpectedValueException::class,
        ] as $class => $parent) {
            self::assertContains($parent, class_parents($class), $class);
            self::assertContains(TamgaException::class, class_implements($class), $class);
        }
    }

    public function testNothingElseIsThrown(): void
    {
        $files = [...(glob(__DIR__ . '/../src/*.php') ?: []), ...(glob(__DIR__ . '/../src/Internal/*.php') ?: [])];
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/new \\\\?(?:Runtime|Logic|InvalidArgument|Overflow|UnexpectedValue)?Exception\(/',
                (string) file_get_contents($file),
                $file,
            );
        }
    }

    /** @param callable(): mixed $call */
    private function thrown(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('Nothing was thrown.');
    }

    public function testKindsOfProblems(): void
    {
        $book = $this->book();
        $book->addSheet('A')->row(['x']);
        $this->save($book);

        $text = $this->work . '/text.xlsx';
        file_put_contents($text, 'a;b;c');
        $old = $this->work . '/old.xlsx';
        file_put_contents($old, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");
        $xlsb = $this->package('', parts: [
            '_rels/.rels'     => '<Relationships><Relationship Id="a" Type="x/officeDocument" Target="xl/workbook.bin"/></Relationships>',
            'xl/workbook.bin' => "\x83\x01\x00",
        ]);
        $utf16 = $this->package('', parts: ['xl/worksheets/sheet1.xml' => "\xFF\xFE<\0a\0"]);
        $wide  = $this->package('<row r="1">' . str_repeat('<c/>', 20_000) . '</row>');

        foreach ([
            [InvalidStateException::class, static fn () => $book->addSheet('B')],
            [InvalidValueException::class, static fn () => Style::format('')],
            [InvalidValueException::class, fn () => new XlsxReader($this->work . '/none.xlsx')],
            [InvalidFileException::class, static fn () => new XlsxReader($text)],
            [InvalidFileException::class, fn () => $this->read($this->package('<row r="1"><c r="A1"><v>x</v></c></row>'))],
            [UnsupportedFileException::class, static fn () => new XlsxReader($old)],
            [UnsupportedFileException::class, static fn () => new XlsxReader($xlsb)],
            [UnsupportedFileException::class, fn () => $this->read($utf16)],
            [LimitExceededException::class, fn () => $this->read($wide)],
            [LimitExceededException::class, static fn () => new XlsxReader($wide, maxTotalBytes: 10)],
        ] as [$class, $call]) {
            $e = $this->thrown($call);
            self::assertSame($class, $e::class, $e->getMessage());
        }
    }

    public function testXmlProblemsSayWhere(): void
    {
        $row  = static fn (int $n, string $value): string => '<row r="' . $n . '"><c r="A' . $n . '" t="str"><v>' . $value . '</v></c></row>';
        $file = $this->package($row(1, 'fine') . $row(2, 'fine') . $row(3, 'a & b'));

        self::assertSame('Cannot read Data after row 2: Malformed XML: stray "&".', $this->thrown(fn () => $this->read($file))->getMessage());

        $file = $this->package('', parts: ['xl/workbook.xml' => '<workbook><sheets></workbook>']);

        self::assertStringStartsWith('Cannot read ' . $file . ': Malformed XML', $this->thrown(static fn () => new XlsxReader($file))->getMessage());
    }

    public function testImportExceptionCarriesTheCell(): void
    {
        $file   = $this->package('<row r="1"><c r="B1" t="str"><v>Date</v></c></row><row r="7"><c r="B7" t="str"><v>soon</v></c></row>');
        $sheet  = $this->reader($file)->sheet();
        $import = Import::from($sheet)->date('at', 'Date');
        $e      = $this->thrown(static fn () => iterator_to_array($import->rows()));

        self::assertInstanceOf(ImportException::class, $e);
        self::assertSame(['Data', 7, 'B', 'Date'], [$e->sheet, $e->row, $e->column, $e->header]);
        self::assertSame('Data!B7 (column "Date"): expected a date, string given.', $e->getMessage());

        $e = $this->thrown(static fn () => iterator_to_array(Import::from($sheet)->int('n', 'No')->rows()));

        self::assertInstanceOf(ImportException::class, $e);
        self::assertSame(['Data', 1, null, 'No'], [$e->sheet, $e->row, $e->column, $e->header]);
    }

    public function testExceptionsOfYourOwnCodePassThrough(): void
    {
        $file   = $this->package('<row r="1"><c r="A1" t="str"><v>N</v></c></row><row r="2"><c r="A2"><v>1</v></c></row>');
        $own    = new DomainException('mine');
        $import = Import::from($this->reader($file)->sheet())->column('n', 'N', static fn (mixed $v): never => throw $own);

        self::assertSame($own, $this->thrown(static fn () => iterator_to_array($import->rows())));
    }
}
