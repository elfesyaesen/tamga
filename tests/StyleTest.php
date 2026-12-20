<?php

declare(strict_types=1);

namespace Tamga\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tamga\FormatKind;
use Tamga\Style;
use Tamga\StyleRegistry;

final class StyleTest extends TestCase
{
    /** @return iterable<string, array{Style, ?string, ?int}> */
    public static function formats(): iterable
    {
        yield 'default'            => [Style::default(), null, null];
        yield 'bold'               => [Style::bold(), null, null];
        yield 'number 0'           => [Style::number(0), '#,##0', null];
        yield 'number 2'           => [Style::number(), '#,##0.00', null];
        yield 'number 6'           => [Style::number(6), '#,##0.000000', null];
        yield 'percent 0'          => [Style::percent(0), '0%', null];
        yield 'percent 2'          => [Style::percent(), '0.00%', null];
        yield 'regional date'      => [Style::date(), null, Style::BUILTIN_DATE];
        yield 'regional date-time' => [Style::dateTime(), null, Style::BUILTIN_DATE_TIME];
        yield 'fixed date'         => [Style::date('yyyy-mm-dd'), 'yyyy-mm-dd', null];
        yield 'fixed date-time'    => [Style::dateTime('dd.mm.yyyy hh:mm'), 'dd.mm.yyyy hh:mm', null];
        yield 'decimals capped'    => [Style::number(99), '#,##0.' . str_repeat('0', Style::MAX_DECIMALS), null];
        yield 'negative → 0'       => [Style::percent(-3), '0%', null];
    }

    #[DataProvider('formats')]
    public function testFormat(Style $style, ?string $code, ?int $builtin): void
    {
        self::assertSame($code, $style->formatCode());
        self::assertSame($builtin, $style->builtinFormat);
    }

    public function testWithBoldIsImmutable(): void
    {
        $plain = Style::number(2);
        $bold  = $plain->withBold();

        self::assertFalse($plain->bold);
        self::assertTrue($bold->bold);
        self::assertSame(FormatKind::Number, $bold->kind);
        self::assertSame($plain->formatCode(), $bold->formatCode());
        self::assertNotSame($plain->key, $bold->key);
        self::assertFalse($bold->withBold(false)->bold);
        self::assertSame(Style::BUILTIN_DATE, Style::date()->withBold()->builtinFormat);
    }

    public function testSameAppearanceSameKey(): void
    {
        self::assertSame(Style::number(2)->key, Style::number(2)->key);
        self::assertSame(Style::bold()->key, Style::default()->withBold()->key);
        self::assertSame(Style::number(99)->key, Style::number(10)->key);
        self::assertNotSame(Style::number(2)->key, Style::percent(2)->key);
        self::assertNotSame(Style::date()->key, Style::dateTime()->key);
        self::assertNotSame(Style::date()->key, Style::date('dd.mm.yyyy')->key);
    }

    public function testEmptyDatePatternRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Style::date('');
    }

    public function testDisplayWidth(): void
    {
        self::assertSame(strlen('1,234,567.89'), Style::number(2)->displayWidth(1234567.891));
        self::assertSame(strlen('-1,234.50'), Style::number(2)->displayWidth(-1234.5));
        self::assertSame(strlen('7.15%'), Style::percent(2)->displayWidth(0.0715));
        self::assertSame(strlen('0.0715'), Style::default()->displayWidth(0.0715));
        self::assertSame(10, Style::date()->displayWidth(46000));
        self::assertSame(16, Style::dateTime()->displayWidth(46000));
        self::assertSame(8, Style::date('yy-mm-dd')->displayWidth(46000));
    }

    public function testRegistryDeduplicates(): void
    {
        $registry = new StyleRegistry();

        self::assertSame(0, $registry->id(Style::default()));

        $a = $registry->id(Style::number(2));
        $b = $registry->id(Style::number(2)->withBold());
        $c = $registry->id(Style::date());

        self::assertSame($a, $registry->id(Style::number(2)));
        self::assertNotSame($a, $b);
        self::assertSame(4, $registry->count());
        self::assertSame(Style::date()->key, $registry->style($c)->key);

        $xp = $this->xpath($registry->xml());

        // One custom format for two styles; the built-in date needs none.
        self::assertSame(1, $this->nodeCount($xp, '//m:numFmt'));
        self::assertSame('164', $this->first($xp, '//m:numFmt')->getAttribute('numFmtId'));
        self::assertSame('4', $this->first($xp, '//m:cellXfs')->getAttribute('count'));
        self::assertSame('14', $this->first($xp, '//m:cellXfs/m:xf[4]')->getAttribute('numFmtId'));
    }
}
