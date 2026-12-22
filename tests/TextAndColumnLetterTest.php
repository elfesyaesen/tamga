<?php

declare(strict_types=1);

namespace Tamga\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tamga\Internal\Text;
use Tamga\XlsxWriter;

final class TextAndColumnLetterTest extends TestCase
{
    /** @return iterable<array{int, string}> */
    public static function letters(): iterable
    {
        yield [0, 'A'];
        yield [25, 'Z'];
        yield [26, 'AA'];
        yield [51, 'AZ'];
        yield [52, 'BA'];
        yield [701, 'ZZ'];
        yield [702, 'AAA'];
        yield [16_383, 'XFD'];
    }

    #[DataProvider('letters')]
    public function testColumnLetter(int $index, string $expected): void
    {
        self::assertSame($expected, XlsxWriter::columnLetter($index));
    }

    public function testColumnLetterOutOfRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        XlsxWriter::columnLetter(16_384);
    }

    public function testNegativeColumnLetter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        XlsxWriter::columnLetter(-1);
    }

    public function testCleanRemovesInvalidXmlKeepsWhitespace(): void
    {
        self::assertSame("a\tb\nc\rd", Text::clean("a\tb\nc\rd\x00\x01\x0B\x1F"));
        self::assertSame('Şğüİ 😀', Text::clean('Şğüİ 😀'));
        self::assertSame('ab', Text::clean("a\u{FFFE}b"));
    }

    public function testCleanRepairsBrokenUtf8(): void
    {
        $clean = Text::clean("ab\xC3cd");

        self::assertTrue(mb_check_encoding($clean, 'UTF-8'));
        self::assertStringStartsWith('ab', $clean);
        self::assertStringEndsWith('cd', $clean);
    }

    public function testIsCleanAgreesWithClean(): void
    {
        foreach (['abc', 'Şğüİ 😀', "a\tb\r\nc", "a\x00b", "a\x1Fb", "ab\xC3cd", "a\u{FFFE}b", "a\u{FFFF}b", "a\u{FFFD}b"] as $text) {
            self::assertSame(Text::clean($text) === $text, Text::isClean($text), bin2hex($text));
        }
    }

    public function testUtf16Length(): void
    {
        self::assertSame(3, Text::utf16Length('abc'));
        self::assertSame(3, Text::utf16Length('şğü'));
        self::assertSame(2, Text::utf16Length('😀'));
        self::assertSame(4, Text::utf16Length('a😀b'));
    }

    public function testTruncateNeverSplitsSurrogatePair(): void
    {
        self::assertSame('abc', Text::truncate('abc', 5));
        self::assertSame('ab', Text::truncate('abcdef', 2));
        self::assertSame('a', Text::truncate('a😀', 2));
        self::assertSame('a😀', Text::truncate('a😀b', 3));
        self::assertSame('şğ', Text::truncate('şğü', 2));
    }
}
