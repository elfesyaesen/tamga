<?php

declare(strict_types=1);

namespace Tamga\Internal;

use DeflateContext;
use HashContext;
use Tamga\Exception\FileAccessException;
use Tamga\Exception\InvalidStateException;
use Tamga\Exception\LimitExceededException;

/**
 * Minimal streaming ZIP writer: entries are compressed while they are
 * written, straight to the output stream — no temporary archive, no seeking,
 * so the output can be `php://output`.
 *
 * - Entries whose content is known up front (`addString`) carry their sizes
 *   in the local header.
 * - Streamed, deflated entries (`begin` / `write` / `end`) use a data
 *   descriptor (general purpose flag bit 3) because the compressed size is
 *   only known at the end. Streamed STORED entries must be given their CRC and
 *   size up front instead, since a reader cannot find the end of stored data.
 * - Entries deflated in advance (`beginCompressed` / `write` / `end`) are
 *   copied as they are; their CRC and both sizes go in the local header.
 * - ZIP64 only where it is needed: an entry announced as 4 GiB or more gets
 *   ZIP64 sizes (local header, data descriptor, central directory); offsets,
 *   the directory and the entry count switch to ZIP64 when they outgrow
 *   their fields. Smaller archives are plain ZIP, because some readers
 *   handle ZIP64 badly. A streamed entry that was not announced as large
 *   but grows past 4 GiB is refused with a `LimitExceededException` rather than
 *   written corrupt.
 *
 * @internal
 */
final class ZipOutput
{
    /** Largest value of a 32-bit ZIP field; it also marks "see the ZIP64 extra field". */
    public const LIMIT = 0xFFFF_FFFF;

    private const ENTRY_LIMIT = 0xFFFF;

    private const VERSION = 20;

    private const VERSION_ZIP64 = 45;

    private const ZIP64_EXTRA = 0x0001;

    private const FLAG_UTF8 = 0x0800;

    private const FLAG_DESCRIPTOR = 0x0008;

    private const METHOD_STORE = 0;

    private const METHOD_DEFLATE = 8;

    /** @var resource */
    private $out;

    private int $offset = 0;

    private readonly int $dosTime;

    private readonly int $dosDate;

    /** @var list<array{name: string, flags: int, method: int, crc: int, compressed: int, size: int, offset: int, zip64: bool}> */
    private array $entries = [];

    /**
     * `expected`: bytes the caller will write (stored or deflated in advance);
     * `total`: the uncompressed size to record for such an entry.
     *
     * @var array{name: string, flags: int, method: int, crc: int, offset: int, expected: int|null, total: int|null, zip64: bool}|null
     */
    private ?array $open = null;

    private ?DeflateContext $deflate = null;

    private ?HashContext $hash = null;

    private int $size = 0;

    private int $compressed = 0;

    /** Values from here on need ZIP64; `LIMIT` except in tests. */
    private readonly int $zip64From;

    /**
     * @param resource $out       writable stream
     * @param int      $level     deflate level 1–9, or 0 to store
     * @param int      $zip64From sizes and offsets from this value on use ZIP64;
     *                            lowered only by tests, to exercise ZIP64 with small files
     */
    public function __construct($out, private readonly int $level, int $zip64From = self::LIMIT)
    {
        $this->out       = $out;
        $this->zip64From = max(1, min(self::LIMIT, $zip64From));

        $now           = getdate();
        $this->dosTime = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $this->dosDate = (max(0, $now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
    }

    public function stores(): bool
    {
        return $this->level === 0;
    }

    /** Adds an entry whose whole content is at hand. */
    public function addString(string $name, string $data): void
    {
        $this->assertNoOpenEntry();

        $body   = $data;
        $method = self::METHOD_STORE;

        if ($this->level > 0) {
            $body   = $this->deflateAll($data);
            $method = self::METHOD_DEFLATE;
        }

        $offset = $this->offset;
        $crc    = crc32($data);
        $zip64  = $this->needsZip64(max(strlen($body), strlen($data)));

        $this->localHeader($name, self::FLAG_UTF8, $method, $crc, strlen($body), strlen($data), $zip64);
        $this->put($body);
        $this->record($name, self::FLAG_UTF8, $method, $crc, strlen($body), strlen($data), $offset, $zip64);
    }

    /**
     * Starts a streamed entry. When storing (level 0) the CRC-32 and size of
     * the content that will follow must be given. When deflating, `$size`
     * (the uncompressed size) is optional but decides whether the entry is
     * written as ZIP64: give it for content that may reach 4 GiB.
     */
    public function begin(string $name, ?int $crc = null, ?int $size = null): void
    {
        $this->assertNoOpenEntry();

        $offset           = $this->offset;
        $this->size       = 0;
        $this->compressed = 0;

        if ($this->level === 0) {
            if ($crc === null || $size === null) {
                throw new InvalidStateException('A stored entry needs its CRC-32 and size up front.');
            }

            $zip64 = $this->needsZip64($size);

            $this->localHeader($name, self::FLAG_UTF8, self::METHOD_STORE, $crc, $size, $size, $zip64);
            $this->open = ['name' => $name, 'flags' => self::FLAG_UTF8, 'method' => self::METHOD_STORE, 'crc' => $crc, 'offset' => $offset, 'expected' => $size, 'total' => $size, 'zip64' => $zip64];

            return;
        }

        // Deflate may grow incompressible data slightly; leave room for that.
        $zip64 = $size !== null && $this->needsZip64($size + intdiv($size, 1000) + 65_536);

        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => $this->level]);

        if ($deflate === false) {
            throw new FileAccessException('Cannot initialise deflate.');
        }

        $flags         = self::FLAG_UTF8 | self::FLAG_DESCRIPTOR;
        $this->deflate = $deflate;
        $this->hash    = hash_init('crc32b');

        $this->localHeader($name, $flags, self::METHOD_DEFLATE, 0, 0, 0, $zip64);
        $this->open = ['name' => $name, 'flags' => $flags, 'method' => self::METHOD_DEFLATE, 'crc' => 0, 'offset' => $offset, 'expected' => null, 'total' => null, 'zip64' => $zip64];
    }

    /**
     * Starts an entry whose content was deflated (raw deflate) in advance:
     * `write()` copies the `$compressed` bytes as they are. `$crc` and `$size`
     * describe the uncompressed content.
     */
    public function beginCompressed(string $name, int $crc, int $size, int $compressed): void
    {
        $this->assertNoOpenEntry();

        if ($this->level === 0) {
            throw new InvalidStateException('A deflated entry cannot be added to a stored archive.');
        }

        $offset           = $this->offset;
        $this->size       = 0;
        $this->compressed = 0;
        $zip64            = $this->needsZip64(max($size, $compressed));

        $this->localHeader($name, self::FLAG_UTF8, self::METHOD_DEFLATE, $crc, $compressed, $size, $zip64);
        $this->open = ['name' => $name, 'flags' => self::FLAG_UTF8, 'method' => self::METHOD_DEFLATE, 'crc' => $crc, 'offset' => $offset, 'expected' => $compressed, 'total' => $size, 'zip64' => $zip64];
    }

    public function write(string $data): void
    {
        if ($this->open === null) {
            throw new InvalidStateException('No entry is open.');
        }

        if ($data === '') {
            return;
        }

        $this->size += strlen($data);

        if (!$this->open['zip64'] && $this->size >= $this->zip64From && $this->open['expected'] === null) {
            throw $this->unannounced($this->open['name']);
        }

        if ($this->deflate === null || $this->hash === null) {
            $this->put($data);
            $this->compressed += strlen($data);

            return;
        }

        hash_update($this->hash, $data);

        $chunk = deflate_add($this->deflate, $data, ZLIB_NO_FLUSH);

        if ($chunk === false) {
            throw new FileAccessException('Deflate failed.');
        }

        $this->put($chunk);
        $this->compressed += strlen($chunk);
    }

    public function end(): void
    {
        $open = $this->open;

        if ($open === null) {
            throw new InvalidStateException('No entry is open.');
        }

        $crc = $open['crc'];

        if ($this->deflate !== null && $this->hash !== null) {
            $chunk = deflate_add($this->deflate, '', ZLIB_FINISH);

            if ($chunk === false) {
                throw new FileAccessException('Deflate failed.');
            }

            $this->put($chunk);
            $this->compressed += strlen($chunk);

            if (!$open['zip64'] && $this->compressed >= $this->zip64From) {
                throw $this->unannounced($open['name']);
            }

            $crc = self::crc(hash_final($this->hash, true));

            // With a ZIP64 local header the descriptor's sizes are 8 bytes.
            $this->put($open['zip64']
                ? pack('VVPP', 0x0807_4B50, $crc, $this->compressed, $this->size)
                : pack('VVVV', 0x0807_4B50, $crc, $this->compressed, $this->size));
        } elseif ($open['expected'] !== $this->size) {
            throw new InvalidStateException(sprintf('Entry %s: %d bytes announced, %d written.', $open['name'], $open['expected'] ?? 0, $this->size));
        }

        $this->record($open['name'], $open['flags'], $open['method'], $crc, $this->compressed, $open['total'] ?? $this->size, $open['offset'], $open['zip64']);

        $this->open    = null;
        $this->deflate = null;
        $this->hash    = null;
    }

    /** Writes the central directory. The stream is left open. */
    public function finish(): void
    {
        $this->assertNoOpenEntry();

        $start     = $this->offset;
        $directory = '';

        foreach ($this->entries as $e) {
            // Only the values that need it move to the ZIP64 extra field, in
            // this order: size, compressed size, offset.
            $bigSize       = $e['zip64'] || $e['size'] >= $this->zip64From;
            $bigCompressed = $e['zip64'] || $e['compressed'] >= $this->zip64From;
            $bigOffset     = $e['offset'] >= $this->zip64From;
            $extra         = ($bigSize ? pack('P', $e['size']) : '')
                . ($bigCompressed ? pack('P', $e['compressed']) : '')
                . ($bigOffset ? pack('P', $e['offset']) : '');

            if ($extra !== '') {
                $this->assertZip64();
                $extra = pack('vv', self::ZIP64_EXTRA, strlen($extra)) . $extra;
            }

            $version = $extra === '' ? self::VERSION : self::VERSION_ZIP64;

            $directory .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x0201_4B50,
                $version,
                $version,
                $e['flags'],
                $e['method'],
                $this->dosTime,
                $this->dosDate,
                $e['crc'],
                $bigCompressed ? self::LIMIT : $e['compressed'],
                $bigSize ? self::LIMIT : $e['size'],
                strlen($e['name']),
                strlen($extra),
                0,
                0,
                0,
                0,
                $bigOffset ? self::LIMIT : $e['offset'],
            ) . $e['name'] . $extra;
        }

        $this->put($directory);

        $count     = count($this->entries);
        $size      = strlen($directory);
        $manyFiles = $count >= min(self::ENTRY_LIMIT, $this->zip64From);
        $bigSize   = $size >= $this->zip64From;
        $bigStart  = $start >= $this->zip64From;

        if ($manyFiles || $bigSize || $bigStart) {
            $this->assertZip64();
            $record = $this->offset;

            // ZIP64 end of central directory record, then its locator.
            $this->put(pack('VPvvVVPPPP', 0x0606_4B50, 44, self::VERSION_ZIP64, self::VERSION_ZIP64, 0, 0, $count, $count, $size, $start));
            $this->put(pack('VVPV', 0x0706_4B50, 0, $record, 1));
        }

        $this->put(pack(
            'VvvvvVVv',
            0x0605_4B50,
            0,
            0,
            $manyFiles ? self::ENTRY_LIMIT : $count,
            $manyFiles ? self::ENTRY_LIMIT : $count,
            $bigSize ? self::LIMIT : $size,
            $bigStart ? self::LIMIT : $start,
            0,
        ));
    }

    /** CRC-32 from `hash('crc32b', …, true)` bytes. */
    public static function crc(string $binary): int
    {
        $value = unpack('N', $binary);

        return is_array($value) && is_int($value[1]) ? $value[1] : 0;
    }

    /**
     * CRC-32 of A followed by B, from the CRC of A, the CRC of B and the
     * length of B (zlib's `crc32_combine`). Needs 64-bit PHP.
     */
    public static function crcCombine(int $crcA, int $crcB, int $lengthB): int
    {
        if ($lengthB <= 0) {
            return $crcA;
        }

        // Operator for one zero bit, then squared up to the bits of $lengthB.
        $odd = [0xEDB8_8320];

        for ($n = 0, $row = 1; $n < 31; $n++, $row <<= 1) {
            $odd[] = $row;
        }

        $even = self::gf2Square($odd);    // two zero bits
        $odd  = self::gf2Square($even);   // four zero bits

        do {
            $even = self::gf2Square($odd);    // first: one zero byte

            if (($lengthB & 1) === 1) {
                $crcA = self::gf2Times($even, $crcA);
            }

            $lengthB >>= 1;

            if ($lengthB === 0) {
                break;
            }

            $odd = self::gf2Square($even);

            if (($lengthB & 1) === 1) {
                $crcA = self::gf2Times($odd, $crcA);
            }

            $lengthB >>= 1;
        } while ($lengthB !== 0);

        return $crcA ^ $crcB;
    }

    /** @param list<int> $matrix */
    private static function gf2Times(array $matrix, int $vector): int
    {
        $sum = 0;

        for ($i = 0; $vector !== 0; $i++, $vector >>= 1) {
            if (($vector & 1) === 1) {
                $sum ^= $matrix[$i];
            }
        }

        return $sum;
    }

    /**
     * @param list<int> $matrix
     *
     * @return list<int>
     */
    private static function gf2Square(array $matrix): array
    {
        $square = [];

        foreach ($matrix as $column) {
            $square[] = self::gf2Times($matrix, $column);
        }

        return $square;
    }

    private function localHeader(string $name, int $flags, int $method, int $crc, int $compressed, int $size, bool $zip64): void
    {
        // A ZIP64 entry keeps both sizes in the extra field (zero when a data
        // descriptor follows) and marks the 32-bit fields.
        $extra = $zip64 ? pack('vvPP', self::ZIP64_EXTRA, 16, $size, $compressed) : '';

        $this->put(pack(
            'VvvvvvVVVvv',
            0x0403_4B50,
            $zip64 ? self::VERSION_ZIP64 : self::VERSION,
            $flags,
            $method,
            $this->dosTime,
            $this->dosDate,
            $crc,
            $zip64 ? self::LIMIT : $compressed,
            $zip64 ? self::LIMIT : $size,
            strlen($name),
            strlen($extra),
        ) . $name . $extra);
    }

    private function record(string $name, int $flags, int $method, int $crc, int $compressed, int $size, int $offset, bool $zip64): void
    {
        $this->entries[] = ['name' => $name, 'flags' => $flags, 'method' => $method, 'crc' => $crc, 'compressed' => $compressed, 'size' => $size, 'offset' => $offset, 'zip64' => $zip64];
    }

    private function needsZip64(int $size): bool
    {
        if ($size < $this->zip64From) {
            return false;
        }

        $this->assertZip64();

        return true;
    }

    /** 8-byte ZIP64 fields need 64-bit integers. */
    private function assertZip64(): void
    {
        if (PHP_INT_SIZE < 8) {
            throw new LimitExceededException('The workbook needs ZIP64 (4 GiB or more), which requires 64-bit PHP.');
        }
    }

    private function unannounced(string $name): LimitExceededException
    {
        return new LimitExceededException(sprintf('Entry %s reached 4 GiB without being announced as large; pass its size to begin().', $name));
    }

    private function deflateAll(string $data): string
    {
        $context    = deflate_init(ZLIB_ENCODING_RAW, ['level' => $this->level]);
        $compressed = $context === false ? false : deflate_add($context, $data, ZLIB_FINISH);

        if ($compressed === false) {
            throw new FileAccessException('Deflate failed.');
        }

        return $compressed;
    }

    private function put(string $bytes): void
    {
        $length = strlen($bytes);

        for ($done = 0; $done < $length; $done += $written) {
            $written = fwrite($this->out, $done === 0 ? $bytes : substr($bytes, $done));

            if ($written === false || $written === 0) {
                throw new FileAccessException('Cannot write the workbook to its destination.');
            }
        }

        $this->offset += $length;
    }

    private function assertNoOpenEntry(): void
    {
        if ($this->open !== null) {
            throw new InvalidStateException('Entry ' . $this->open['name'] . ' is still open.');
        }
    }
}
