<?php

declare(strict_types=1);

namespace Tamga;

use Tamga\Exception\FileAccessException;
use Tamga\Exception\InvalidStateException;
use Tamga\Exception\InvalidValueException;
use Tamga\Internal\DeflateSlot;
use Tamga\Internal\StyleRegistry;
use Tamga\Internal\Text;
use Tamga\Internal\XlsxPackage;
use Tamga\Internal\ZipOutput;

/**
 * Dependency-free, streaming .xlsx writer (Office Open XML).
 *
 * ─────────────────────────────────────────────────────────────────────────
 * Knows nothing about your application: takes cell values and styles,
 * writes a file. Needs the `zlib`, `mbstring` and `json` PHP extensions.
 *
 *     $book  = new XlsxWriter();
 *     $sheet = $book->addSheet('2026-01');
 *     $sheet->row(['Title'], Style::bold());
 *     $sheet->row(['TOTAL', new Cell(1234.5, Style::number(2))]);
 *     $book->save('/path/file.xlsx');          // or ->writeTo($stream)
 *
 * See `Export` for schema-based exports.
 *
 * ── LIFECYCLE ───────────────────────────────────────────────────────────
 *
 * A workbook starts OPEN; `save()` or `writeTo()` CLOSES it, whether or not
 * it succeeds. After that `addSheet()`, `row()` and a second `save()` throw
 * an `InvalidStateException`. Temporary files are always removed; an abandoned
 * workbook's sheets remove theirs in their destructor once nothing refers
 * to them. (The workbook's destructor does NOT close its sheets: a sheet
 * you still hold must not break because the workbook object went away.)
 *
 * ── COMPRESSION ─────────────────────────────────────────────────────────
 *
 * The ZIP container is written by Tamga itself and each sheet is compressed
 * WHILE it is copied from its row file: no sheet XML file, no temporary
 * archive, and `writeTo()` streams straight to the client. The deflate level
 * is 1 (fastest; about a third faster than zlib's default 6 for roughly a
 * quarter larger files) unless told otherwise: 6 or 9 for smaller files, 0 to
 * store without compression. A sheet of 4 GiB or more, or a workbook that
 * large, is written as ZIP64 (64-bit PHP); smaller files stay plain ZIP.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class XlsxWriter
{
    public const MAX_SHEET_NAME = 31;

    public const DEFAULT_COMPRESSION = 1;

    /** Sheet names Excel reserves for itself (case-insensitive). */
    private const RESERVED_NAMES = ['history'];

    /** @var array<int, string> */
    private static array $letters = [];

    /** @var list<XlsxSheet> */
    private array $sheets = [];

    /** One deflate context for the whole workbook (see DeflateSlot). */
    private readonly DeflateSlot $deflateSlot;

    /** @var array<string, true> lower-cased sheet names */
    private array $names;

    private readonly StyleRegistry $styles;

    private readonly string $tempDir;

    private bool $closed = false;

    /** Sizes and offsets from this value on are written as ZIP64; lowered only by tests. */
    private int $zip64From = ZipOutput::LIMIT;

    /**
     * @param string|null $tempDir     where row data is buffered (default: the system temp directory)
     * @param int         $compression deflate level 0–9 (0 = store)
     */
    public function __construct(?string $tempDir = null, private readonly int $compression = self::DEFAULT_COMPRESSION)
    {
        $dir = $tempDir ?? sys_get_temp_dir();

        if (!is_dir($dir) || !is_writable($dir)) {
            throw new InvalidValueException('Temporary directory is not writable: ' . $dir);
        }

        if ($compression < 0 || $compression > 9) {
            throw new InvalidValueException('Compression level must be between 0 and 9, ' . $compression . ' given.');
        }

        $this->tempDir = $dir;
        $this->styles      = new StyleRegistry();
        $this->names       = array_fill_keys(self::RESERVED_NAMES, true);
        $this->deflateSlot = new DeflateSlot();
    }

    /**
     * Adds a sheet. The name is fixed up to Excel's rules and made unique:
     * adding `Report` twice gives `Report (2)` the second time.
     */
    public function addSheet(string $name): XlsxSheet
    {
        $this->assertOpen();

        $sheet = new XlsxSheet($this->styles, $this->uniqueName($name), $this->tempDir, $this->compression, $this->deflateSlot);

        $this->sheets[] = $sheet;

        return $sheet;
    }

    /**
     * Writes to a temporary file in the target directory, then moves it into
     * place with a single `rename`. The file gets the usual permissions for a
     * new file (`0666` minus the umask, e.g. `0644`).
     */
    public function save(string $path): void
    {
        $this->close();

        try {
            $dir = dirname($path);

            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new FileAccessException('Cannot create directory: ' . $dir);
            }

            $tmp = $this->tempFile($dir);

            try {
                $out = fopen($tmp, 'wb');

                if ($out === false) {
                    throw new FileAccessException('Cannot write file: ' . $tmp);
                }

                try {
                    $this->build($out);
                } finally {
                    fclose($out);
                }

                // `tempnam` creates the file as 0600 and `rename` keeps that
                // mode; give it the permissions `fopen` would have, so a web
                // server running as another user can still serve the file.
                @chmod($tmp, 0666 & ~umask());

                // `rename` replaces the target (on Windows too); deleting it
                // first would leave a moment with no file at all.
                if (!@rename($tmp, $path)) {
                    throw new FileAccessException('Cannot move the file into place: ' . $path);
                }
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Streams the workbook to an open stream — e.g. `php://output` for a
     * download. Nothing is buffered: the ZIP is compressed straight into the
     * stream. Send your headers first; an I/O error midway leaves the
     * receiver with a partial file.
     *
     * @param resource $stream
     */
    public function writeTo($stream): void
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidValueException('An open, writable stream is required.');
        }

        $this->close();

        try {
            $this->build($stream);
        } finally {
            $this->cleanup();
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Column number (from 0) → letters (`A`, `Z`, `AA` … `XFD`). */
    public static function columnLetter(int $index): string
    {
        if (isset(self::$letters[$index])) {
            return self::$letters[$index];
        }

        if ($index < 0 || $index >= XlsxSheet::MAX_COLUMNS) {
            throw new InvalidValueException('Invalid column: ' . $index);
        }

        $letters = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
        }

        return self::$letters[$index] = $letters;
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new InvalidStateException('The workbook has already been saved and cannot be reused.');
        }
    }

    private function close(): void
    {
        $this->assertOpen();

        if ($this->sheets === []) {
            throw new InvalidStateException('The workbook has no sheets.');
        }

        $this->closed = true;
    }

    private function cleanup(): void
    {
        foreach ($this->sheets as $sheet) {
            $sheet->cleanup();
        }
    }

    private function tempFile(string $dir): string
    {
        $path = @tempnam($dir, 'xlsx');

        if ($path === false) {
            throw new FileAccessException('Cannot create a temporary file in ' . $dir);
        }

        return $path;
    }

    /**
     * @param resource $out
     */
    private function build($out): void
    {
        // Sheets are closed FIRST: filter ranges (workbook.xml) and the
        // formats in use (styles.xml) are only known after that.
        foreach ($this->sheets as $sheet) {
            $sheet->close();
        }

        $zip   = new ZipOutput($out, $this->compression, $this->zip64From);
        $count = count($this->sheets);

        // `[Content_Types].xml` first: some readers expect it there.
        $zip->addString('[Content_Types].xml', XlsxPackage::contentTypes($count));
        $zip->addString('_rels/.rels', XlsxPackage::rootRels());
        $zip->addString('xl/workbook.xml', XlsxPackage::workbook($this->sheets));
        $zip->addString('xl/_rels/workbook.xml.rels', XlsxPackage::workbookRels($count));
        $zip->addString('xl/styles.xml', $this->styles->xml());

        foreach ($this->sheets as $i => $sheet) {
            $sheet->streamTo($zip, 'xl/worksheets/sheet' . ($i + 1) . '.xml');
        }

        $zip->finish();
    }

    /**
     * Excel's sheet-name rules: 1–31 characters (UTF-16), no `[]:*?/\` or
     * control characters, no leading/trailing apostrophe, not `History`,
     * unique within the workbook (case-insensitive).
     */
    private function uniqueName(string $name): string
    {
        $base = preg_replace('/[\x{0}-\x{1F}\x{7F}]/u', '', Text::clean($name)) ?? '';
        $base = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '-', $base);
        $base = self::trimName(Text::truncate(self::trimName($base), self::MAX_SHEET_NAME));
        $base = $base === '' ? 'Sheet' : $base;

        $candidate = $base;

        for ($n = 2; isset($this->names[mb_strtolower($candidate, 'UTF-8')]); $n++) {
            $suffix    = ' (' . $n . ')';
            $candidate = self::trimName(Text::truncate($base, self::MAX_SHEET_NAME - strlen($suffix))) . $suffix;
        }

        $this->names[mb_strtolower($candidate, 'UTF-8')] = true;

        return $candidate;
    }

    private static function trimName(string $name): string
    {
        return trim($name, " '");
    }
}
