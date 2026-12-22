<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tamga\Import;
use Tamga\SheetReader;
use UnexpectedValueException;

final class ImportTest extends ReaderTestCase
{
    /** @param list<list<mixed>> $rows */
    private function sheet(array $rows): SheetReader
    {
        $book = $this->book();
        $book->addSheet('Orders')->rows($rows);

        return $this->reader($this->save($book))->sheet();
    }

    public function testTypedRows(): void
    {
        $import = Import::from($this->sheet([
            ['Total', 'Ignored', ' Order ', 'Date', 'Customer', 'Paid', 'Status'],
            [5, 'x', 1, new DateTimeImmutable('2026-01-15'), 'Ayşe', true, 'open'],
            [],
            [null, null, null, null, null, null, null],
            [2.5, 'x', 1234567890123456789, new DateTimeImmutable('2026-01-16 10:00'), null, false, 'done'],
            ['7.5', 'x', 3, new DateTimeImmutable('2026-01-17'), 42, false, 'open'],
        ]))
            ->int('id', 'Order')
            ->date('at', 'Date')
            ->string('customer', 'Customer', nullable: true)
            ->float('total', 'Total')
            ->bool('paid', 'Paid')
            ->column('status', 'Status', static fn (mixed $v): string => is_string($v) ? strtoupper($v) : '?');

        $expected = [
            2 => ['id' => 1, 'at' => '2026-01-15 00:00:00.000', 'customer' => 'Ayşe', 'total' => 5.0, 'paid' => true, 'status' => 'OPEN'],
            5 => ['id' => 1234567890123456789, 'at' => '2026-01-16 10:00:00.000', 'customer' => null, 'total' => 2.5, 'paid' => false, 'status' => 'DONE'],
            6 => ['id' => 3, 'at' => '2026-01-17 00:00:00.000', 'customer' => '42', 'total' => 7.5, 'paid' => false, 'status' => 'OPEN'],
        ];

        self::assertSame($expected, self::plain(iterator_to_array($import->rows())));
        self::assertSame($expected, self::plain(iterator_to_array($import->rows())), 'a second time');
    }

    public function testHeaderRowBelowATitle(): void
    {
        $import = Import::from($this->sheet([['Report'], [], ['No'], [1]]))->headerRow(3)->int('no', 'No');

        self::assertSame([4 => ['no' => 1]], iterator_to_array($import->rows()));
    }

    /** @return iterable<int, array{mixed, 'int'|'float'|'string'|'bool'|'date', string}> */
    public static function mismatches(): iterable
    {
        yield ['abc', 'int', 'expected an integer, string given'];
        yield ['007', 'int', 'expected an integer, string given'];
        yield [1.5, 'int', 'expected an integer, float given'];
        yield [true, 'float', 'expected a number, bool given'];
        yield [true, 'string', 'expected text, bool given'];
        yield [1, 'bool', 'expected a boolean, int given'];
        yield ['2026-01-15', 'date', 'expected a date, string given'];
        yield [null, 'string', 'the cell is empty'];
    }

    /** @param 'int'|'float'|'string'|'bool'|'date' $type */
    #[DataProvider('mismatches')]
    public function testMismatchNamesTheCell(mixed $value, string $type, string $message): void
    {
        $import = Import::from($this->sheet([['A', 'Column'], ['x', $value]]))->$type('key', 'Column');
        self::assertInstanceOf(Import::class, $import);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Orders!B2 (column "Column"): ' . $message);

        iterator_to_array($import->rows());
    }

    public function testErrorCellsAreMismatches(): void
    {
        $file   = $this->package('<row r="1"><c r="A1" t="str"><v>N</v></c></row><row r="2"><c r="A2" t="e"><v>#N/A</v></c></row>');
        $import = Import::from($this->reader($file)->sheet())->int('n', 'N', nullable: true);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Data!A2 (column "N"): expected an integer, #N/A given.');

        iterator_to_array($import->rows());
    }

    public function testHeaderProblems(): void
    {
        foreach ([
            [[['A', 'B']], 'no column "X"; the headers are: A, B.'],
            [[['X', 'X']], 'more than one column "X"'],
            [[], 'no header row 1'],
        ] as [$rows, $message]) {
            try {
                iterator_to_array(Import::from($this->sheet($rows))->int('x', 'X')->rows());
                self::fail('Accepted.');
            } catch (UnexpectedValueException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testSchemaMistakes(): void
    {
        $sheet = $this->sheet([['A']]);

        try {
            Import::from($sheet)->int('a', 'A')->int('a', 'B');
            self::fail('Accepted a duplicate key.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(LogicException::class);
        iterator_to_array(Import::from($sheet)->rows());
    }
}
