<?php

declare(strict_types=1);

namespace Tamga;

use DeflateContext;
use HashContext;
use LogicException;
use OverflowException;
use RuntimeException;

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
 * - No ZIP64: an entry, or the archive, larger than 4 GiB is refused with an
 *   `OverflowException` rather than written corrupt.
 *
 * @internal
 */
final class ZipOutput
{
    private const LIMIT = 0xFFFF_FFFF;

    private const VERSION = 20;

    private const FLAG_UTF8 = 0x0800;

    private const FLAG_DESCRIPTOR = 0x0008;

    private const METHOD_STORE = 0;

    private const METHOD_DEFLATE = 8;

    /** @var resource */
    private $out;

    private int $offset = 0;

    private readonly int $dosTime;

    private readonly int $dosDate;

    /** @var list<array{name: string, flags: int, method: int, crc: int, compressed: int, size: int, offset: int}> */
    private array $entries = [];

    /** @var array{name: string, flags: int, method: int, crc: int, offset: int, expected: int|null}|null */
    private ?array $open = null;

    private ?DeflateContext $deflate = null;

    private ?HashContext $hash = null;

    private int $size = 0;

    private int $compressed = 0;

    /**
     * @param resource $out   writable stream
     * @param int      $level deflate level 1–9, or 0 to store
     */
    public function __construct($out, private readonly int $level)
    {
        $this->out = $out;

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

        $this->localHeader($name, self::FLAG_UTF8, $method, $crc, strlen($body), strlen($data));
        $this->put($body);
        $this->record($name, self::FLAG_UTF8, $method, $crc, strlen($body), strlen($data), $offset);
    }

    /**
     * Starts a streamed entry. When storing (level 0) the CRC-32 and size of
     * the content that will follow must be given.
     */
    public function begin(string $name, ?int $crc = null, ?int $size = null): void
    {
        $this->assertNoOpenEntry();

        $offset           = $this->offset;
        $this->size       = 0;
        $this->compressed = 0;

        if ($this->level === 0) {
            if ($crc === null || $size === null) {
                throw new LogicException('A stored entry needs its CRC-32 and size up front.');
            }

            $this->localHeader($name, self::FLAG_UTF8, self::METHOD_STORE, $crc, $size, $size);
            $this->open = ['name' => $name, 'flags' => self::FLAG_UTF8, 'method' => self::METHOD_STORE, 'crc' => $crc, 'offset' => $offset, 'expected' => $size];

            return;
        }

        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => $this->level]);

        if ($deflate === false) {
            throw new RuntimeException('Cannot initialise deflate.');
        }

        $flags         = self::FLAG_UTF8 | self::FLAG_DESCRIPTOR;
        $this->deflate = $deflate;
        $this->hash    = hash_init('crc32b');

        $this->localHeader($name, $flags, self::METHOD_DEFLATE, 0, 0, 0);
        $this->open = ['name' => $name, 'flags' => $flags, 'method' => self::METHOD_DEFLATE, 'crc' => 0, 'offset' => $offset, 'expected' => null];
    }

    public function write(string $data): void
    {
        if ($this->open === null) {
            throw new LogicException('No entry is open.');
        }

        if ($data === '') {
            return;
        }

        $this->size += strlen($data);

        if ($this->size > self::LIMIT) {
            throw new OverflowException('A part of the workbook exceeds 4 GiB; ZIP64 is not supported.');
        }

        if ($this->deflate === null || $this->hash === null) {
            $this->put($data);
            $this->compressed += strlen($data);

            return;
        }

        hash_update($this->hash, $data);

        $chunk = deflate_add($this->deflate, $data, ZLIB_NO_FLUSH);

        if ($chunk === false) {
            throw new RuntimeException('Deflate failed.');
        }

        $this->put($chunk);
        $this->compressed += strlen($chunk);
    }

    public function end(): void
    {
        $open = $this->open;

        if ($open === null) {
            throw new LogicException('No entry is open.');
        }

        $crc = $open['crc'];

        if ($this->deflate !== null && $this->hash !== null) {
            $chunk = deflate_add($this->deflate, '', ZLIB_FINISH);

            if ($chunk === false) {
                throw new RuntimeException('Deflate failed.');
            }

            $this->put($chunk);
            $this->compressed += strlen($chunk);

            $crc = self::crc(hash_final($this->hash, true));

            $this->put(pack('VVVV', 0x0807_4B50, $crc, $this->compressed, $this->size));
        } elseif ($open['expected'] !== $this->size) {
            throw new LogicException(sprintf('Stored entry %s: %d bytes announced, %d written.', $open['name'], $open['expected'] ?? 0, $this->size));
        }

        if ($this->compressed > self::LIMIT) {
            throw new OverflowException('A part of the workbook exceeds 4 GiB; ZIP64 is not supported.');
        }

        $this->record($open['name'], $open['flags'], $open['method'], $crc, $this->compressed, $this->size, $open['offset']);

        $this->open    = null;
        $this->deflate = null;
        $this->hash    = null;
    }

    /** Writes the central directory. The stream is left open. */
    public function finish(): void
    {
        $this->assertNoOpenEntry();

        if (count($this->entries) > 0xFFFF) {
            throw new OverflowException('Too many ZIP entries; ZIP64 is not supported.');
        }

        $start     = $this->offset;
        $directory = '';

        foreach ($this->entries as $e) {
            $directory .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x0201_4B50,
                self::VERSION,
                self::VERSION,
                $e['flags'],
                $e['method'],
                $this->dosTime,
                $this->dosDate,
                $e['crc'],
                $e['compressed'],
                $e['size'],
                strlen($e['name']),
                0,
                0,
                0,
                0,
                0,
                $e['offset'],
            ) . $e['name'];
        }

        $this->put($directory);

        if ($this->offset > self::LIMIT) {
            throw new OverflowException('The workbook exceeds 4 GiB; ZIP64 is not supported.');
        }

        $count = count($this->entries);

        $this->put(pack('VvvvvVVv', 0x0605_4B50, 0, 0, $count, $count, strlen($directory), $start, 0));
    }

    /** CRC-32 from `hash('crc32b', …, true)` bytes. */
    public static function crc(string $binary): int
    {
        $value = unpack('N', $binary);

        return is_array($value) && is_int($value[1]) ? $value[1] : 0;
    }

    private function localHeader(string $name, int $flags, int $method, int $crc, int $compressed, int $size): void
    {
        if ($this->offset > self::LIMIT) {
            throw new OverflowException('The workbook exceeds 4 GiB; ZIP64 is not supported.');
        }

        $this->put(pack(
            'VvvvvvVVVvv',
            0x0403_4B50,
            self::VERSION,
            $flags,
            $method,
            $this->dosTime,
            $this->dosDate,
            $crc,
            $compressed,
            $size,
            strlen($name),
            0,
        ) . $name);
    }

    private function record(string $name, int $flags, int $method, int $crc, int $compressed, int $size, int $offset): void
    {
        $this->entries[] = ['name' => $name, 'flags' => $flags, 'method' => $method, 'crc' => $crc, 'compressed' => $compressed, 'size' => $size, 'offset' => $offset];
    }

    private function deflateAll(string $data): string
    {
        $context    = deflate_init(ZLIB_ENCODING_RAW, ['level' => $this->level]);
        $compressed = $context === false ? false : deflate_add($context, $data, ZLIB_FINISH);

        if ($compressed === false) {
            throw new RuntimeException('Deflate failed.');
        }

        return $compressed;
    }

    private function put(string $bytes): void
    {
        $length = strlen($bytes);

        for ($done = 0; $done < $length; $done += $written) {
            $written = fwrite($this->out, $done === 0 ? $bytes : substr($bytes, $done));

            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write the workbook to its destination.');
            }
        }

        $this->offset += $length;
    }

    private function assertNoOpenEntry(): void
    {
        if ($this->open !== null) {
            throw new LogicException('Entry ' . $this->open['name'] . ' is still open.');
        }
    }
}
