<?php

declare(strict_types=1);

namespace Tamga;

use DateTimeZone;
use Tamga\Exception\InvalidFileException;
use Tamga\Exception\InvalidValueException;
use Tamga\Internal\Problem;
use Tamga\Internal\SharedStrings;
use Tamga\Internal\Xml;
use Tamga\Internal\ZipInput;

/**
 * Dependency-free, streaming .xlsx reader.
 *
 *     $book = new XlsxReader('orders.xlsx');
 *
 *     foreach ($book->sheet('Orders')->rows() as $number => $row) {
 *         // [1001, DateTimeImmutable, 'Ayşe', 49.9]
 *     }
 *
 * See `SheetReader` for the values and `Import` for reading by column header.
 *
 * ── DAMAGED AND HOSTILE FILES ───────────────────────────────────────────
 *
 * Whatever cannot be read correctly raises an `InvalidFileException`,
 * `UnsupportedFileException` or `LimitExceededException`. Rows are
 * handed out while the file is being read, so damage near the end shows after
 * the rows before it: call `verify()` first, or import in a transaction, when
 * that matters. A loop that is left early has not been verified.
 *
 * Everything a file can make large has a limit: the cells of a row, the XML of
 * a row (16 MiB), the number of styles, sheets and parts, the strings kept in
 * memory. `$maxPartBytes` and `$maxTotalBytes` bound the time spent on a file
 * that expands enormously. Lower them for uploads.
 */
final class XlsxReader
{
    public const DEFAULT_STRING_MEMORY = 33_554_432;

    /** 16 GiB (on 32-bit PHP: no limit of its own). */
    public const DEFAULT_MAX_PART_BYTES = PHP_INT_SIZE < 8 ? PHP_INT_MAX : 17_179_869_184;

    /** 32 GiB (on 32-bit PHP: no limit of its own). */
    public const DEFAULT_MAX_TOTAL_BYTES = PHP_INT_SIZE < 8 ? PHP_INT_MAX : 34_359_738_368;

    /** @internal Limit for the workbook, its relationships and its styles. */
    public const MAX_PART = 33_554_432;

    private readonly ZipInput $zip;

    /** @var list<SheetReader> */
    private array $sheets = [];

    /** @var list<string> parts used, besides the workbook itself */
    private array $parts = [];

    /**
     * @param string|null       $tempDir       where a large string table is kept (default: the system temp directory)
     * @param DateTimeZone|null $timezone      time zone of the dates read (default: PHP's)
     * @param int               $stringMemory  bytes of shared strings kept in memory before they move to disk
     * @param int               $maxPartBytes  the most one sheet, or the string table, may expand to
     * @param int               $maxTotalBytes the most the whole file may expand to
     */
    public function __construct(
        string $path,
        ?string $tempDir = null,
        ?DateTimeZone $timezone = null,
        int $stringMemory = self::DEFAULT_STRING_MEMORY,
        private readonly int $maxPartBytes = self::DEFAULT_MAX_PART_BYTES,
        int $maxTotalBytes = self::DEFAULT_MAX_TOTAL_BYTES,
    ) {
        if ($stringMemory < 0 || $maxPartBytes < 1 || $maxTotalBytes < 1) {
            throw new InvalidValueException('Memory and size limits must be positive.');
        }

        $this->zip = new ZipInput($path, $maxTotalBytes);

        try {
            $this->open($path, $tempDir, $timezone, $stringMemory);
        } catch (Problem $e) {
            throw $e->at($path);
        }
    }

    private function open(string $path, ?string $tempDir, ?DateTimeZone $timezone, int $stringMemory): void
    {
        $workbook = null;

        foreach ($this->relationships('') as [$type, $target]) {
            if ($type === 'officeDocument') {
                $workbook = $target;
                break;
            }
        }

        if ($workbook === null || !$this->zip->has($workbook)) {
            throw new InvalidFileException('Not an .xlsx file (no workbook inside): ' . $path);
        }

        if (str_ends_with(strtolower($workbook), '.bin')) {
            throw Problem::unsupported('it is in the binary .xlsb format');
        }

        $relationships = $this->relationships($workbook);
        $strings       = null;
        $styles        = null;

        foreach ($relationships as [$type, $target]) {
            if ($type === 'sharedStrings') {
                $strings = $target;
            } elseif ($type === 'styles') {
                $styles = $target;
            }
        }

        $date1904 = false;
        $found    = [];

        foreach (Xml::document($this->zip->contents($workbook, self::MAX_PART)) as [$kind, $name, $raw]) {
            if ($kind === 0) {
                continue;
            }

            if ($name === 'workbookPr') {
                $date1904 = in_array(Xml::attributes($raw)['date1904'] ?? '0', ['1', 'true'], true);
            } elseif ($name === 'sheet') {
                if (count($found) >= Xml::MAX_ITEMS) {
                    throw Problem::limit('the workbook has too many sheets');
                }

                $attributes = Xml::attributes($raw);
                $id         = null;

                foreach ($attributes as $attribute => $value) {
                    // `r:id`, whatever the prefix is.
                    if (str_ends_with($attribute, ':id')) {
                        $id = $value;
                    }
                }

                [$type, $target] = $relationships[$id ?? ''] ?? throw Problem::invalid('a sheet of the workbook is missing: ' . ($attributes['name'] ?? ''));

                if ($type === 'worksheet') {   // not a chart sheet
                    $found[] = [Xml::unescape($attributes['name'] ?? ''), $target];
                }
            }
        }

        $table = new SharedStrings($this->zip, $strings, $tempDir ?? sys_get_temp_dir(), $stringMemory, $this->maxPartBytes);

        foreach ($found as [$name, $target]) {
            $this->sheets[] = new SheetReader($name, $this->zip, $target, $table, $styles, $date1904, $this->maxPartBytes, $timezone);
            $this->parts[]  = $target;
        }

        foreach ([$strings, $styles] as $part) {
            if ($part !== null) {
                $this->parts[] = $part;
            }
        }
    }

    /** @return list<string> names of the worksheets, hidden ones included, in workbook order */
    public function sheetNames(): array
    {
        return array_map(static fn (SheetReader $s): string => $s->name, $this->sheets);
    }

    /** A worksheet by name or by position (from 0); the first one by default. */
    public function sheet(string|int $sheet = 0): SheetReader
    {
        foreach ($this->sheets as $i => $candidate) {
            if ($sheet === $i || $sheet === $candidate->name) {
                return $candidate;
            }
        }

        throw new InvalidValueException(sprintf(
            'The workbook has no sheet %s; its sheets are: %s.',
            is_int($sheet) ? 'number ' . $sheet : '"' . $sheet . '"',
            implode(', ', $this->sheetNames()),
        ));
    }

    /**
     * Decompresses every part the reader uses and compares its checksum,
     * without parsing rows. Throws an `InvalidFileException` when the file
     * is damaged; use it when no row may be processed before that is known.
     */
    public function verify(): void
    {
        foreach ($this->parts as $part) {
            foreach ($this->zip->read($part, $this->maxPartBytes) as $_) {
                // reading is checking
            }
        }
    }

    /**
     * Relationships of a part ('' = the package).
     *
     * @return array<string, array{string, string}> id → last segment of the type, part name
     */
    private function relationships(string $part): array
    {
        $slash  = strrpos($part, '/');
        $folder = $slash === false ? '' : substr($part, 0, $slash + 1);
        $file   = $folder . '_rels/' . substr($part, strlen($folder)) . '.rels';
        $out    = [];

        if (!$this->zip->has($file)) {
            return [];
        }

        foreach (Xml::document($this->zip->contents($file, self::MAX_PART)) as [$kind, $name, $raw]) {
            if ($kind === 0 || $name !== 'Relationship') {
                continue;
            }

            if (count($out) >= Xml::MAX_ITEMS) {
                throw Problem::limit('the file has too many relationships');
            }

            $attributes = Xml::attributes($raw);

            if (($attributes['TargetMode'] ?? '') === 'External') {
                continue;
            }

            $type   = $attributes['Type'] ?? '';
            $target = $attributes['Target'] ?? '';

            $out[$attributes['Id'] ?? ''] = [
                substr($type, (int) strrpos($type, '/') + 1),
                self::resolve(str_starts_with($target, '/') ? $target : $folder . $target),
            ];
        }

        return $out;
    }

    /** Resolves `.` and `..` in a part name. */
    private static function resolve(string $path): string
    {
        $out = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } elseif ($segment !== '' && $segment !== '.') {
                $out[] = $segment;
            }
        }

        return implode('/', $out);
    }
}
