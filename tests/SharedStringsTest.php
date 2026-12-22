<?php

declare(strict_types=1);

namespace Tamga\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class SharedStringsTest extends ReaderTestCase
{
    /** @return iterable<string, array{int, int|null}> */
    public static function budgets(): iterable
    {
        yield 'in memory' => [33_554_432, null];
        yield 'on disk' => [0, null];
        yield 'moves to disk halfway' => [100_000, 512];
    }

    #[DataProvider('budgets')]
    public function testEveryStringInAnyOrder(int $memory, ?int $chunk): void
    {
        $count   = 5_003;   // the last group is not full
        $strings = '';
        $expect  = [];

        for ($i = 0; $i < $count; $i++) {
            [$xml, $text] = match ($i % 5) {
                0       => ['<si><t>Ürün ' . $i . '</t></si>', 'Ürün ' . $i],
                1       => ['<si><t xml:space="preserve"> ' . $i . ' &amp; </t></si>', ' ' . $i . ' & '],
                2       => ['<si><r><t>r</t></r><r><t>' . $i . '</t></r></si>', 'r' . $i],
                3       => ['<si><t/></si>', ''],
                default => ['<si/>', ''],
            };

            $strings .= $xml;
            $expect[] = $text;
        }

        $order = [...range(0, $count - 1), ...range($count - 1, 0, -7)];
        $rows  = '';

        foreach ($order as $n => $i) {
            $rows .= '<row r="' . ($n + 1) . '"><c r="A' . ($n + 1) . '" t="s"><v>' . $i . '</v></c></row>';
        }

        $reader = $this->reader($this->package($rows, $strings), $memory, $chunk);
        $sheet  = $reader->sheet();

        foreach ($sheet->rows() as $n => $row) {
            self::assertSame([$expect[$order[$n - 1]]], $row);
        }

        self::assertCount($memory > 1_000_000 ? 0 : 1, $this->leftovers());

        unset($sheet, $reader);
        self::assertSame([], $this->leftovers());
    }

    public function testNoFileIsLeftWhenTheLoopIsLeftEarly(): void
    {
        $file = $this->package('<row r="1"><c r="A1" t="s"><v>0</v></c></row><row r="2"/>', '<si><t>a</t></si>');

        foreach ($this->reader($file, 0)->sheet()->rows() as $row) {
            self::assertSame(['a'], $row);
            self::assertCount(1, $this->leftovers());
            break;
        }

        self::assertSame([], $this->leftovers());
    }

    public function testTruncatedTable(): void
    {
        $file = $this->package(
            '<row r="1"><c r="A1" t="s"><v>0</v></c></row>',
            '',
            ['xl/sharedStrings.xml' => '<sst><si><t>a</t></si><si><t>b'],
        );
        $reader = $this->reader($file, 0);

        try {
            iterator_to_array($reader->sheet()->rows());
            self::fail('Accepted.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('truncated', $e->getMessage());
        }

        self::assertSame([], $this->leftovers());
    }
}
