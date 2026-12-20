<?php

declare(strict_types=1);

namespace Tamga\Tests;

use Generator;
use Tamga\Export;
use Tamga\Style;

/**
 * Streaming: memory must NOT grow with the number of rows.
 */
final class StreamingTest extends TestCase
{
    private const ROWS = 200_000;

    /** @return Generator<int, array{int, string, float, float}> */
    private static function rows(int $n): Generator
    {
        for ($i = 1; $i <= $n; $i++) {
            yield [$i, 'Row ' . $i, $i * 1.25, $i / $n];
        }
    }

    public function testLargeExportUsesConstantMemory(): void
    {
        $book = $this->book();

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start  = hrtime(true);

        Export::of(self::rows(self::ROWS))
            ->column('No', 0)
            ->column('Name', 1)
            ->column('Amount', 2, Style::number(2))
            ->column('Ratio', 3, Style::percent(4))
            ->freezeHeader()
            ->autoFilter()
            ->writeTo($book->addSheet('Large'));

        $file = $this->save($book);

        $peak    = memory_get_peak_usage() - $before;
        $seconds = (hrtime(true) - $start) / 1e9;

        fwrite(STDERR, sprintf(
            "\n  [streaming] %s rows × 4 columns: extra peak memory %.2f MB, %.2f s, file %.2f MB\n",
            number_format(self::ROWS),
            $peak / 1_048_576,
            $seconds,
            (int) filesize($file) / 1_048_576,
        ));

        self::assertLessThan(4 * 1_048_576, $peak, 'memory must not grow with the row count');
        self::assertSame([], $this->leftovers());

        $xp = $this->sheetXml($file);
        self::assertSame('A1:D' . (self::ROWS + 1), $this->first($xp, '//m:autoFilter')->getAttribute('ref'));
        self::assertSame(self::ROWS + 1, $this->nodeCount($xp, '//m:row'));
    }
}
