<?php

declare(strict_types=1);

namespace Tamga\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Tamga\Internal\Text;

final class SheetNameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'unchanged'                 => ['2026.01', '2026.01'];
        yield 'non-ASCII'                 => ['Şubat Özet', 'Şubat Özet'];
        yield 'forbidden characters'      => ['a[b]c:d*e?f/g\\h', 'a-b-c-d-e-f-g-h'];
        yield 'leading/trailing quote'    => ["'Report'", 'Report'];
        yield 'leading/trailing space'    => ['  Report  ', 'Report'];
        yield 'empty'                     => ['', 'Sheet'];
        yield 'only quotes'               => ["'''", 'Sheet'];
        yield 'control characters'        => ["Re\tp\nort\x00", 'Report'];
        yield 'truncated to 31'           => [str_repeat('x', 40), str_repeat('x', 31)];
        // Old bug: an apostrophe could end up last AFTER truncation.
        yield 'quote after truncation'    => [str_repeat('a', 30) . "'bcd", str_repeat('a', 30)];
        yield 'space after truncation'    => [str_repeat('a', 30) . ' bcd', str_repeat('a', 30)];
        // 😀 is two UTF-16 units: 30 + 2 = 32 > 31, so it does not fit.
        yield 'emoji at the limit'        => [str_repeat('a', 30) . '😀', str_repeat('a', 30)];
    }

    #[DataProvider('names')]
    public function testName(string $input, string $expected): void
    {
        self::assertSame($expected, $this->book()->addSheet($input)->name);
    }

    public function testDuplicatesAreCaseInsensitive(): void
    {
        $book = $this->book();

        self::assertSame('Report', $book->addSheet('Report')->name);
        self::assertSame('report (2)', $book->addSheet('report')->name);
        self::assertSame('REPORT (3)', $book->addSheet('REPORT')->name);
    }

    public function testSuffixRespectsLengthAndTrim(): void
    {
        $book = $this->book();
        $name = str_repeat('a', 27) . "'" . str_repeat('b', 10);

        $first  = $book->addSheet($name)->name;
        $second = $book->addSheet($name)->name;

        self::assertSame(str_repeat('a', 27) . "'bbb", $first);
        // Making room for the suffix must not leave a trailing apostrophe.
        self::assertSame(str_repeat('a', 27) . ' (2)', $second);
        self::assertLessThanOrEqual(31, Text::utf16Length($second));
    }

    public function testHistoryIsReserved(): void
    {
        $book = $this->book();

        self::assertSame('History (2)', $book->addSheet('History')->name);
        self::assertSame('history (3)', $book->addSheet('history')->name);
    }

    public function testNamesSurviveRoundTrip(): void
    {
        $book = $this->book();

        foreach (['Summary & Total', "O'Brien", 'Payments <2026>', 'Payments <2026>'] as $name) {
            $book->addSheet($name)->row([$name]);
        }

        $sheets = $this->readBack($this->save($book));

        self::assertSame(['Summary & Total', "O'Brien", 'Payments <2026>', 'Payments <2026> (2)'], array_keys($sheets));
    }
}
