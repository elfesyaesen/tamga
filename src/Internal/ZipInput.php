<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Generator;
use Tamga\Exception\FileAccessException;
use Tamga\Exception\InvalidFileException;
use Tamga\Exception\InvalidValueException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\UnsupportedFileException;

/**
 * Minimal streaming ZIP reader: entries are inflated piece by piece.
 *
 * - Sizes, offsets and CRCs come from the central directory; the local header
 *   must agree with it on the name and the compression method.
 * - An entry is checked while it is read: it may not grow past its declared
 *   size, and at the end its size and CRC-32 must match. A reader that stops
 *   early gets no such guarantee for what it has read.
 * - Deflate expands at most about 1030:1, so feeding it 4 KB at a time
 *   bounds a single piece to about 4.2 MB, whatever the file claims.
 * - Every read opens the file again and refuses a file that has changed.
 *
 * @internal
 */
final class ZipInput
{
    private const MAX_DIRECTORY = 16_777_216;

    /** Far more parts than any workbook has. */
    private const MAX_ENTRIES = 65_536;

    private const END_SIZE = 22;

    private const LOCATOR_SIZE = 20;

    private const LOCAL_SIZE = 30;

    private const LIMIT32 = 0xFFFF_FFFF;

    /** Bytes read from the file at a time; lowered only by tests. */
    private int $chunk = 4_096;

    private readonly int $fileSize;

    private readonly int $modified;

    /** @var array<string, array{name: string, offset: int, compressed: int, size: int, crc: int, method: int, flags: int}> by lower-cased name */
    private array $entries = [];

    /** @param int $maxTotal the most all parts together may expand to */
    public function __construct(private readonly string $path, int $maxTotal = PHP_INT_MAX)
    {
        if (!is_file($path)) {
            throw new InvalidValueException('File not found: ' . $path);
        }

        $file = $this->openFile();

        try {
            $stat           = fstat($file);
            $this->fileSize = $stat['size'] ?? 0;
            $this->modified = $stat['mtime'] ?? 0;

            $this->readDirectory($file);
        } finally {
            fclose($file);
        }

        // Declared sizes can be trusted here: `read()` stops at them.
        $left = $maxTotal;

        foreach ($this->entries as $entry) {
            if ($entry['size'] > $left) {
                throw $this->limit(sprintf('the file expands to more than the limit of %d bytes', $maxTotal));
            }

            $left -= $entry['size'];
        }
    }

    public function has(string $name): bool
    {
        return isset($this->entries[strtolower($name)]);
    }

    /** A whole (small) entry, checked. */
    public function contents(string $name, int $limit): string
    {
        $data = '';

        foreach ($this->read($name, $limit) as $piece) {
            $data .= $piece;
        }

        return $data;
    }

    /**
     * The entry in pieces. Size and CRC are checked once the last piece has
     * been taken, so run it to the end to be sure of the data.
     *
     * @return Generator<int, string>
     */
    public function read(string $name, int $limit): Generator
    {
        $entry = $this->entries[strtolower($name)] ?? null;

        if ($entry === null) {
            throw $this->error('missing part ' . $name);
        }

        if (($entry['flags'] & 1) !== 0) {
            throw $this->unsupported('part ' . $name . ' is encrypted');
        }

        if ($entry['method'] !== 0 && $entry['method'] !== 8) {
            throw $this->unsupported(sprintf('part %s uses unsupported compression method %d', $name, $entry['method']));
        }

        if ($entry['size'] > $limit) {
            throw $this->limit(sprintf('part %s is larger than the limit of %d bytes', $name, $limit));
        }

        $file = $this->openFile();

        try {
            $stat = fstat($file);

            if ($stat === false || $stat['size'] !== $this->fileSize || $stat['mtime'] !== $this->modified) {
                throw new FileAccessException('The file changed while it was being read: ' . $this->path);
            }

            $this->seekData($file, $entry);

            $hash    = hash_init('crc32b');
            $left    = $entry['compressed'];
            $size    = 0;
            $inflate = $entry['method'] === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
            $ended   = $inflate === null;

            if ($inflate === false) {
                throw new FileAccessException('Cannot initialise zlib.');
            }

            while ($left > 0) {
                $piece = fread($file, max(1, min($this->chunk, $left)));

                if ($piece === false || $piece === '') {
                    throw $this->error('part ' . $name . ' is truncated');
                }

                $left -= strlen($piece);

                if ($inflate !== null) {
                    $piece = @inflate_add($inflate, $piece);

                    if ($piece === false) {
                        throw $this->error('part ' . $name . ' has invalid compressed data');
                    }

                    if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                        // zlib would silently start over on anything that follows.
                        if ($left > 0 || inflate_get_read_len($inflate) !== $entry['compressed']) {
                            throw $this->error('part ' . $name . ' has data after its end');
                        }

                        $ended = true;
                    }
                }

                $size += strlen($piece);

                if ($size > $entry['size']) {
                    throw $this->error('part ' . $name . ' is larger than it declares');
                }

                hash_update($hash, $piece);

                if ($piece !== '') {
                    yield $piece;
                }
            }

            if (!$ended || $size !== $entry['size']) {
                throw $this->error('part ' . $name . ' is truncated');
            }

            if (ZipOutput::crc(hash_final($hash, true)) !== $entry['crc']) {
                throw $this->error('part ' . $name . ' is damaged (CRC mismatch)');
            }
        } finally {
            fclose($file);
        }
    }

    /** @return resource */
    private function openFile()
    {
        $file = @fopen($this->path, 'rb');

        if ($file === false) {
            throw new FileAccessException('Cannot open file: ' . $this->path);
        }

        return $file;
    }

    /**
     * Moves to the entry's data, after its local header.
     *
     * @param resource $file
     * @param array{name: string, offset: int, compressed: int, size: int, crc: int, method: int, flags: int} $entry
     */
    private function seekData($file, array $entry): void
    {
        $header = $this->bytes($file, $entry['offset'], self::LOCAL_SIZE);

        if (!str_starts_with($header, "PK\x03\x04")) {
            throw $this->error('no local header for part ' . $entry['name']);
        }

        $nameLength = self::u16($header, 26);
        $start      = $entry['offset'] + self::LOCAL_SIZE + $nameLength + self::u16($header, 28);

        if (
            self::u16($header, 8) !== $entry['method']
            || $this->bytes($file, $entry['offset'] + self::LOCAL_SIZE, $nameLength) !== $entry['name']
        ) {
            throw $this->error('the local header of part ' . $entry['name'] . ' contradicts the directory');
        }

        if ($entry['compressed'] > $this->fileSize - $start) {
            throw $this->error('part ' . $entry['name'] . ' is truncated');
        }

        fseek($file, $start);
    }

    /** @param resource $file */
    private function readDirectory($file): void
    {
        $magic = $this->fileSize >= 8 ? $this->bytes($file, 0, 8) : '';

        if ($magic === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new UnsupportedFileException('Not an .xlsx file: it is either password-protected or in the old .xls format: ' . $this->path);
        }

        $tailSize = min($this->fileSize, self::END_SIZE + 0xFFFF);
        $tail     = $this->bytes($file, $this->fileSize - $tailSize, $tailSize);
        $end      = $this->findEnd($tail);

        if ($end === null) {
            throw new InvalidFileException('Not an .xlsx file, or a truncated one: ' . $this->path);
        }

        $endOffset = $this->fileSize - $tailSize + $end;
        $count     = self::u16($tail, $end + 10);
        $size      = self::u32($tail, $end + 12);
        $offset    = self::u32($tail, $end + 16);

        if (self::u16($tail, $end + 4) !== 0 && self::u16($tail, $end + 4) !== 0xFFFF) {
            throw $this->unsupported('multi-volume archives are not supported');
        }

        if ($count === 0xFFFF || $size === self::LIMIT32 || $offset === self::LIMIT32) {
            [$count, $size, $offset] = $this->zip64End($file, $endOffset) ?? [$count, $size, $offset];
        }

        if ($size > self::MAX_DIRECTORY) {
            throw $this->limit('the ZIP directory is too large');
        }

        $directory = $this->bytes($file, $offset, $size);
        $found     = 0;

        for ($p = 0; $p < $size; $found++) {
            if ($found >= self::MAX_ENTRIES) {
                throw $this->limit('the file has too many parts');
            }

            if ($size - $p < 46 || substr($directory, $p, 4) !== "PK\x01\x02") {
                throw $this->error('the ZIP directory is damaged');
            }

            $nameLength  = self::u16($directory, $p + 28);
            $extraLength = self::u16($directory, $p + 30);
            $next        = $p + 46 + $nameLength + $extraLength + self::u16($directory, $p + 32);

            if ($next > $size) {
                throw $this->error('the ZIP directory is damaged');
            }

            $name  = substr($directory, $p + 46, $nameLength);
            $entry = [
                'name'       => $name,
                'offset'     => self::u32($directory, $p + 42),
                'compressed' => self::u32($directory, $p + 20),
                'size'       => self::u32($directory, $p + 24),
                'crc'        => self::u32($directory, $p + 16),
                'method'     => self::u16($directory, $p + 10),
                'flags'      => self::u16($directory, $p + 8),
            ];

            $entry = $this->zip64Fields($entry, substr($directory, $p + 46 + $nameLength, $extraLength));

            if ($entry['offset'] < 0 || $entry['compressed'] < 0 || $entry['size'] < 0 || $entry['offset'] > $this->fileSize) {
                throw $this->error('part ' . $name . ' lies outside the file');
            }

            // Part names are case-insensitive; some writers use backslashes.
            $key = strtolower(str_replace('\\', '/', $name));

            if (isset($this->entries[$key])) {
                throw $this->error('part ' . $name . ' occurs twice');
            }

            $this->entries[$key] = $entry;

            $p = $next;
        }

        if ($found !== $count) {
            throw $this->error('the ZIP directory is damaged');
        }
    }

    /** Position of the end-of-central-directory record: the last one whose comment ends with the file. */
    private function findEnd(string $tail): ?int
    {
        $length = strlen($tail);

        for ($p = $length - self::END_SIZE; $p >= 0; $p--) {
            $p = strrpos(substr($tail, 0, $p + 4), "PK\x05\x06");

            if ($p === false) {
                return null;
            }

            if ($p + self::END_SIZE + self::u16($tail, $p + 20) === $length) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @param resource $file
     * @return array{int, int, int}|null count, size and offset of the directory
     */
    private function zip64End($file, int $endOffset): ?array
    {
        if ($endOffset < self::LOCATOR_SIZE) {
            return null;
        }

        $locator = $this->bytes($file, $endOffset - self::LOCATOR_SIZE, self::LOCATOR_SIZE);

        if (!str_starts_with($locator, "PK\x06\x07")) {
            return null;
        }

        $record = $this->bytes($file, $this->u64($locator, 8), 56);

        if (!str_starts_with($record, "PK\x06\x06")) {
            throw $this->error('the ZIP64 directory is damaged');
        }

        return [$this->u64($record, 32), $this->u64($record, 40), $this->u64($record, 48)];
    }

    /**
     * Replaces fields that say "see the ZIP64 extra field".
     *
     * @param array{name: string, offset: int, compressed: int, size: int, crc: int, method: int, flags: int} $entry
     * @return array{name: string, offset: int, compressed: int, size: int, crc: int, method: int, flags: int}
     */
    private function zip64Fields(array $entry, string $extra): array
    {
        if ($entry['size'] !== self::LIMIT32 && $entry['compressed'] !== self::LIMIT32 && $entry['offset'] !== self::LIMIT32) {
            return $entry;
        }

        for ($p = 0; $p + 4 <= strlen($extra); $p += 4 + self::u16($extra, $p + 2)) {
            if (self::u16($extra, $p) !== 1) {
                continue;
            }

            $values = substr($extra, $p + 4, self::u16($extra, $p + 2));
            $at     = 0;

            foreach (['size', 'compressed', 'offset'] as $field) {
                if ($entry[$field] !== self::LIMIT32) {
                    continue;
                }

                if ($at + 8 > strlen($values)) {
                    throw $this->error('the ZIP64 sizes of part ' . $entry['name'] . ' are damaged');
                }

                $entry[$field] = $this->u64($values, $at);
                $at           += 8;
            }

            break;
        }

        return $entry;
    }

    /** @param resource $file */
    private function bytes($file, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }

        if ($offset < 0 || $length < 0 || $length > $this->fileSize - $offset) {
            throw $this->error('a ZIP record lies outside the file');
        }

        fseek($file, $offset);

        $data = stream_get_contents($file, $length);

        if ($data === false || strlen($data) !== $length) {
            throw new FileAccessException('Cannot read file: ' . $this->path);
        }

        return $data;
    }

    private static function u16(string $data, int $offset): int
    {
        return ord($data[$offset]) | ord($data[$offset + 1]) << 8;
    }

    private static function u32(string $data, int $offset): int
    {
        return self::u16($data, $offset) | self::u16($data, $offset + 2) << 16;
    }

    private function u64(string $data, int $offset): int
    {
        $high = self::u32($data, $offset + 4);

        if ($high < 0 || $high > 0x7FFF_FFFF || (PHP_INT_SIZE < 8 && $high !== 0)) {
            throw $this->error('a ZIP64 size is out of range');
        }

        return PHP_INT_SIZE < 8 ? self::u32($data, $offset) : self::u32($data, $offset) | $high << 32;
    }

    private function error(string $problem): InvalidFileException|UnsupportedFileException|LimitExceededException
    {
        return Problem::invalid($problem)->at($this->path);
    }

    private function unsupported(string $problem): InvalidFileException|UnsupportedFileException|LimitExceededException
    {
        return Problem::unsupported($problem)->at($this->path);
    }

    private function limit(string $problem): InvalidFileException|UnsupportedFileException|LimitExceededException
    {
        return Problem::limit($problem)->at($this->path);
    }
}
