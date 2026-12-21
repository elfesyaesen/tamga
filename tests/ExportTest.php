<?php

declare(strict_types=1);

namespace Tamga\Tests;

use ArrayAccess;
use ArrayObject;
use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use InvalidArgumentException;
use LogicException;
use Tamga\Export;
use Tamga\Style;

final class ExportTest extends TestCase
{
    /** @return Generator<int, object{date: DateTimeImmutable, code: string, price: float, yield: float}> */
    private static function funds(int $n): Generator
    {
        for ($i = 1; $i <= $n; $i++) {
            yield (object) [
                'date'  => new DateTimeImmutable('2026-01-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)),
                'code'  => 'F' . $i,
                'price' => 5 + $i / 1000,
                'yield' => $i * 1.5,
            ];
        }
    }

    public function testSchemaWritesHeaderRowsStylesFreezeAndFilter(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('Funds');

        $written = Export::of(self::funds(3))
            ->column('Date', 'date', Style::date())
            ->column('Fund', 'code', width: 20)
            ->column('Price', 'price', Style::number(6))
            ->column('Return', static fn (object $r): float => $r->yield / 100, Style::percent(2))
            ->freezeHeader()
            ->autoFilter()
            ->writeTo($sheet);

        self::assertSame(3, $written);

        $file = $this->save($book);
        $xp   = $this->sheetXml($file);
        $rows = $this->readBack($file)['Funds'];

        self::assertSame(['Date', 'Fund', 'Price', 'Return'], $rows[0]);
        self::assertCount(4, $rows);
        self::assertInstanceOf(DateTimeInterface::class, $rows[1][0]);
        self::assertSame('F2', $rows[2][1]);
        self::assertSame(5.003, $rows[3][2]);
        self::assertSame(0.045, $rows[3][3]);

        self::assertTrue($this->isBold($file, $this->mustCell($xp, 'A1')), 'the header is bold by default');
        self::assertSame(14, $this->numFmtIdOf($file, $this->mustCell($xp, 'A2')));
        self::assertSame('#,##0.000000', $this->formatOf($file, $this->mustCell($xp, 'C2')));
        self::assertSame('0.00%', $this->formatOf($file, $this->mustCell($xp, 'D4')));
        self::assertNull($this->formatOf($file, $this->mustCell($xp, 'C1')), 'column styles do not apply to the header');

        self::assertSame('A1:D4', $this->first($xp, '//m:autoFilter')->getAttribute('ref'));
        self::assertSame('1', $this->first($xp, '//m:pane')->getAttribute('ySplit'));
        self::assertSame('20', $this->first($xp, '//m:col[@min="2"]')->getAttribute('width'));
    }

    public function testArrayRowsKeysAndRowKeyInReader(): void
    {
        $book = $this->book();

        Export::of(['x' => ['name' => 'Ali', 0 => 'zero'], 'y' => ['name' => 'Ayşe', 0 => 'one']])
            ->column('Key', static fn (array $r, string $key): string => $key)
            ->column('Name', 'name')
            ->column('Zero', 0)
            ->headerStyle(Style::default())
            ->writeTo($book->addSheet('S'));

        self::assertSame([
            ['Key', 'Name', 'Zero'],
            ['x', 'Ali', 'zero'],
            ['y', 'Ayşe', 'one'],
        ], $this->readBack($this->save($book))['S']);
    }

    public function testNullValuesInArrayRowsAreEmptyCells(): void
    {
        $book = $this->book();

        Export::of([['a' => null, 'b' => 2]])->column('A', 'a')->column('B', 'b')->writeTo($book->addSheet('S'));

        self::assertSame([['A', 'B'], ['', 2]], $this->readBack($this->save($book))['S']);
    }

    public function testStringKeyIsNeverCalledAsFunction(): void
    {
        $book = $this->book();

        // 'date' is a callable PHP function; it must be read as a key.
        Export::of([['date' => 'value of the key']])->column('Date', 'date')->writeTo($book->addSheet('S'));

        self::assertSame('value of the key', $this->readBack($this->save($book))['S'][1][0]);
    }

    public function testExportAppendsBelowExistingContent(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('S');
        $sheet->row(['Report title'])->blank();

        Export::of([['a' => 1]])->column('A', 'a')->autoFilter()->freezeHeader()->writeTo($sheet);

        $xp = $this->sheetXml($this->save($book));

        self::assertSame('A3:A4', $this->first($xp, '//m:autoFilter')->getAttribute('ref'));
        self::assertSame('3', $this->first($xp, '//m:pane')->getAttribute('ySplit'));
    }

    public function testMissingKeyNamesColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Price');

        Export::of([['name' => 'x']])->column('Price', 'price')->writeTo($this->book()->addSheet('S'));
    }

    public function testArrayAccessRows(): void
    {
        $custom = new class implements ArrayAccess {
            /** @var array<string, mixed> */
            private array $data = ['code' => 'ABC', 'price' => 5.5];

            public function offsetExists(mixed $offset): bool
            {
                return is_string($offset) && array_key_exists($offset, $this->data);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return is_string($offset) ? ($this->data[$offset] ?? null) : null;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        $book  = $this->book();
        $sheet = $book->addSheet('S');

        Export::of([new ArrayObject(['code' => 'XYZ', 'price' => null]), $custom])
            ->column('Fund', 'code')
            ->column('Price', 'price', Style::number(2))
            ->writeTo($sheet);

        $file = $this->save($book);
        $xp   = $this->sheetXml($file);

        self::assertSame('XYZ', $this->mustCell($xp, 'A2')->textContent);
        self::assertNull($this->cell($xp, 'B2'), 'a null offset is an empty cell, not a missing key');
        self::assertSame('ABC', $this->mustCell($xp, 'A3')->textContent);
        self::assertSame('5.5', $this->mustCell($xp, 'B3')->textContent);
    }

    public function testMissingArrayAccessKeyNamesColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Row has no key or property "price" (column "Price")');

        Export::of([new ArrayObject(['name' => 'x'])])->column('Price', 'price')->writeTo($this->book()->addSheet('S'));
    }

    /**
     * Like Eloquent models and Laravel collections: `offsetExists()` uses
     * `isset()`, so it is false for null values too.
     *
     * @param array<string, mixed> $data
     * @return ArrayAccess<string, mixed>
     */
    private static function issetRow(array $data): ArrayAccess
    {
        return new class ($data) implements ArrayAccess {
            /** @param array<string, mixed> $data */
            public function __construct(private array $data)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                return is_string($offset) && isset($this->data[$offset]);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return is_string($offset) ? $this->data[$offset] : null;   // a missing key warns, like an array
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
    }

    public function testIssetStyleArrayAccessNullValueIsEmptyCell(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('S');

        Export::of([self::issetRow(['code' => 'ABC', 'note' => null])])
            ->column('Code', 'code')
            ->column('Note', 'note')
            ->writeTo($sheet);

        $xp = $this->sheetXml($this->save($book));
        self::assertSame('ABC', $this->mustCell($xp, 'A2')->textContent);
        self::assertNull($this->cell($xp, 'B2'), 'a null value is an empty cell, not a missing key');
    }

    public function testIssetStyleArrayAccessMissingKeyStillNamesColumn(): void
    {
        $handler = static fn (): bool => false;
        set_error_handler($handler);

        try {
            Export::of([self::issetRow(['code' => 'ABC'])])
                ->column('Price', 'price')
                ->writeTo($this->book()->addSheet('S'));
            self::fail('A missing key must not pass silently');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Row has no key or property "price" (column "Price").', $e->getMessage());
        } finally {
            // The temporary error handler is gone again: ours is the current one.
            self::assertSame($handler, set_error_handler(null));
            restore_error_handler();
            restore_error_handler();
        }
    }

    public function testUnsupportedValueWithStyleGivesClearError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('array');

        Export::of([['v' => [1, 2]]])->column('V', 'v', Style::number())->writeTo($this->book()->addSheet('S'));
    }

    public function testNoColumns(): void
    {
        $this->expectException(LogicException::class);
        Export::of([])->writeTo($this->book()->addSheet('S'));
    }
}
