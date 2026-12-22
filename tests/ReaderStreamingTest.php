<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;

/**
 * Streaming: memory must NOT grow with the number of rows read.
 */
final class ReaderStreamingTest extends ReaderTestCase
{
    public function testLargeSheetUsesConstantMemory(): void
    {
        $rows  = 200_000;
        $book  = $this->book();
        $sheet = $book->addSheet('Large');
        $start = new DateTimeImmutable('2020-01-01');

        for ($i = 1; $i <= $rows; $i++) {
            $sheet->row([$i, 'Row ' . $i, $i * 1.25, $start]);
        }

        $reader = $this->reader($this->save($book));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $sum    = 0;

        foreach ($reader->sheet()->rows() as $row) {
            $sum += is_int($row[0]) ? $row[0] : 0;
        }

        self::assertSame(intdiv($rows * ($rows + 1), 2), $sum);
        self::assertLessThan(4 * 1_048_576, memory_get_peak_usage() - $before, 'memory must not grow with the row count');
    }

    public function testLargeStringTableIsBounded(): void
    {
        $count = 300_000;
        $table = '';
        $rows  = '';

        for ($i = 0; $i < $count; $i++) {
            $table .= '<si><t>A shared string that is all its own, ' . $i . '</t></si>';
            $rows  .= '<row r="' . ($i + 1) . '"><c r="A' . ($i + 1) . '" t="s"><v>' . $i . '</v></c></row>';
        }

        $file = $this->package($rows, $table);
        unset($rows, $table);

        $reader = $this->reader($file, 4_194_304);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $n      = 0;

        foreach ($reader->sheet()->rows() as $row) {
            if ($row !== ['A shared string that is all its own, ' . $n++]) {
                self::fail('Wrong string in row ' . $n);
            }
        }

        self::assertSame($count, $n);
        self::assertLessThan(16 * 1_048_576, memory_get_peak_usage() - $before);
    }
}
