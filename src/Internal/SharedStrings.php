<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Generator;
use Tamga\Exception\FileAccessException;
use Throwable;

/**
 * The workbook's shared string table, loaded when the first cell needs it.
 *
 * Up to a memory budget the strings are a plain PHP array: the fastest lookup
 * there is. A larger table moves to a temporary file, in groups of 16
 * strings: 16 lengths, then the texts. Memory then holds one offset per group
 * (half a byte per string) and the groups used last. In file order that is
 * nearly as fast; random access costs a disk read per lookup.
 *
 * @internal
 */
final class SharedStrings
{
    private const GROUP = 16;

    /** Bytes a string takes in a PHP array besides its text, rounded up. */
    private const OVERHEAD = 64;

    /** Bytes of strings collected between writes to the temporary file. */
    private const WRITE_BUFFER = 1_048_576;

    /** Bytes of decoded groups kept in memory. */
    private const CACHE = 2_097_152;

    /** Shared strings are read whole, possibly to disk: refuse absurd tables. */
    private const MAX_BYTES = 1_073_741_824;

    private const SIMPLE = '~\G(?:<si><t(?: xml:space="preserve")?>([^<]*+)</t></si>|\z)~';

    private bool $loaded = false;

    private int $count = 0;

    /** @var list<string> strings in memory; once spilled, those of the unfinished group */
    private array $strings = [];

    private int $memory = 0;

    /** @var resource|null */
    private $file;

    private string $path = '';

    private int $fileSize = 0;

    /** 8-byte file offsets, one per group. */
    private string $index = '';

    /** @var array<int, list<string>> */
    private array $groups = [];

    private int $cached = 0;

    public function __construct(
        private readonly ZipInput $zip,
        private readonly ?string $part,
        private readonly string $tempDir,
        private readonly int $memoryLimit,
        private readonly int $partLimit,
    ) {
    }

    public function __destruct()
    {
        $this->reset();
    }

    /**
     * Loads the table and returns it, or an empty array when it is on disk:
     * use `get()` for whatever the array does not have.
     *
     * @return array<int|string, string> by index, which may be given as numeric text
     */
    public function load(): array
    {
        if (!$this->loaded) {
            $this->reset();

            try {
                $this->read();
            } catch (Throwable $e) {
                $this->reset();

                throw $e;
            }

            $this->loaded = true;
        }

        return $this->file === null ? $this->strings : [];
    }

    public function get(string $number): string
    {
        $i = ctype_digit($number) ? (int) $number : -1;

        if ($i < 0 || $i >= $this->count) {
            throw Problem::invalid('shared string ' . $number . ' does not exist');
        }

        if ($this->file === null) {
            return $this->strings[$i];
        }

        $group = $i >> 4;

        return ($this->groups[$group] ?? $this->fetch($group))[$i & 15];
    }

    private function read(): void
    {
        if ($this->part === null) {
            return;
        }

        $buffer = '';
        $end    = null;
        $prefix = '';

        foreach (Xml::stream($this->zip->read($this->part, min(self::MAX_BYTES, $this->partLimit))) as $piece) {
            $offset  = max(0, strlen($buffer) - strlen((string) $end));
            $buffer .= $piece;

            if ($end === null) {
                // The root tag, which may carry a namespace prefix.
                if (preg_match('~^\s*<((?:[^\s:/>]+:)?)sst(?:\s[^>]*)?(/?)>~', $buffer, $m) !== 1) {
                    if (strlen($buffer) > 65_536) {
                        throw Problem::invalid('Malformed shared strings.');
                    }

                    continue;
                }

                if ($m[2] !== '') {
                    $buffer = '';
                    $end    = '';
                    continue;
                }

                $end    = '</' . $m[1] . 'si>';
                $prefix = $m[1];
                $buffer = substr($buffer, strlen($m[0]));
                $offset = 0;
            }

            $last = $end === '' ? false : strrpos($buffer, $end, min($offset, strlen($buffer)));

            if ($last !== false) {
                $last += strlen($end);
                $this->add(substr($buffer, 0, $last), $prefix);
                $buffer = substr($buffer, $last);
            } elseif (strlen($buffer) > Xml::MAX_PIECE) {
                throw Problem::limit('A shared string is too long.');
            }
        }

        if ($end === null) {
            throw Problem::invalid('Malformed shared strings.');
        }

        if ($end !== '') {
            $close = strpos($buffer, '</' . $prefix . 'sst');

            if ($close === false) {
                throw Problem::invalid('The shared strings are truncated.');
            }

            $this->add(substr($buffer, 0, $close), $prefix);
        }

        if ($this->file !== null && $this->strings !== []) {
            $this->writeGroups(array_chunk($this->strings, self::GROUP));
            $this->strings = [];
        }
    }

    /** Adds the strings of a block of complete `<si>` elements. */
    private function add(string $xml, string $prefix): void
    {
        if (trim($xml) === '') {
            return;
        }

        Xml::assertUtf8($xml);

        // The empty match at `\z` proves that the pattern covered everything.
        if (
            preg_match_all(self::SIMPLE, $xml, $m, PREG_PATTERN_ORDER | PREG_UNMATCHED_AS_NULL) > 0
            && $m[1][count($m[1]) - 1] === null
        ) {
            $strings = $m[1];
            array_pop($strings);
            $plain = !str_contains($xml, '&') && !str_contains($xml, '_x') && !str_contains($xml, "\r");
        } else {
            $strings = $this->parse($xml, $prefix);
            $plain   = true;
        }

        foreach ($strings as $string) {
            $string          = $plain ? (string) $string : Xml::text((string) $string);
            $this->strings[] = $string;
            $this->memory   += self::OVERHEAD + strlen($string);
            $this->count++;

            // Checked per string: a block may hold a million empty ones.
            if ($this->memory > ($this->file === null ? $this->memoryLimit : self::WRITE_BUFFER)) {
                $this->spill();
            }
        }
    }

    /** @return Generator<int, string> */
    private function parse(string $xml, string $prefix): Generator
    {
        $text     = '';
        $phonetic = false;

        foreach (Xml::tags($xml) as [$kind, $name, , $after]) {
            if ($kind === 1 && trim($after) !== '' && ($name === $prefix . 'si' || $name === $prefix . 'r')) {
                throw Problem::invalid('Malformed shared string: text outside <t>.');
            }

            switch ($name) {
                case $prefix . 'si':
                    if ($kind === 1) {
                        $text = '';
                    } else {
                        yield $kind === 2 ? '' : $text;
                    }
                    break;

                case $prefix . 'rPh':
                    $phonetic = $kind === 1;
                    break;

                case $prefix . 't':
                    if ($kind === 1 && !$phonetic) {
                        $text .= Xml::text($after);
                    }
                    break;
            }
        }
    }

    /** Moves all complete groups to the temporary file. */
    private function spill(): void
    {
        if ($this->file === null) {
            $path = is_dir($this->tempDir) ? @tempnam($this->tempDir, 'xlsx') : false;

            if ($path === false) {
                throw new FileAccessException('Cannot create a temporary file in ' . $this->tempDir);
            }

            $this->path = $path;
            $file       = fopen($path, 'w+b');

            if ($file === false) {
                throw new FileAccessException('Cannot write file: ' . $path);
            }

            $this->file = $file;

            // Lookups read a few hundred bytes; PHP would fetch 8 KB each time.
            stream_set_read_buffer($file, 0);
        }

        $groups = array_chunk($this->strings, self::GROUP);
        $rest   = [];

        if ($groups !== [] && count($groups[count($groups) - 1]) < self::GROUP) {
            $rest = array_pop($groups);
        }

        $this->strings = $rest;
        $this->writeGroups($groups);

        // From now on this is a write buffer.
        $this->memory = 0;
    }

    /** @param list<list<string>> $groups */
    private function writeGroups(array $groups): void
    {
        $data = '';

        foreach ($groups as $group) {
            $this->index .= pack('P', $this->fileSize + strlen($data));
            $lengths      = array_pad(array_map(strlen(...), $group), self::GROUP, 0);
            $data        .= pack('V16', ...$lengths) . implode('', $group);

            if (strlen($data) > 1_048_576) {
                $this->write($data);
                $data = '';
            }
        }

        $this->write($data);
    }

    private function write(string $data): void
    {
        if ($data === '' || $this->file === null) {
            return;
        }

        if (@fwrite($this->file, $data) !== strlen($data)) {
            throw new FileAccessException('Cannot write to the temporary file (disk full?): ' . $this->path);
        }

        $this->fileSize += strlen($data);
    }

    /** @return list<string> */
    private function fetch(int $group): array
    {
        // One read for the whole group: it ends where the next one starts.
        $start = $this->offset($group);
        $size  = $this->offset($group + 1) - $start;
        $data  = $this->file !== null && fseek($this->file, $start) === 0 ? (string) fread($this->file, max(1, $size)) : '';

        // An unbuffered read may return less than asked for.
        while ($this->file !== null && strlen($data) < $size) {
            $more = fread($this->file, max(1, $size - strlen($data)));

            if ($more === false || $more === '') {
                break;
            }

            $data .= $more;
        }

        $lengths = strlen($data) === $size ? unpack('V16', $data) : false;

        if ($lengths === false) {
            throw new FileAccessException('Cannot read the temporary file: ' . $this->path);
        }

        /** @var array<int, int> $lengths */
        $strings = [];
        $at      = 4 * self::GROUP;

        foreach ($lengths as $length) {
            $strings[] = substr($data, $at, $length);
            $at       += $length;
        }

        $this->cached += $size + self::GROUP * self::OVERHEAD;

        if ($this->cached > self::CACHE) {
            $this->groups = [];
            $this->cached = $size + self::GROUP * self::OVERHEAD;
        }

        return $this->groups[$group] = $strings;
    }

    private function offset(int $group): int
    {
        if ($group * 8 >= strlen($this->index)) {
            return $this->fileSize;
        }

        $offset = unpack('P', $this->index, $group * 8);

        return is_array($offset) && is_int($offset[1]) ? $offset[1] : 0;
    }

    private function reset(): void
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }

        if ($this->path !== '') {
            @unlink($this->path);
            $this->path = '';
        }

        $this->strings  = [];
        $this->groups   = [];
        $this->index    = '';
        $this->count    = 0;
        $this->memory   = 0;
        $this->fileSize = 0;
        $this->cached   = 0;
    }
}
