<?php

declare(strict_types=1);

namespace Tamga\Tests;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DOMXPath;
use InvalidArgumentException;
use Stringable;
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxSheet;

final class CellTypesTest extends TestCase
{
    /**
     * @param array<mixed>                      $cells
     * @param Style|array<int, Style|null>|null $style
     * @return array{string, DOMXPath}
     */
    private function writeRow(array $cells, Style|array|null $style = null): array
    {
        $book = $this->book();
        $book->addSheet('S')->row($cells, $style);
        $file = $this->save($book);

        return [$file, $this->sheetXml($file)];
    }

    public function testNumbersKeepShortestRoundTripRepresentation(): void
    {
        [, $xp] = $this->writeRow([12070765378.04, 0.1, 5.22452, -0.0715, 42, 1.0e25, PHP_FLOAT_EPSILON]);

        self::assertSame('12070765378.04', $this->mustCell($xp, 'A1')->textContent);
        self::assertSame('0.1', $this->mustCell($xp, 'B1')->textContent);
        self::assertSame('5.22452', $this->mustCell($xp, 'C1')->textContent);
        self::assertSame('-0.0715', $this->mustCell($xp, 'D1')->textContent);
        self::assertSame('42', $this->mustCell($xp, 'E1')->textContent);
        self::assertSame(1.0e25, (float) $this->mustCell($xp, 'F1')->textContent);
        self::assertSame(PHP_FLOAT_EPSILON, (float) $this->mustCell($xp, 'G1')->textContent);
        self::assertFalse($this->mustCell($xp, 'A1')->hasAttribute('t'));
    }

    public function testNumbersDoNotDependOnIniPrecision(): void
    {
        $old = ini_get('serialize_precision');
        ini_set('serialize_precision', '17');

        try {
            [, $xp] = $this->writeRow([0.1]);
            self::assertSame('0.1', $this->mustCell($xp, 'A1')->textContent);
            self::assertSame('17', ini_get('serialize_precision'), 'the ini setting must be restored');
        } finally {
            ini_set('serialize_precision', (string) $old);
        }
    }

    public function testNonFiniteFloatsAndEmptyValuesAreSkipped(): void
    {
        [, $xp] = $this->writeRow([NAN, INF, -INF, null, '', 'x']);

        foreach (['A1', 'B1', 'C1', 'D1', 'E1'] as $ref) {
            self::assertNull($this->cell($xp, $ref), $ref);
        }

        self::assertNotNull($this->cell($xp, 'F1'));
    }

    public function testBooleansAreRealBooleans(): void
    {
        [$file, $xp] = $this->writeRow([true, false]);

        self::assertSame('b', $this->mustCell($xp, 'A1')->getAttribute('t'));
        self::assertSame('1', $this->mustCell($xp, 'A1')->textContent);
        self::assertSame('b', $this->mustCell($xp, 'B1')->getAttribute('t'));
        self::assertSame('0', $this->mustCell($xp, 'B1')->textContent);

        self::assertSame([[true, false]], $this->readBack($file)['S']);
    }

    public function testHugeIntegersBecomeTextToKeepAllDigits(): void
    {
        [$file, $xp] = $this->writeRow([XlsxSheet::MAX_EXACT_INTEGER, XlsxSheet::MAX_EXACT_INTEGER + 1, PHP_INT_MIN]);

        self::assertFalse($this->mustCell($xp, 'A1')->hasAttribute('t'));
        self::assertSame('inlineStr', $this->mustCell($xp, 'B1')->getAttribute('t'));
        self::assertSame('1000000000000000', $this->mustCell($xp, 'B1')->textContent);
        self::assertSame((string) PHP_INT_MIN, $this->mustCell($xp, 'C1')->textContent);

        self::assertSame([[999_999_999_999_999, '1000000000000000', (string) PHP_INT_MIN]], $this->readBack($file)['S']);
    }

    public function testStringsAreNeverFormulas(): void
    {
        [$file, $xp] = $this->writeRow(['=SUM(A1:A2)', '+1', '<b>&"\'']);

        self::assertSame('inlineStr', $this->mustCell($xp, 'A1')->getAttribute('t'));
        self::assertSame(0, $this->nodeCount($xp, '//m:f'));
        self::assertSame([['=SUM(A1:A2)', '+1', '<b>&"\'']], $this->readBack($file)['S']);
    }

    /**
     * Valid non-ASCII text takes a fast path; anything that needs cleaning or
     * wrapping must still reach the slow one.
     */
    public function testNonAsciiTextFastAndSlowPaths(): void
    {
        [$file, $xp] = $this->writeRow([
            'Gülşen Ağaoğlu',      // fast: valid UTF-8, one line
            "Tab\there",           // fast: tab is allowed
            "DEL\x7Fkept",         // fast: U+007F is valid XML
            "x\u{FFFE}y\u{FFFF}z", // slow: non-characters removed
            "Şube\nİzmir",         // slow: line break wraps
            "Çağ\xC3rı",           // slow: broken UTF-8 repaired
            "ğ\x0Bü",              // slow: control character removed
        ]);
        $row = $this->readBack($file)['S'][0];

        self::assertSame('Gülşen Ağaoğlu', $row[0]);
        self::assertSame("Tab\there", $row[1]);
        self::assertSame("DEL\x7Fkept", $row[2]);
        self::assertSame('xyz', $row[3]);
        self::assertSame("Şube\nİzmir", $row[4]);
        self::assertIsString($row[5]);
        self::assertTrue(mb_check_encoding($row[5], 'UTF-8'));
        self::assertStringStartsWith('Çağ', $row[5]);
        self::assertSame('ğü', $row[6]);

        $styles = $this->xpath($this->part($file, 'xl/styles.xml'));
        $wraps  = fn (string $ref): bool => $this->nodeCount($styles, '//m:cellXfs/m:xf[' . ((int) ($this->mustCell($xp, $ref)->getAttribute('s') ?: '0') + 1) . ']/m:alignment[@wrapText="1"]') === 1;

        self::assertTrue($wraps('E1'), 'line break wraps');
        self::assertFalse($wraps('A1'));
    }

    public function testStringsAreCleanedNormalisedAndTruncated(): void
    {
        $long = str_repeat('ş', XlsxSheet::MAX_CELL_TEXT + 100);

        [$file] = $this->writeRow(["a\x00b", "line1\r\nline2\rline3", '  spaces  ', $long, "\x01\x02", "ab\xC3cd", 'Şirket 😀']);
        $row = $this->readBack($file)['S'][0];

        self::assertSame('ab', $row[0]);
        self::assertSame("line1\nline2\nline3", $row[1]);
        self::assertSame('  spaces  ', $row[2]);
        self::assertIsString($row[3]);
        self::assertSame(XlsxSheet::MAX_CELL_TEXT, mb_strlen($row[3]));
        self::assertSame('', $row[4], 'text made only of invalid characters becomes an empty cell');
        self::assertIsString($row[5]);
        self::assertTrue(mb_check_encoding($row[5], 'UTF-8'));
        self::assertSame('Şirket 😀', $row[6]);
    }

    public function testDatesAreSerialNumbersWithRegionalFormats(): void
    {
        $tz = new DateTimeZone('Europe/Istanbul');

        [$file, $xp] = $this->writeRow([
            new DateTimeImmutable('2026-01-15', $tz),
            new DateTimeImmutable('2026-01-15 14:30:00', $tz),
            new Cell(new DateTimeImmutable('2026-01-15'), Style::date('yyyy-mm-dd')),
            new DateTimeImmutable('1900-01-15'),
            new DateTimeImmutable('1970-01-01 00:00:00.500000'),
            new DateTimeImmutable('1960-06-15 12:00:00', new DateTimeZone('UTC')),
        ], Style::bold());

        // 2026-01-15 = 46037; 14:30 = 0.6041666…
        self::assertSame('46037', $this->mustCell($xp, 'A1')->textContent);
        self::assertEqualsWithDelta(46037 + 14.5 / 24, (float) $this->mustCell($xp, 'B1')->textContent, 1e-9);
        self::assertEqualsWithDelta(25569 + 0.5 / 86400, (float) $this->mustCell($xp, 'E1')->textContent, 1e-10);
        self::assertEqualsWithDelta(22082.5, (float) $this->mustCell($xp, 'F1')->textContent, 1e-9, 'before 1970');

        self::assertSame(14, $this->numFmtIdOf($file, $this->mustCell($xp, 'A1')), 'regional short date');
        self::assertSame(22, $this->numFmtIdOf($file, $this->mustCell($xp, 'B1')), 'regional date + time');
        self::assertSame('yyyy-mm-dd', $this->formatOf($file, $this->mustCell($xp, 'C1')));
        self::assertTrue($this->isBold($file, $this->mustCell($xp, 'A1')), 'the row is bold, so is the date');

        // Excel's 1900 leap-year bug zone: written as text.
        self::assertSame('inlineStr', $this->mustCell($xp, 'D1')->getAttribute('t'));
        self::assertSame('1900-01-15', $this->mustCell($xp, 'D1')->textContent);

        // An independent reader sees dates; wall-clock time is kept.
        $row = $this->readBack($file)['S'][0];
        self::assertInstanceOf(DateTimeInterface::class, $row[0]);
        self::assertInstanceOf(DateTimeInterface::class, $row[1]);
        self::assertSame('2026-01-15 00:00', $row[0]->format('Y-m-d H:i'));
        self::assertSame('2026-01-15 14:30', $row[1]->format('Y-m-d H:i'));
    }

    public function testEnumsAndStringables(): void
    {
        $stringable = new class () implements Stringable {
            public function __toString(): string
            {
                return 'text';
            }
        };

        [$file] = $this->writeRow([Status::Active, $stringable]);

        self::assertSame([['active', 'text']], $this->readBack($file)['S']);
    }

    public function testUnsupportedTypeFailsLoudlyAndLeavesSheetUntouched(): void
    {
        $book  = $this->book();
        $sheet = $book->addSheet('S');

        $sheet->row(['first']);

        try {
            $sheet->row(['fine', ['array']]);
            self::fail('An array must be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('B2', $e->getMessage());
            self::assertStringContainsString('array', $e->getMessage());
        }

        // Old bug: a failed row used up its row number.
        self::assertSame(1, $sheet->rowCount());
        $sheet->row(['second']);

        $xp = $this->sheetXml($this->save($book));

        self::assertNotNull($this->cell($xp, 'A2'));
        self::assertNull($this->cell($xp, 'B2'));
    }

    public function testCellStyleOverridesRowStyle(): void
    {
        [$file, $xp] = $this->writeRow(['a', new Cell(0.0715, Style::percent(2)), new Cell(1.5)], Style::number(3));

        self::assertSame('#,##0.000', $this->formatOf($file, $this->mustCell($xp, 'A1')));
        self::assertSame('0.00%', $this->formatOf($file, $this->mustCell($xp, 'B1')));
        self::assertSame('#,##0.000', $this->formatOf($file, $this->mustCell($xp, 'C1')), 'a Cell without style takes the row style');
    }

    public function testColumnStyles(): void
    {
        [$file, $xp] = $this->writeRow([1.5, 2.5, new Cell(3.5, Style::percent(1)), 4.5], [1 => Style::number(2), 2 => Style::number(4), 3 => null]);

        self::assertNull($this->formatOf($file, $this->mustCell($xp, 'A1')), 'no style for column 0');
        self::assertSame('#,##0.00', $this->formatOf($file, $this->mustCell($xp, 'B1')));
        self::assertSame('0.0%', $this->formatOf($file, $this->mustCell($xp, 'C1')), 'Cell style beats column style');
        self::assertNull($this->formatOf($file, $this->mustCell($xp, 'D1')), 'null means default');
    }

    public function testCustomFormats(): void
    {
        [$file, $xp] = $this->writeRow([
            new Cell(1234.5, Style::format('#,##0.00 "₺"')),
            new Cell(42, Style::format('00000')->withBold()),
            new Cell(new DateTimeImmutable('2026-01-15 14:30'), Style::format('dd.mm.yyyy')),
            new Cell(2.5, Style::format('#,##0.00')),
            new Cell(3.5, Style::number(2)),
        ]);

        self::assertSame('#,##0.00 "₺"', $this->formatOf($file, $this->mustCell($xp, 'A1')));
        self::assertSame('1234.5', $this->mustCell($xp, 'A1')->textContent, 'the value itself is unchanged');
        self::assertSame('00000', $this->formatOf($file, $this->mustCell($xp, 'B1')));
        self::assertTrue($this->isBold($file, $this->mustCell($xp, 'B1')));

        // An explicit custom format is kept for a date (no regional date instead).
        self::assertSame('dd.mm.yyyy', $this->formatOf($file, $this->mustCell($xp, 'C1')));
        self::assertSame('46037.6041666667', $this->mustCell($xp, 'C1')->textContent);

        // The same code is one entry in styles.xml, whichever factory made it.
        self::assertSame($this->mustCell($xp, 'D1')->getAttribute('s'), $this->mustCell($xp, 'E1')->getAttribute('s'));
        self::assertSame(1, substr_count($this->part($file, 'xl/styles.xml'), 'formatCode="#,##0.00"'));
    }

    public function testTextWithLineBreaksWraps(): void
    {
        [$file, $xp] = $this->writeRow([
            "line one\nline two",
            'single line',
            new Cell("bold\r\nwrapped", Style::bold()),
            new Cell('bold only', Style::bold()),
            "Çok satırlı\nmetin",
        ]);

        $wraps = function (string $ref) use ($file, $xp): bool {
            $styles = $this->xpath($this->part($file, 'xl/styles.xml'));
            $index  = (int) ($this->mustCell($xp, $ref)->getAttribute('s') ?: '0');

            return $this->nodeCount($styles, '//m:cellXfs/m:xf[' . ($index + 1) . ']/m:alignment[@wrapText="1"]') === 1;
        };

        self::assertTrue($wraps('A1'), 'text with a line break wraps');
        self::assertFalse($wraps('B1'), 'single-line text does not wrap');
        self::assertTrue($wraps('C1'));
        self::assertTrue($this->isBold($file, $this->mustCell($xp, 'C1')), 'wrapping keeps the bold style');
        self::assertFalse($wraps('D1'), 'the same style without a line break does not wrap');
        self::assertTrue($this->isBold($file, $this->mustCell($xp, 'D1')));
        self::assertTrue($wraps('E1'));

        self::assertSame(["line one\nline two", 'single line', "bold\nwrapped", 'bold only', "Çok satırlı\nmetin"], $this->readBack($file)['S'][0]);
    }

    public function testIterableKeysAreIgnored(): void
    {
        [, $xp] = $this->writeRow(['x' => 1, 5 => 2, 'y' => 3]);

        self::assertSame('1', $this->mustCell($xp, 'A1')->textContent);
        self::assertSame('2', $this->mustCell($xp, 'B1')->textContent);
        self::assertSame('3', $this->mustCell($xp, 'C1')->textContent);
    }
}
