<?php

declare(strict_types=1);

namespace Tamga;

use BackedEnum;
use DateTimeInterface;
use DeflateContext;
use HashContext;
use Stringable;
use Tamga\Exception\FileAccessException;
use Tamga\Exception\InvalidStateException;
use Tamga\Exception\InvalidValueException;
use Tamga\Exception\LimitExceededException;
use Tamga\Internal\DeflateSlot;
use Tamga\Internal\StyleRegistry;
use Tamga\Internal\Text;
use Tamga\Internal\ZipOutput;
use Throwable;

/**
 * A worksheet — streams its rows to a temporary file.
 *
 * Only column widths are kept in memory. `<cols>` / `<sheetViews>` must come
 * BEFORE `<sheetData>`, so the header can only be built when the sheet is
 * closed. Once a sheet's rows outgrow the 64 KB buffer they are therefore
 * deflated AS THEY ARE WRITTEN, as deflate streams that end in a sync flush;
 * on save the header and the footer are deflated as two more streams and all
 * are joined into one ZIP entry, their CRCs combined. The temporary file then
 * holds compressed data and saving only copies it. Only one sheet of a
 * workbook holds a deflate context (about 256 KB) at a time: see
 * `DeflateSlot`. Small sheets, stored workbooks (level 0) and 32-bit PHP
 * keep the raw XML and compress (or store) it on save.
 *
 * ── CELL VALUES ─────────────────────────────────────────────────────────
 *
 *   string             inline text (`inlineStr`); never a formula, even if it
 *                      starts with `=`; truncated to 32,767 characters; text
 *                      with line breaks is wrapped
 *   int                number; TEXT when longer than 15 digits, because Excel
 *                      would round it
 *   float              number; NaN/INF become an empty cell
 *   bool               boolean (`t="b"`) — TRUE / FALSE
 *   DateTimeInterface  Excel serial number + date format (without a date or
 *                      custom style: regional short date, plus time when
 *                      there is one);
 *                      the wall-clock time is written, time zones are not
 *                      converted; before 1900-03-01 / after 9999 it is text
 *   BackedEnum         `->value`
 *   Stringable         `(string)` as text
 *   null, ''           empty cell
 *   Cell               value + its own style
 *   anything else      InvalidValueException
 */
final class XlsxSheet
{
    public const MAX_ROWS          = 1_048_576;
    public const MAX_COLUMNS       = 16_384;
    public const MAX_CELL_TEXT     = 32_767;
    public const MAX_COLUMN_WIDTH  = 255;
    public const MAX_EXACT_INTEGER = 999_999_999_999_999;

    private const AUTO_MIN_WIDTH = 6;
    private const AUTO_MAX_WIDTH = 60;
    private const AUTO_PADDING   = 2;
    private const BOOL_WIDTH     = 6;

    /**
     * The most row XML one sheet may hold on 32-bit PHP, which cannot write
     * ZIP64. 2 MiB stay free for the sheet's header and footer (`<cols>` for
     * every column is about 1 MiB). 64-bit PHP has no such limit: larger
     * sheets are written as ZIP64.
     *
     * @internal
     */
    public const MAX_SHEET_BYTES = 0xFFFF_FFFF - 2 * 1_048_576;

    /** Rows are collected in memory up to this size, then written in one go. */
    private const BUFFER_SIZE = 65_536;

    private const READ_CHUNK = 1_048_576;

    private const SECONDS_PER_DAY = 86_400;

    /** Excel serial number of 1970-01-01. @internal */
    public const UNIX_EPOCH_SERIAL = 25_569;

    /** 1900-03-01: the first day unaffected by Excel's 1900 leap-year bug. @internal */
    public const MIN_DATE_SERIAL = 61;

    /** 9999-12-31 @internal */
    public const MAX_DATE_SERIAL = 2_958_465;

    private const HEADER = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';

    /** @var resource|null */
    private $body;

    private readonly string $bodyPath;

    /** The current deflate stream of the rows; null between streams and for raw rows. */
    private ?DeflateContext $deflate = null;

    /** Rows may be deflated as they are written (level > 0, 64-bit PHP). */
    private readonly bool $canJoin;

    /** The temporary file holds deflated rows: set by the first flush when `$canJoin`. */
    private bool $compressing = false;

    private readonly DeflateSlot $slot;

    private ?HashContext $hash = null;

    /** CRC-32 of the raw row XML, once the sheet is closed. */
    private int $bodyCrc = 0;

    /** Bytes of raw row XML that went into the deflate stream. */
    private int $deflated = 0;

    /** Deflate level of the header and footer streams. */
    private readonly int $level;

    private string $header = '';

    private string $footer = '';

    private string $buffer = '';

    private int $rowCount = 0;

    /** Bytes of row XML written so far (buffered or on disk). */
    private int $bytes = 0;

    private int $lastColumn = -1;

    /** @var array<int, int> column → widest content so far (characters) */
    private array $widths = [];

    /**
     * Formatted numbers are measured once, when the sheet is finished: per
     * column and style only the largest magnitude is kept.
     *
     * @var array<int, array<int, array<int, float>>> column → style id → [0 => largest positive, 1 => largest negative magnitude]
     */
    private array $numbers = [];

    /** @var array<int, float> column → explicit width */
    private array $fixedWidths = [];

    /** @var array<int, string> */
    private array $letters = [];

    private readonly Style $defaultStyle;

    /** @var array<string, Style> automatic date styles, by "date|bold" */
    private array $dateStyles = [];

    /** @var array<string, int> display width of a date, by `Style::$key` */
    private array $dateWidths = [];

    /** @var array<string, int> `cellXfs` index by `Style::$key`: no registry call per cell */
    private array $styleIds = [];

    /** @var array<string, string> ` s="3"` (or '') by `Style::$key` */
    private array $styleAttrs = [];

    private int $freezeRows = 0;

    private int $freezeColumns = 0;

    private ?int $filterRow = null;

    private ?string $filterRange = null;

    private bool $finished = false;

    /** The temporary file holds deflated rows (see the class comment). */
    private bool $joined = false;

    /**
     * @internal Use `XlsxWriter::addSheet()`.
     */
    public function __construct(
        private readonly StyleRegistry $styles,
        public readonly string $name,
        string $tempDir,
        int $compression = 0,
        ?DeflateSlot $slot = null,
    ) {
        $path   = @tempnam($tempDir, 'xlsx');
        $handle = $path === false ? false : fopen($path, 'wb');

        if ($path === false || $handle === false) {
            throw new FileAccessException('Cannot open a temporary file in ' . $tempDir);
        }

        $this->bodyPath     = $path;
        $this->body         = $handle;
        $this->defaultStyle = Style::default();
        $this->level        = $compression;
        $this->slot         = $slot ?? new DeflateSlot();

        // Joining the deflate streams needs crcCombine(), i.e. 64-bit integers.
        $this->canJoin = $compression > 0 && PHP_INT_SIZE >= 8;
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * Writes one row. A row is all or nothing: when a cell is invalid or a
     * limit is hit, nothing is written, the row number does not advance and
     * column widths are unaffected.
     *
     * @param iterable<mixed>                  $cells keys are ignored; cells go to A, B, C … in order
     * @param Style|array<int, Style|null>|null $style one style for the row, or styles by column index (from 0)
     */
    public function row(iterable $cells, Style|array|null $style = null): self
    {
        $this->assertOpen();

        if ($this->rowCount >= self::MAX_ROWS) {
            throw new LimitExceededException('Row limit reached: ' . self::MAX_ROWS);
        }

        $r            = $this->rowCount + 1;
        $rowStyle     = $style instanceof Style ? $style : $this->defaultStyle;
        $columnStyles = is_array($style) ? $style : [];
        $xml          = '';
        $rs           = (string) $r;   // string concat is faster than int concat per cell
        $last         = -1;
        $c            = -1;

        // Widths and number magnitudes are updated in place. These copies
        // cost nothing unless a cell changes them, and restore them when the
        // row fails, so that a row stays all or nothing.
        $widthsBefore  = $this->widths;
        $numbersBefore = $this->numbers;

        // Shortest round-trip float output needs `serialize_precision = -1`;
        // the 17 found in old php.ini files turns 0.1 into 0.10000000000000001.
        $precision = ini_get('serialize_precision');
        $swap      = $precision !== false && $precision !== '-1';

        if ($swap) {
            ini_set('serialize_precision', '-1');
        }

        try {
            foreach ($cells as $value) {
                if (++$c >= self::MAX_COLUMNS) {
                    throw new LimitExceededException('Column limit reached: ' . self::MAX_COLUMNS);
                }

                $cellStyle = $columnStyles[$c] ?? $rowStyle;

                if ($value instanceof Cell) {
                    $cellStyle = $value->style ?? $cellStyle;
                    $value     = $value->value;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                $ref = ($this->letters[$c] ??= XlsxWriter::columnLetter($c)) . $rs;

                // The two most common values go straight to their writer.
                if (is_string($value)) {
                    $piece = $this->text($ref, $c, $value, $cellStyle);
                } elseif (is_int($value) && $value <= self::MAX_EXACT_INTEGER && $value >= -self::MAX_EXACT_INTEGER) {
                    if ($cellStyle->kind === FormatKind::General) {
                        // Inlined: plain integers are the most common number cell.
                        $text = (string) $value;
                        if (strlen($text) > ($this->widths[$c] ?? 0)) {
                            $this->widths[$c] = strlen($text);
                        }
                        $piece = '<c r="' . $ref . '"' . ($this->styleAttrs[$cellStyle->key] ??= $this->styleAttr($cellStyle)) . '><v>' . $text . '</v></c>';
                    } else {
                        $piece = $this->number($ref, $c, $value, (string) $value, $cellStyle);
                    }
                } else {
                    $piece = $this->cell($ref, $c, $value, $cellStyle);
                }

                if ($piece !== '') {
                    $xml  .= $piece;
                    $last  = $c;
                }
            }

            if ($xml !== '') {
                $xml = '<row r="' . $r . '">' . $xml . '</row>';

                // 32-bit PHP cannot write ZIP64: fail at the row that crosses the
                // limit, not minutes later when the workbook is saved.
                if (PHP_INT_SIZE < 8 && $this->bytes + strlen($xml) > self::MAX_SHEET_BYTES) {
                    throw new LimitExceededException(sprintf(
                        'Sheet "%s" would exceed 4 GiB of XML at row %d, which needs ZIP64 and 64-bit PHP. Split the data across sheets or workbooks.',
                        $this->name,
                        $r,
                    ));
                }
            }
        } catch (Throwable $e) {
            $this->widths  = $widthsBefore;
            $this->numbers = $numbersBefore;

            throw $e;
        } finally {
            if ($swap) {
                ini_set('serialize_precision', (string) $precision);
            }
        }

        $this->rowCount = $r;

        if ($xml === '') {
            return $this;
        }

        $this->bytes += strlen($xml);

        // Flushed BEFORE the new row is added, so the buffer always holds the
        // last row: `close()` needs input to end the deflate stream with, as
        // PHP's deflate_add() returns nothing for an empty sync flush.
        if (strlen($this->buffer) + strlen($xml) > self::BUFFER_SIZE && $this->buffer !== '') {
            $this->flush();
        }

        $this->buffer .= $xml;

        if ($last > $this->lastColumn) {
            $this->lastColumn = $last;
        }

        return $this;
    }

    /**
     * @param iterable<iterable<mixed>>         $rows
     * @param Style|array<int, Style|null>|null $style
     */
    public function rows(iterable $rows, Style|array|null $style = null): self
    {
        foreach ($rows as $row) {
            $this->row($row, $style);
        }

        return $this;
    }

    /** An empty row. */
    public function blank(): self
    {
        return $this->row([]);
    }

    /**
     * Applies column widths EXACTLY as given (characters, 0 < w ≤ 255).
     *
     * @param array<int, int|float> $widths column (from 0) → width
     */
    public function columnWidths(array $widths): self
    {
        $this->assertOpen();

        foreach ($widths as $column => $width) {
            if ($column < 0 || $column >= self::MAX_COLUMNS) {
                throw new InvalidValueException('Invalid column: ' . $column);
            }

            if ($width <= 0 || $width > self::MAX_COLUMN_WIDTH) {
                throw new InvalidValueException(sprintf('Column width must be greater than 0 and at most %d: %s', self::MAX_COLUMN_WIDTH, $width));
            }

            $this->fixedWidths[$column] = (float) $width;
        }

        return $this;
    }

    /** Freezes the first `$rows` rows and `$columns` columns; `freeze(0)` unfreezes. */
    public function freeze(int $rows, int $columns = 0): self
    {
        $this->assertOpen();

        if ($rows < 0 || $rows >= self::MAX_ROWS || $columns < 0 || $columns >= self::MAX_COLUMNS) {
            throw new InvalidValueException('Invalid freeze range.');
        }

        $this->freezeRows    = $rows;
        $this->freezeColumns = $columns;

        return $this;
    }

    /** Adds an auto filter whose header is row `$headerRow` (from 1), down to the last row. */
    public function autoFilter(int $headerRow = 1): self
    {
        $this->assertOpen();

        if ($headerRow < 1 || $headerRow > self::MAX_ROWS) {
            throw new InvalidValueException('Invalid header row: ' . $headerRow);
        }

        $this->filterRow = $headerRow;

        return $this;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /** The auto filter range (`A1:D10`) once finished, otherwise `null`. @internal */
    public function autoFilterRange(): ?string
    {
        return $this->filterRange;
    }

    /**
     * Stops accepting rows and prepares the sheet XML around the row data.
     *
     * @internal Called by `XlsxWriter`.
     */
    public function close(): void
    {
        $this->assertOpen();

        if ($this->compressing) {
            // End the last row stream on a byte boundary without a final
            // block, so that the footer's stream can follow it.
            if ($this->buffer !== '') {
                $this->openDeflate();
                $this->put($this->buffer, ZLIB_SYNC_FLUSH);
                $this->buffer = '';
            }

            $this->deflate = null;
            $this->slot->free($this);

            $hash = $this->hash;
            $this->bodyCrc = $hash === null ? 0 : ZipOutput::crc(hash_final($hash, true));
            $this->hash    = null;
            $this->joined  = true;
        } elseif ($this->buffer !== '') {
            // Never flushed: a small sheet. Its raw XML is compressed on save,
            // without taking the deflate slot now.
            $this->put($this->buffer, ZLIB_NO_FLUSH);
            $this->buffer = '';
        }

        $body = $this->body;
        $this->finished = true;
        $this->body     = null;

        if (is_resource($body)) {
            fclose($body);
        }

        $lastColumn = XlsxWriter::columnLetter(max(0, $this->lastColumn));
        $hasData    = $this->lastColumn >= 0;

        if ($hasData && $this->filterRow !== null && $this->rowCount >= $this->filterRow) {
            $this->filterRange = 'A' . $this->filterRow . ':' . $lastColumn . $this->rowCount;
        }

        $this->header = self::HEADER
            . '<dimension ref="' . ($hasData ? 'A1:' . $lastColumn . $this->rowCount : 'A1') . '"/>'
            . $this->sheetViews()
            . $this->cols()
            . '<sheetData>';

        $this->footer = '</sheetData>'
            . ($this->filterRange === null ? '' : '<autoFilter ref="' . $this->filterRange . '"/>')
            . '</worksheet>';
    }

    /**
     * Streams the sheet XML (header + row data + footer) into `$zip` as `$name`.
     *
     * @internal Called by `XlsxWriter` after `close()`.
     */
    public function streamTo(ZipOutput $zip, string $name): void
    {
        if (!$this->finished || $this->header === '') {
            throw new InvalidStateException('The sheet must be closed before it is streamed: ' . $this->name);
        }

        clearstatcache(true, $this->bodyPath);

        if ($this->joined) {
            $this->streamJoined($zip, $name);

            return;
        }

        // The size decides whether the entry needs ZIP64 (4 GiB or more).
        $size = strlen($this->header) + (int) filesize($this->bodyPath) + strlen($this->footer);

        if ($zip->stores()) {
            // A stored entry needs its CRC and size before its data.
            $hash = hash_init('crc32b');
            hash_update($hash, $this->header);
            hash_update_file($hash, $this->bodyPath);
            hash_update($hash, $this->footer);

            $zip->begin($name, ZipOutput::crc(hash_final($hash, true)), $size);
        } else {
            $zip->begin($name, null, $size);
        }

        $zip->write($this->header);
        $this->copyBody($zip);
        $zip->write($this->footer);
        $zip->end();
    }

    private function copyBody(ZipOutput $zip): void
    {
        $in = fopen($this->bodyPath, 'rb');

        if ($in === false) {
            throw new FileAccessException('Cannot read the rows of sheet: ' . $this->name);
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, self::READ_CHUNK);

                if ($chunk === false) {
                    throw new FileAccessException('Cannot read the rows of sheet: ' . $this->name);
                }

                $zip->write($chunk);
            }
        } finally {
            fclose($in);
        }
    }

    /** Header and footer deflated now, rows already deflated: copied into one entry. */
    private function streamJoined(ZipOutput $zip, string $name): void
    {
        $header = self::deflate($this->header, ZLIB_SYNC_FLUSH, $this->level);
        $footer = self::deflate($this->footer, ZLIB_FINISH, $this->level);
        $stored = (int) filesize($this->bodyPath);

        $crc = ZipOutput::crcCombine(crc32($this->header), $this->bodyCrc, $this->deflated);
        $crc = ZipOutput::crcCombine($crc, crc32($this->footer), strlen($this->footer));

        $zip->beginCompressed(
            $name,
            $crc,
            strlen($this->header) + $this->deflated + strlen($this->footer),
            strlen($header) + $stored + strlen($footer),
        );
        $zip->write($header);
        $this->copyBody($zip);
        $zip->write($footer);
        $zip->end();
    }

    private static function deflate(string $data, int $mode, int $level): string
    {
        $context = deflate_init(ZLIB_ENCODING_RAW, ['level' => $level]);
        $out     = $context === false ? false : deflate_add($context, $data, $mode);

        if ($out === false) {
            throw new FileAccessException('Deflate failed.');
        }

        return $out;
    }

    /**
     * Deletes the temporary files; safe to call more than once.
     *
     * @internal
     */
    public function cleanup(): void
    {
        if (is_resource($this->body)) {
            fclose($this->body);
        }

        $this->body     = null;
        $this->buffer   = '';
        $this->finished = true;
        $this->deflate  = null;
        $this->slot->free($this);

        if (is_file($this->bodyPath)) {
            @unlink($this->bodyPath);
        }
    }

    private function assertOpen(): void
    {
        if ($this->finished || !is_resource($this->body)) {
            throw new InvalidStateException('The sheet is closed (the workbook was saved) and cannot be changed: ' . $this->name);
        }
    }

    /** Writes row XML to the temporary file, deflated when the rows are compressed. */
    private function put(string $xml, int $mode): void
    {
        $data = $xml;

        if ($this->deflate !== null && $this->hash !== null) {
            hash_update($this->hash, $xml);
            $this->deflated += strlen($xml);
            $data = deflate_add($this->deflate, $xml, $mode);

            if ($data === false) {
                throw new FileAccessException('Cannot compress rows of sheet: ' . $this->name);
            }
        }

        if ($data !== '' && (!is_resource($this->body) || fwrite($this->body, $data) === false)) {
            throw new FileAccessException('Cannot write rows of sheet: ' . $this->name);
        }
    }

    private function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }

        if ($this->canJoin) {
            $this->openDeflate();
        }

        $this->put($this->buffer, ZLIB_NO_FLUSH);
        $this->buffer = '';
    }

    /** Starts a row stream, taking the workbook's deflate slot. */
    private function openDeflate(): void
    {
        if ($this->deflate !== null) {
            return;
        }

        $this->slot->take($this);

        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => $this->level]);

        if ($deflate === false) {
            throw new FileAccessException('Cannot initialise deflate.');
        }

        $this->deflate     = $deflate;
        $this->hash      ??= hash_init('crc32b');
        $this->compressing = true;
    }

    /**
     * Ends the current row stream (sync flush) and frees its context, for
     * another sheet; the next flush starts a new stream.
     *
     * @internal Called by `DeflateSlot`.
     */
    public function releaseDeflate(): void
    {
        if ($this->deflate === null) {
            return;
        }

        // The buffer always holds the last row (see `row()`), and deflate_add()
        // needs input to flush: an empty sync flush returns nothing.
        if ($this->buffer === '') {
            throw new InvalidStateException('Cannot end the row stream of sheet ' . $this->name . ': nothing to flush it with.');
        }

        $this->put($this->buffer, ZLIB_SYNC_FLUSH);
        $this->buffer  = '';
        $this->deflate = null;
    }

    private function cell(string $ref, int $c, mixed $value, Style $style): string
    {
        if (is_string($value)) {
            return $this->text($ref, $c, $value, $style);
        }

        if (is_int($value)) {
            if ($value > self::MAX_EXACT_INTEGER || $value < -self::MAX_EXACT_INTEGER) {
                return $this->text($ref, $c, (string) $value, $style);
            }

            return $this->number($ref, $c, $value, (string) $value, $style);
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                return '';
            }

            return $this->number($ref, $c, $value, self::decimal($value), $style);
        }

        if (is_bool($value)) {
            if (self::BOOL_WIDTH > ($this->widths[$c] ?? 0)) {
                $this->widths[$c] = self::BOOL_WIDTH;
            }

            return '<c r="' . $ref . '"' . ($this->styleAttrs[$style->key] ??= $this->styleAttr($style)) . ' t="b"><v>' . ($value ? '1' : '0') . '</v></c>';
        }

        if ($value instanceof DateTimeInterface) {
            return $this->date($ref, $c, $value, $style);
        }

        if ($value instanceof BackedEnum) {
            return $this->cell($ref, $c, $value->value, $style);
        }

        if ($value instanceof Stringable) {
            return $this->text($ref, $c, (string) $value, $style);
        }

        throw new InvalidValueException(sprintf('Unsupported cell value at %s: %s', $ref, get_debug_type($value)));
    }

    private function text(string $ref, int $c, string $value, Style $style): string
    {
        if ($value === '') {
            return '';
        }

        $wrap = false;

        if (strlen($value) > self::MAX_CELL_TEXT) {
            $width = -1;   // the slow path below truncates it
        } elseif (preg_match('/[^\x20-\x7E]/', $value) === 0) {
            // Printable ASCII: nothing to clean, one line, one byte per character.
            $width = strlen($value);
        } elseif (preg_match('/[\x00-\x08\x0A-\x1F\x{FFFE}\x{FFFF}]/u', $value) === 0) {
            // Valid UTF-8 (`/u` fails otherwise) without control characters,
            // line breaks or non-characters: nothing to clean, one line.
            // Its width is only measured when the column has none set.
            $width = isset($this->fixedWidths[$c]) ? 0 : mb_strlen($value, 'UTF-8');
        } else {
            $width = -1;
        }

        if ($width < 0) {
            if (!Text::isClean($value)) {
                $value = Text::clean($value);
            }

            if (str_contains($value, "\r")) {
                $value = str_replace(["\r\n", "\r"], "\n", $value);
            }

            if (strlen($value) > self::MAX_CELL_TEXT) {   // bytes ≥ UTF-16 units: shorter text always fits
                $value = Text::truncate($value, self::MAX_CELL_TEXT);
            }

            if ($value === '') {
                return '';
            }

            if (str_contains($value, "\n")) {
                // Shown on several lines (wrapped), so the width is that of
                // the longest line.
                $wrap  = true;
                $width = 0;

                foreach (explode("\n", $value) as $line) {
                    $width = max($width, mb_strlen($line, 'UTF-8'));
                }
            } else {
                $width = mb_strlen($value, 'UTF-8');
            }
        }

        if ($width > ($this->widths[$c] ?? 0)) {
            $this->widths[$c] = $width;
        }

        // Escaping is only needed for < > &, and xml:space="preserve" only for
        // whitespace at either end (readers trim it otherwise) — like Excel.
        // Both cost per cell; the attribute also costs 21 bytes to compress.
        // Excel reads `_x000D_` as an escaped character, so text that looks
        // like that gets its underscore escaped. One search covers both.
        if (strpbrk($value, '<>&_') !== false) {
            $value = htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');

            if (str_contains($value, '_x')) {
                $value = preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $value) ?? $value;
            }
        }

        $attr = $wrap ? $this->styleAttr($style, true) : ($this->styleAttrs[$style->key] ??= $this->styleAttr($style));

        return '<c r="' . $ref . '"' . $attr
            . (ctype_space($value[0]) || ctype_space($value[-1]) ? ' t="inlineStr"><is><t xml:space="preserve">' : ' t="inlineStr"><is><t>')
            . $value . '</t></is></c>';
    }

    private function number(string $ref, int $c, int|float $value, string $text, Style $style): string
    {
        $id = $this->styleIds[$style->key] ??= $this->styles->id($style);

        if ($style->kind === FormatKind::General) {
            $width = strlen($text);

            if ($width > ($this->widths[$c] ?? 0)) {
                $this->widths[$c] = $width;
            }
        } elseif (!isset($this->fixedWidths[$c])) {
            $slot      = $value < 0 ? 1 : 0;
            $magnitude = abs((float) $value);

            if ($magnitude > ($this->numbers[$c][$id][$slot] ?? -1.0)) {
                $this->numbers[$c][$id][$slot] = $magnitude;
            }
        }

        return '<c r="' . $ref . '"' . ($id === 0 ? '' : ' s="' . $id . '"') . '><v>' . $text . '</v></c>';
    }

    private function date(string $ref, int $c, DateTimeInterface $value, Style $style): string
    {
        // Wall-clock time: 14:30 in Europe/Istanbul is 14:30 in Excel too.
        $wall    = $value->getTimestamp() + $value->getOffset();
        $micro   = $value->getMicrosecond();
        $hasTime = $micro !== 0 || $wall % self::SECONDS_PER_DAY !== 0;
        $serial  = ($wall + $micro / 1_000_000) / self::SECONDS_PER_DAY + self::UNIX_EPOCH_SERIAL;

        if ($serial < self::MIN_DATE_SERIAL || $serial >= self::MAX_DATE_SERIAL + 1) {
            return $this->text($ref, $c, $value->format($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d'), $style);
        }

        // A date style or an explicit custom format (`Style::format('dd.mm.yyyy')`)
        // is kept; any other style gets the regional date format.
        if (!$style->isDate() && $style->kind !== FormatKind::Custom) {
            $key   = ($hasTime ? 't' : 'd') . ($style->bold ? 'b' : '');
            $style = $this->dateStyles[$key] ??= ($hasTime ? Style::dateTime() : Style::date())->withBold($style->bold);
        }

        $text = $hasTime
            ? self::decimal(round($serial, 10))
            : (string) (intdiv($wall, self::SECONDS_PER_DAY) + self::UNIX_EPOCH_SERIAL);

        $width = $this->dateWidths[$style->key] ??= $style->displayWidth(0);

        if ($width > ($this->widths[$c] ?? 0)) {
            $this->widths[$c] = $width;
        }

        return '<c r="' . $ref . '"' . ($this->styleAttrs[$style->key] ??= $this->styleAttr($style)) . '><v>' . $text . '</v></c>';
    }

    /**
     * Shortest exact text for a finite float. `json_encode` gives that but is
     * slow (~320 ns); `(string)` is twice as fast and exact for most values,
     * so it is used whenever it reads back as the same float.
     */
    private static function decimal(float $value): string
    {
        // Whole numbers — most amounts in practice — are exact as integers.
        if ($value > -1e15 && $value < 1e15 && $value == (int) $value) {
            return (string) (int) $value;
        }

        $text = (string) $value;   // `precision` digits (14 by default)

        return (float) $text === $value ? $text : json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function styleAttr(Style $style, bool $wrap = false): string
    {
        $id = $this->styles->id($style, $wrap);

        return $id === 0 ? '' : ' s="' . $id . '"';
    }

    private function sheetViews(): string
    {
        if ($this->freezeRows === 0 && $this->freezeColumns === 0) {
            return '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
        }

        $pane = match (true) {
            $this->freezeRows > 0 && $this->freezeColumns > 0 => 'bottomRight',
            $this->freezeRows > 0                             => 'bottomLeft',
            default                                           => 'topRight',
        };

        return '<sheetViews><sheetView workbookViewId="0"><pane'
            . ($this->freezeColumns > 0 ? ' xSplit="' . $this->freezeColumns . '"' : '')
            . ($this->freezeRows > 0 ? ' ySplit="' . $this->freezeRows . '"' : '')
            . ' topLeftCell="' . XlsxWriter::columnLetter($this->freezeColumns) . ($this->freezeRows + 1) . '"'
            . ' activePane="' . $pane . '" state="frozen"/>'
            . '<selection pane="' . $pane . '"/>'
            . '</sheetView></sheetViews>';
    }

    private function cols(): string
    {
        $content = $this->widths;

        foreach ($this->numbers as $c => $byStyle) {
            foreach ($byStyle as $id => $slots) {
                $style = $this->styles->style($id);

                foreach ($slots as $slot => $magnitude) {
                    $width = $style->displayWidth($slot === 1 ? -$magnitude : $magnitude);

                    if ($width > ($content[$c] ?? 0)) {
                        $content[$c] = $width;
                    }
                }
            }
        }

        $widths = [];

        foreach ($content as $c => $w) {
            $widths[$c] = (float) max(self::AUTO_MIN_WIDTH, min(self::AUTO_MAX_WIDTH, $w + self::AUTO_PADDING));
        }

        foreach ($this->fixedWidths as $c => $w) {
            $widths[$c] = $w;
        }

        if ($widths === []) {
            return '';
        }

        ksort($widths);

        $cols = '';

        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . round($w, 2) . '" customWidth="1"/>';
        }

        return '<cols>' . $cols . '</cols>';
    }
}
