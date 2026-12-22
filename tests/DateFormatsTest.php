<?php

declare(strict_types=1);

namespace Tamga\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RuntimeException;
use Tamga\Internal\DateFormats;
use Tamga\Internal\Xml;

final class DateFormatsTest extends BaseTestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function formats(): iterable
    {
        foreach ([
            'yyyy-mm-dd', 'dd.mm.yyyy hh:mm', '[$-41F]d mmmm yyyy;@', '[$-F800]dddd, mmmm dd, yyyy', 'h:mm AM/PM', 'mm:ss.0',
            'ggge"年"m"月"d"日"', 'bbbb', 'e', '[DBNum1][$-804]yyyy"年"', '[<1]0;yyyy-mm-dd', 'YYYY\-MM\-DD', '[Red]d/m',
        ] as $code) {
            yield $code => [$code, true];
        }

        foreach ([
            'General', '0.00', '#,##0.00 "adet"', '0.00E+00', '##0.0E+0', '[Red]0.00', '[$€-407] #,##0', '#,##0\ \d', '#,##0_d',
            '[h]:mm:ss', '[mm]:ss', '[ss]', '[>100]0;0', '"day" 0', '@', '#,##0;[Red]"d"0', '[White]General', '* #,##0', '0;yyyy',
            '[$USD] 0', '',
        ] as $code) {
            yield 'not: ' . $code => [$code, false];
        }
    }

    #[DataProvider('formats')]
    public function testIsDate(string $code, bool $expected): void
    {
        self::assertSame($expected, DateFormats::isDate($code));
    }

    public function testReadsCellStylesOnly(): void
    {
        $dates = DateFormats::read(
            '<styleSheet><numFmts><numFmt numFmtId="165" formatCode="0 &quot;d&quot;"/><numFmt numFmtId="14" formatCode="0"/></numFmts>'
            . '<cellStyleXfs><xf numFmtId="15"/></cellStyleXfs>'
            . '<cellXfs count="7"><xf numFmtId="0"/><xf numFmtId="165"/><xf numFmtId="14"/><xf numFmtId="22"><alignment/></xf><xf numFmtId="46"/><xf numFmtId="57"/><xf/></cellXfs>'
            . '<dxfs><dxf><numFmt numFmtId="165" formatCode="yyyy"/></dxf></dxfs></styleSheet>',
        );

        self::assertSame([false, false, false, true, false, true, false], $dates);
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'carriage return' => ['a_x000D_b', "a\rb"];
        yield 'escaped escape' => ['_x005F_x000D_', '_x000D_'];
        yield 'one pass only' => ['_x005f_x005F_', '_x005F_'];
        yield 'surrogate pair' => ['_xD83D__xDE00_', '😀'];
        yield 'lone surrogate' => ['_xD83D_', '_xD83D_'];
        yield 'upper-case X' => ['_X000D_', '_X000D_'];
        yield 'unfinished' => ['_x0041', '_x0041'];
        yield 'two in a row' => ['_x000d__x000A_', "\r\n"];
        yield 'entities' => ['&lt;&amp;lt;&gt;&quot;&apos;&#x1F600;&#65;', '<&lt;>"\'😀A'];
        yield 'entity, then escape' => ['&#95;x0041_', 'A'];
        yield 'line ends' => ["a\r\nb\rc&#13;", "a\nb\nc\r"];
    }

    #[DataProvider('texts')]
    public function testText(string $raw, string $expected): void
    {
        self::assertSame($expected, Xml::text($raw));
    }

    public function testInvalidReferences(): void
    {
        foreach (['&#0;', '&#xD800;', '&nbsp;', '&', '&#x110000;'] as $raw) {
            try {
                Xml::text($raw);
                self::fail('Accepted: ' . $raw);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
