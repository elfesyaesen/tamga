<?php

declare(strict_types=1);

namespace Tamga;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Tamga\Exception\InvalidFileException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\UnsupportedFileException;
use Tamga\Internal\DateFormats;
use Tamga\Internal\Problem;
use Tamga\Internal\SharedStrings;
use Tamga\Internal\Xml;
use Tamga\Internal\ZipInput;

/**
 * A worksheet of an `XlsxReader`: streams its rows.
 *
 *     foreach ($book->sheet('Orders')->rows() as $number => $row) { … }
 *
 * ── CELL VALUES ─────────────────────────────────────────────────────────
 *
 *   number             int or float (Excel does not tell 5 from 5.0: int)
 *   number in a date   DateTimeImmutable with the wall-clock time, to the
 *   format             millisecond; a time without a date, elapsed time
 *                      (`[h]:mm`) and numbers that are no date stay numbers
 *                      (in days: 0.5 is 12 hours)
 *   text               string
 *   boolean            bool
 *   formula            its saved result; null when there is none
 *   error              CellError
 *   empty              null
 *
 * ── HOW ─────────────────────────────────────────────────────────────────
 *
 * Rows are cut from the inflated XML and matched with ONE regular expression
 * per row, which covers what spreadsheet programs normally write. It has to
 * account for every byte of the row; any other row is scanned tag by tag,
 * with the same result, only slower.
 */
final class SheetReader
{
    /** `r`, `s`, `t` in Excel's order; the second pattern has `t` before `s`. */
    private const CELL_S_T = '~\G(?:<c r="([A-Z]++)[0-9]++"(?: s="([0-9]++)")?+(?: t="([a-zA-Z]++)")?+' . self::CELL_REST;

    private const CELL_T_S = '~\G(?:<c r="([A-Z]++)[0-9]++"(?: t="([a-zA-Z]++)")?+(?: s="([0-9]++)")?+' . self::CELL_REST;

    /** The content, or the empty match at the end that proves the row was covered. */
    private const CELL_REST = '(?:/>|>(?:<f(?:>|\s[^<>]*+(?<!/)>)[^<]*+</f>|<f[^<>]*+/>)?+'
        . '(?:(?:<v>|<is><t(?: xml:space="preserve")?+>)([^<]*+)(?:</v>|</t></is>))?+</c>)|\z)~';

    private const MS_PER_DAY = 86_400_000;

    /** Days from Excel's 1900 to its 1904 date system. */
    private const DAYS_1904 = 1_462;

    private const MAX_CACHED_DAYS = 8_192;

    private const MAX_CACHED_ERRORS = 64;

    /** A row shorter than this cannot have too many cells: `<c/>` takes 4 bytes. */
    private const COUNT_CELLS_FROM = 4 * XlsxSheet::MAX_COLUMNS;

    private readonly DateTimeImmutable $midnight;

    /** @var array<int|string, DateTimeImmutable> by raw serial number; whole days only */
    private array $days = [];

    /** @var array<string, int> */
    private array $columns = [];

    /** @var array<string, CellError> */
    private array $errors = [];

    /** @var list<bool>|null */
    private ?array $dates = null;

    /** @internal Use `XlsxReader::sheet()`. */
    public function __construct(
        public readonly string $name,
        private readonly ZipInput $zip,
        private readonly string $part,
        private readonly SharedStrings $strings,
        private readonly ?string $stylesPart,
        private readonly bool $date1904,
        private readonly int $partLimit,
        ?DateTimeZone $timezone,
    ) {
        $this->midnight = new DateTimeImmutable('2000-01-01 00:00:00', $timezone);
    }

    /**
     * The rows by their number in Excel (from 1), each a list of values up to
     * its last cell. Rows the file does not contain are skipped. Every call
     * reads the sheet from the start.
     *
     * The file's checksum is verified when the last row has been read. When
     * you stop earlier, the rows you got have not been verified; see
     * `XlsxReader::verify()`.
     *
     * @return Generator<int, list<string|int|float|bool|DateTimeImmutable|CellError|null>>
     */
    public function rows(): Generator
    {
        $number = 0;

        try {
            $dates    = $this->dates ??= $this->stylesPart === null ? [] : DateFormats::read($this->zip->contents($this->stylesPart, XlsxReader::MAX_PART));
            $checked  = $dates !== [];
            $pool     = null;
            $table    = $this->strings;
            $columns  = $this->columns;
            $pattern  = self::CELL_S_T;
            $swapped  = false;

            foreach ($this->blocks() as [$block, $prefix, $rowEnd]) {
                // Checked per block, so that most cells need no look at all.
                $plain = !str_contains($block, '&') && !str_contains($block, '_x') && !str_contains($block, "\r");

                if ($rowEnd === null) {
                    foreach ($this->scan($block, $prefix, $number, $dates) as $n => $row) {
                        $number = $n;

                        yield $n => $row;
                    }

                    continue;
                }

                foreach (explode($rowEnd, $block) as $xml) {
                    if ($xml === '') {
                        continue;   // after the last row
                    }

                    // Matching a row takes memory for every cell, so count them first.
                    if (strlen($xml) > self::COUNT_CELLS_FROM && substr_count($xml, '<' . $prefix . 'c') > XlsxSheet::MAX_COLUMNS) {
                        throw Problem::limit('the row after row ' . $number . ' has too many cells')->at($this->name);
                    }

                    $start = strpos($xml, '>');

                    // The usual row: `<row r="12" …>` followed by cells only.
                    if ($start !== false && $xml[$start - 1] !== '/' && str_starts_with($xml, '<row r="')) {
                        $n = (int) substr($xml, 8, 8);

                        if ($n > $number && $n <= XlsxSheet::MAX_ROWS && $xml[8 + strlen((string) $n)] === '"') {
                            $ok = preg_match_all($pattern, $xml, $m, PREG_PATTERN_ORDER | PREG_UNMATCHED_AS_NULL, $start + 1);

                            if ($ok === false || $ok === 0 || $m[1][$ok - 1] !== null) {
                                // Perhaps written with `t` before `s`; if so, go on that way.
                                $other = $swapped ? self::CELL_S_T : self::CELL_T_S;
                                $ok    = preg_match_all($other, $xml, $m, PREG_PATTERN_ORDER | PREG_UNMATCHED_AS_NULL, $start + 1);

                                if ($ok !== false && $ok > 0 && $m[1][$ok - 1] === null) {
                                    $pattern = $other;
                                    $swapped = !$swapped;
                                } else {
                                    $ok = false;
                                }
                            }

                            if ($ok !== false) {
                                [, $letters, $styles, $types, $values] = $m;

                                if ($swapped) {
                                    [$styles, $types] = [$types, $styles];
                                }

                                $row  = [];
                                $next = 0;

                                foreach ($letters as $i => $letter) {
                                    if ($letter === null) {
                                        break;   // the match at the end
                                    }

                                    $c = $columns[$letter] ??= $this->columnIndex($letter);

                                    if ($c !== $next) {
                                        if ($c < $next) {
                                            throw $this->error($letter . $n, 'cells are out of order');
                                        }

                                        for (; $next < $c; $next++) {
                                            $row[] = null;
                                        }
                                    }

                                    $next++;
                                    $value = $values[$i];

                                    if ($value === null) {
                                        $row[] = null;
                                        continue;
                                    }

                                    $type = $types[$i];

                                    if ($type === null || $type === 'n') {
                                        if (!is_numeric($value)) {
                                            $row[] = $value === '' ? null : throw $this->error($letter . $n, 'invalid number "' . $value . '"');
                                        } elseif ($checked && ($dates[(int) $styles[$i]] ?? throw $this->error($letter . $n, 'unknown cell style'))) {
                                            $row[] = $this->days[$value] ?? $this->date($value);
                                        } else {
                                            $value += 0;

                                            // Google Sheets writes 5 as "5.0".
                                            if (is_float($value) && $value < 1e15 && $value > -1e15 && $value === floor($value)) {
                                                $value = (int) $value;
                                            }

                                            $row[] = $value;
                                        }
                                    } elseif ($type === 's') {
                                        $pool ??= $table->load();
                                        $row[]  = $pool[$value] ?? $this->shared($value, $letter . $n);
                                    } elseif ($type === 'inlineStr' || $type === 'str') {
                                        $row[] = $plain ? $value : Xml::text($value);
                                    } else {
                                        $row[] = $this->other($type, $value, $letter . $n);
                                    }
                                }

                                $number = $n;

                                yield $n => $row;
                                continue;
                            }
                        }
                    }

                    foreach ($this->scan($xml . $rowEnd, $prefix, $number, $dates) as $n => $row) {
                        $number = $n;

                        yield $n => $row;
                    }
                }
            }
        } catch (Problem $e) {
            // The XML scanner does not know where it is.
            throw $e->at($this->name . ($number === 0 ? '' : ' after row ' . $number));
        }
    }

    /**
     * Cuts the sheet's XML into blocks of complete rows.
     *
     * @return Generator<int, array{string, string, non-empty-string|null}> XML, namespace prefix, end tag of
     *     a row (null for what follows the last one)
     */
    private function blocks(): Generator
    {
        $buffer = '';
        $prefix = '';
        $rowEnd = '</row>';
        $close  = '</sheetData';
        $state  = 0;   // 0 before, 1 inside, 2 after <sheetData>

        foreach (Xml::stream($this->zip->read($this->part, $this->partLimit)) as $piece) {
            if ($state === 2) {
                continue;   // read on: the checksum covers the whole part
            }

            // Only new text is searched, or a huge row would take quadratic time.
            $from    = max(0, strlen($buffer) - max(strlen($rowEnd), strlen($close)));
            $buffer .= $piece;

            if ($state === 0) {
                if (preg_match('~<((?:[^\s:/<>]++:)?)sheetData(?:\s[^<>]*)?(/?)>~', $buffer, $m, PREG_OFFSET_CAPTURE) !== 1) {
                    if (strlen($buffer) > Xml::MAX_PIECE) {
                        throw $this->error('', 'no row data found');
                    }

                    continue;
                }

                $state = $m[2][0] === '' ? 1 : 2;

                if ($state === 2) {
                    continue;
                }

                $prefix = $m[1][0];
                $rowEnd = '</' . $prefix . 'row>';
                $close  = '</' . $prefix . 'sheetData';
                $buffer = substr($buffer, $m[0][1] + strlen($m[0][0]));
                $from   = 0;
            }

            $last = strrpos($buffer, $rowEnd, $from);

            if ($last !== false) {
                $last  += strlen($rowEnd);
                $block  = substr($buffer, 0, $last);
                $buffer = substr($buffer, $last);
                $from   = 0;

                Xml::assertUtf8($block);

                yield [$block, $prefix, $rowEnd];
            }

            $end = strpos($buffer, $close, $from);

            if ($end !== false) {
                $state = 2;
                $rest  = substr($buffer, 0, $end);

                // What follows the last `</row>`: at most empty rows.
                if (trim($rest) !== '') {
                    Xml::assertUtf8($rest);

                    yield [$rest, $prefix, null];
                }

                $buffer = '';
            } elseif (strlen($buffer) > Xml::MAX_PIECE) {
                throw Problem::limit('a row is too long')->at($this->name);
            }
        }

        if ($state !== 2) {
            throw $this->error('', 'the row data is truncated');
        }
    }

    /**
     * Any well-formed rows, tag by tag.
     *
     * @param list<bool> $dates
     * @return Generator<int, list<string|int|float|bool|DateTimeImmutable|CellError|null>>
     */
    private function scan(string $xml, string $prefix, int $number, array $dates): Generator
    {
        $row      = [];
        $column   = 0;
        $inRow    = false;
        $cell     = null;    // attributes of the open cell
        $value    = null;
        $phonetic = false;
        $length   = strlen($prefix);

        foreach (Xml::tags($xml) as [$kind, $name, $raw, $text]) {
            $local = $prefix === '' ? $name : (str_starts_with($name, $prefix) ? substr($name, $length) : '');

            if ($kind === 1 && trim($text) !== '' && ($local === 'row' || $local === 'c' || $local === 'is')) {
                throw $this->error('', 'stray text in row ' . $number);
            }

            if ($local === 'row') {
                if ($kind !== 0) {
                    if ($inRow) {
                        throw $this->error('', 'malformed row after row ' . $number);
                    }

                    $r = Xml::attributes($raw)['r'] ?? (string) ($number + 1);
                    $n = ctype_digit($r) ? (int) $r : 0;

                    if ($n <= $number || $n > XlsxSheet::MAX_ROWS) {
                        throw $this->error('', 'invalid row number "' . $r . '" after row ' . $number);
                    }

                    $number = $n;
                    $row    = [];
                    $column = 0;
                    $inRow  = true;
                }

                if ($kind !== 1) {
                    if (!$inRow || $cell !== null) {
                        throw $this->error('', 'malformed row after row ' . $number);
                    }

                    $inRow = false;

                    yield $number => $row;
                }
            } elseif ($local === 'c') {
                if ($kind !== 0) {
                    if (!$inRow || $cell !== null) {
                        throw $this->error('', 'a misplaced cell after row ' . $number);
                    }

                    $cell  = Xml::attributes($raw);
                    $value = null;
                    $ref   = $cell['r'] ?? null;
                    $c     = $column;

                    if ($ref !== null) {
                        if (preg_match('/^([A-Z]+)[0-9]+$/', $ref, $m) !== 1) {
                            throw $this->error('', 'malformed cell reference in row ' . $number);
                        }

                        $c = $this->columnIndex($m[1]);
                    }

                    if ($c < $column || $c >= XlsxSheet::MAX_COLUMNS) {
                        throw $this->error($ref ?? '', 'cells are out of order');
                    }

                    for (; $column < $c; $column++) {
                        $row[] = null;
                    }
                }

                if ($kind !== 1) {
                    $row[] = $value === null || $cell === null
                        ? null
                        : $this->value($cell['t'] ?? 'n', $value, $cell['s'] ?? '0', $dates, XlsxWriter::columnLetter($column) . $number);

                    $cell = null;
                    $column++;
                }
            } elseif ($cell !== null) {
                if ($local === 'rPh') {
                    $phonetic = $kind === 1;
                } elseif ($kind === 1 && ($local === 'v' || ($local === 't' && !$phonetic))) {
                    $value = ($value ?? '') . Xml::text($text);
                }
            }
        }

        if ($inRow) {
            throw $this->error('', 'row ' . $number . ' is truncated');
        }
    }

    /**
     * @param string     $value decoded text
     * @param list<bool> $dates
     */
    private function value(string $type, string $value, string $style, array $dates, string $ref): string|int|float|bool|DateTimeImmutable|CellError|null
    {
        switch ($type) {
            case 'inlineStr':
            case 'str':
                return $value;

            case 's':
                $this->strings->load();

                return $this->shared(trim($value), $ref);

            case 'n':
                $value = trim($value);

                if ($value === '') {
                    return null;
                }

                if (!is_numeric($value)) {
                    throw $this->error($ref, 'invalid number "' . $value . '"');
                }

                if ($dates === []) {
                    return self::number($value);
                }

                return ($dates[(int) $style] ?? throw $this->error($ref, 'unknown cell style')) ? $this->date($value) : self::number($value);

            default:
                return $this->other($type, $value, $ref);
        }
    }

    /** The rarer cell types. */
    private function other(string $type, string $value, string $ref): bool|float|DateTimeImmutable|CellError|null
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return match ($type) {
            'b' => match ($value) {
                '1', 'true'  => true,
                '0', 'false' => false,
                default      => throw $this->error($ref, 'invalid boolean "' . $value . '"'),
            },
            'e'     => $this->errors[$value] ?? $this->cellError($value),
            'd'     => $this->isoDate($value, $ref),
            default => throw $this->error($ref, 'unknown cell type "' . $type . '"'),
        };
    }

    private function cellError(string $value): CellError
    {
        $error = new CellError(Xml::text($value));

        // Excel has about a dozen; do not let a file fill memory with others.
        if (count($this->errors) < self::MAX_CACHED_ERRORS) {
            $this->errors[$value] = $error;
        }

        return $error;
    }

    private function shared(string $number, string $ref): string
    {
        try {
            return $this->strings->get($number);
        } catch (Problem $e) {
            throw $e->at($this->name . '!' . $ref);
        }
    }

    /**
     * A whole number is an int, however it is written (`5`, `5.0`, `5E0`),
     * as far as Excel's 15 digits are exact. `rows()` has a copy of this.
     *
     * @param numeric-string $value
     */
    private static function number(string $value): int|float
    {
        $number = $value + 0;

        return is_float($number) && abs($number) < 1e15 && $number === floor($number) ? (int) $number : $number;
    }

    /**
     * Serial number → date, or the number itself when it is not a date.
     *
     * @param numeric-string $value
     */
    private function date(string $value): DateTimeImmutable|int|float
    {
        $serial = (float) $value + ($this->date1904 ? self::DAYS_1904 : 0);

        // Also keeps the integer arithmetic below in range.
        if ($serial < ($this->date1904 ? self::DAYS_1904 : 0) || $serial > XlsxSheet::MAX_DATE_SERIAL + 1) {
            return self::number($value);
        }

        // Whole milliseconds: 23:59:59.9999 belongs to the next day.
        $day  = (int) floor($serial);
        $ms   = (int) round(($serial - $day) * self::MS_PER_DAY);

        if ($ms === self::MS_PER_DAY) {
            $day++;
            $ms = 0;
        }

        // 0 is a time without a date; 60 is 1900-02-29, which never existed.
        if ($day === 0 || $day === 60 || $day > XlsxSheet::MAX_DATE_SERIAL) {
            return self::number($value);
        }

        $days = $day - XlsxSheet::UNIX_EPOCH_SERIAL + ($day < 60 ? 1 : 0);
        $date = $this->midnight->setDate(1970, 1, 1 + $days);

        if ($ms !== 0) {
            $seconds = intdiv($ms, 1000);

            return $date->setTime(intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60, $ms % 1000 * 1000);
        }

        if (count($this->days) >= self::MAX_CACHED_DAYS) {
            $this->days = [];
        }

        return $this->days[$value] = $date;
    }

    /** ISO 8601 cells (`t="d"`), which Excel writes in Strict files. */
    private function isoDate(string $value, string $ref): DateTimeImmutable|float
    {
        if (
            preg_match('/^(?:(\d{4})-(\d\d)-(\d\d))?(?:T?(\d\d):(\d\d)(?::(\d\d)(\.\d+)?)?)?(?:Z|[+-]\d\d:\d\d)?$/', $value, $m, PREG_UNMATCHED_AS_NULL) !== 1
            || ($m[1] === null && $m[4] === null)
            || ($m[1] !== null && !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59
        ) {
            throw $this->error($ref, 'invalid date "' . $value . '"');
        }

        $micro = (int) round((float) ('0' . $m[7]) * 1_000_000);

        if ($m[1] === null) {
            return ((int) $m[4] * 3600 + (int) $m[5] * 60 + (int) $m[6] + $micro / 1_000_000) / 86_400;
        }

        return $this->midnight
            ->setDate((int) $m[1], (int) $m[2], (int) $m[3])
            ->setTime((int) $m[4], (int) $m[5], (int) $m[6], $micro);
    }

    /** Letters → column number from 0. */
    private function columnIndex(string $letters): int
    {
        if (isset($this->columns[$letters])) {
            return $this->columns[$letters];
        }

        $index = 0;

        if (strlen($letters) <= 3) {
            for ($i = 0; $i < strlen($letters); $i++) {
                $index = $index * 26 + ord($letters[$i]) - 64;
            }
        }

        if ($index < 1 || $index > XlsxSheet::MAX_COLUMNS) {
            throw $this->error('', 'invalid column "' . substr($letters, 0, 20) . '"');
        }

        return $this->columns[$letters] = $index - 1;
    }

    private function error(string $ref, string $problem): InvalidFileException|UnsupportedFileException|LimitExceededException
    {
        return Problem::invalid($problem)->at($this->name . ($ref === '' ? '' : '!' . $ref));
    }
}
