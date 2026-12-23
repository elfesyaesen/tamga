<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Generator;
use RuntimeException;

/**
 * Small XML scanner for the parts of an .xlsx package.
 *
 * Not a general XML parser: it knows tags, attributes and text. Comments,
 * processing instructions and CDATA are resolved by `stream()` first, so that
 * afterwards every `<` starts a tag. Document type declarations are refused
 * and only the five predefined entities and character references exist;
 * nothing external is ever loaded.
 *
 * @internal
 */
final class Xml
{
    /** The most that may be buffered while waiting for the end of a row, a string or a comment. */
    public const MAX_PIECE = 16_777_216;

    /** The most sheets, styles or relationships a file may list; Excel itself stops at about 65,000 styles. */
    public const MAX_ITEMS = 65_536;

    /** Tags in the workbook, its relationships or its styles: bounds the time a few KB of junk can take. */
    private const MAX_TAGS = 2_000_000;

    /** The longest attribute list of one tag: a short one is all these files need. */
    private const MAX_ATTRIBUTES = 65_536;

    private const NAME = '[A-Za-z_\x80-\xFF][\w:.\x80-\xFF-]*+';

    private const TAG = '~\G<(/?)(' . self::NAME . ')((?:\s++' . self::NAME . '\s*+=\s*+(?:"[^"<]*+"|\'[^\'<]*+\'))*+)\s*+(/?)>([^<]*+)~';

    /**
     * Removes the byte order mark, comments and processing instructions, and
     * turns CDATA sections into escaped text.
     *
     * @param iterable<string> $pieces
     * @return Generator<int, string>
     */
    public static function stream(iterable $pieces): Generator
    {
        $held  = '';
        $start = true;

        foreach ($pieces as $piece) {
            if ($held !== '') {
                $piece = $held . $piece;
                $held  = '';
            }

            if ($start) {
                if (strlen($piece) < 4) {
                    $held = $piece;
                    continue;
                }

                if (str_starts_with($piece, "\xEF\xBB\xBF")) {
                    $piece = substr($piece, 3);
                } elseif (str_starts_with($piece, "\xFF\xFE") || str_starts_with($piece, "\xFE\xFF") || str_contains(substr($piece, 0, 4), "\0")) {
                    throw new RuntimeException('Only UTF-8 XML is supported.');
                }

                $start = false;
            }

            if ($piece !== '' && $piece[-1] === '<') {
                $held  = '<';
                $piece = substr($piece, 0, -1);
            }

            if (str_contains($piece, '<!') || str_contains($piece, '<?')) {
                [$piece, $rest] = self::resolve($piece);
                $held           = $rest . $held;

                if (strlen($held) > self::MAX_PIECE) {
                    throw new RuntimeException('Malformed XML: a comment or CDATA section is too long.');
                }
            }

            if ($piece !== '') {
                yield $piece;
            }
        }

        if (trim($held) !== '') {
            throw new RuntimeException('Malformed XML: unexpected end.');
        }
    }

    /**
     * The tags of a complete fragment: kind (1 opens, 0 closes, 2 is empty),
     * name as written, raw attributes, raw text up to the next tag. Tags must
     * match, and text may only follow an opening tag: these files have no
     * mixed content, so anything else is damage that would lose a value.
     *
     * @return Generator<int, array{int, string, string, string}>
     */
    public static function tags(string $xml): Generator
    {
        $offset = strspn($xml, " \t\r\n");
        $length = strlen($xml);
        $open   = [];

        while ($offset < $length) {
            if (preg_match(self::TAG, $xml, $m, 0, $offset) !== 1) {
                throw new RuntimeException('Malformed XML near "' . mb_scrub(substr($xml, $offset, 40), 'UTF-8') . '".');
            }

            $offset += strlen($m[0]);
            $kind    = $m[1] !== '' ? 0 : ($m[4] !== '' ? 2 : 1);

            if ($kind === 1) {
                $open[] = $m[2];
            } elseif (($kind === 0 && ($m[3] !== '' || $m[4] !== '' || array_pop($open) !== $m[2])) || trim($m[5]) !== '') {
                throw new RuntimeException('Malformed XML near "' . mb_scrub(substr($m[0], 0, 40), 'UTF-8') . '".');
            }

            yield [$kind, $m[2], $m[3], $m[5]];
        }

        if ($open !== []) {
            throw new RuntimeException('Malformed XML: <' . $open[count($open) - 1] . '> is truncated.');
        }
    }

    /**
     * Tags of a whole small part: comments resolved, encoding checked, names
     * without their namespace prefix.
     *
     * @return Generator<int, array{int, string, string, string}>
     */
    public static function document(string $xml): Generator
    {
        $clean = '';

        foreach (self::stream([$xml]) as $piece) {
            $clean .= $piece;
        }

        self::assertUtf8($clean);

        if (substr_count($clean, '<') > self::MAX_TAGS) {
            throw new RuntimeException('A part of the workbook has too many XML tags.');
        }

        foreach (self::tags($clean) as [$kind, $name, $attributes, $text]) {
            yield [$kind, self::local($name), $attributes, $text];
        }
    }

    /** @return array<string, string> attribute name as written → decoded value */
    public static function attributes(string $raw): array
    {
        $out = [];

        if (strlen($raw) > self::MAX_ATTRIBUTES) {
            throw new RuntimeException('Malformed XML: a tag has too many attributes.');
        }

        if ($raw !== '' && preg_match_all('~([^\s=]++)\s*+=\s*+(?|"([^"]*+)"|\'([^\']*+)\')~', $raw, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [, $name, $value]) {
                $out[$name] = str_contains($value, '&') ? self::entities($value) : $value;
            }
        }

        return $out;
    }

    public static function local(string $name): string
    {
        $colon = strpos($name, ':');

        return $colon === false ? $name : substr($name, $colon + 1);
    }

    /** Raw XML text → the text Excel shows: line ends, entities, then `_xHHHH_` escapes. */
    public static function text(string $raw): string
    {
        if (str_contains($raw, "\r")) {
            $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        }

        if (str_contains($raw, '&')) {
            $raw = self::entities($raw);
        }

        return str_contains($raw, '_x') ? self::unescape($raw) : $raw;
    }

    /**
     * Decodes `_xHHHH_` (a UTF-16 code unit) in one pass: `_x005F_x000D_` is
     * the text `_x000D_`. A lone surrogate is not a character and stays as it is.
     */
    public static function unescape(string $text): string
    {
        return preg_replace_callback(
            '/_x(d[89ab][0-9a-f]{2})__x(d[c-f][0-9a-f]{2})_|_x((?!d[89a-f])[0-9a-f]{4})_/i',
            static function (array $m): string {
                if ($m[0][1] !== 'x') {
                    return $m[0];   // `_X000D_` is not an escape
                }

                $code = isset($m[3])
                    ? (int) hexdec($m[3])
                    : 0x10000 + (((int) hexdec($m[1]) - 0xD800) << 10) + ((int) hexdec($m[2]) - 0xDC00);

                return mb_chr($code, 'UTF-8') ?: $m[0];
            },
            $text,
        ) ?? throw new RuntimeException('Cannot decode text: ' . preg_last_error_msg());
    }

    public static function assertUtf8(string $xml): void
    {
        if (!mb_check_encoding($xml, 'UTF-8')) {
            throw new RuntimeException('The XML is not valid UTF-8.');
        }
    }

    private static function entities(string $text): string
    {
        return preg_replace_callback(
            '/&(?:#x([0-9A-Fa-f]{1,6});|#([0-9]{1,7});|([a-z]+);)?/',
            static fn (array $m): string => match (true) {
                isset($m[3]) => match ($m[3]) {
                    'amp'   => '&',
                    'lt'    => '<',
                    'gt'    => '>',
                    'quot'  => '"',
                    'apos'  => "'",
                    default => throw new RuntimeException('Unknown XML entity: ' . $m[0]),
                },
                isset($m[2]) => self::character((int) $m[2], $m[0]),
                isset($m[1]) => self::character((int) hexdec($m[1]), $m[0]),
                default      => throw new RuntimeException('Malformed XML: stray "&".'),
            },
            $text,
        ) ?? throw new RuntimeException('Cannot decode text: ' . preg_last_error_msg());
    }

    private static function character(int $code, string $reference): string
    {
        $char = $code === 0 ? false : mb_chr($code, 'UTF-8');

        return $char === false ? throw new RuntimeException('Invalid character reference: ' . $reference) : $char;
    }

    /** @return array{string, string} resolved XML, and the rest from an unfinished construct on */
    private static function resolve(string $xml): array
    {
        $out    = '';
        $offset = 0;

        while (preg_match('/<[!?]/', $xml, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $at    = $m[0][1];
            $out  .= substr($xml, $offset, $at - $offset);
            $head  = substr($xml, $at, 9);

            [$open, $close] = match (true) {
                str_starts_with($head, '<?')   => ['<?', '?>'],
                str_starts_with($head, '<!--') => ['<!--', '-->'],
                $head === '<![CDATA['          => ['<![CDATA[', ']]>'],
                str_starts_with('<!--', $head), str_starts_with('<![CDATA[', $head) => ['', ''],   // cut off
                default => throw new RuntimeException('Document type declarations are not allowed.'),
            };

            $end = $open === '' ? false : strpos($xml, $close, $at + strlen($open));

            if ($end === false) {
                return [$out, substr($xml, $at)];
            }

            $body = substr($xml, $at + strlen($open), $end - $at - strlen($open));

            if ($open === '<![CDATA[') {
                $out .= htmlspecialchars($body, ENT_XML1 | ENT_NOQUOTES | ENT_SUBSTITUTE, 'ISO-8859-1');
            } elseif (preg_match('/^xml\s.*?encoding\s*=\s*["\']([^"\']+)/s', $body, $e) === 1 && !in_array(strtolower($e[1]), ['utf-8', 'utf8', 'us-ascii'], true)) {
                throw new RuntimeException('Only UTF-8 XML is supported, ' . $e[1] . ' found.');
            }

            $offset = $end + strlen($close);
        }

        return [$out . substr($xml, $offset), ''];
    }
}
