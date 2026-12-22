<?php

declare(strict_types=1);

namespace Tamga\Internal;

/**
 * Text helpers.
 *
 * Excel counts lengths in UTF-16 code units: 😀 is one character but two
 * units. The sheet-name (31) and cell-text (32,767) limits are therefore
 * checked with `utf16Length`, not `mb_strlen`.
 *
 * @internal
 */
final class Text
{
    /** Removes characters that are invalid in XML 1.0 and repairs broken UTF-8 (tab and line breaks stay). */
    public static function clean(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
    }

    /** True when `$text` is valid UTF-8 without characters XML 1.0 forbids — i.e. `clean()` would not change it. */
    public static function isClean(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8')
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/', $text) === 0;
    }

    public static function utf16Length(string $text): int
    {
        // Every character outside the BMP (4-byte UTF-8) takes two units.
        return mb_strlen($text, 'UTF-8') + (int) preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);
    }

    /** Shortens to at most `$units` UTF-16 units without splitting a surrogate pair. */
    public static function truncate(string $text, int $units): string
    {
        // A UTF-16 unit never needs fewer than one UTF-8 byte.
        if (strlen($text) <= $units || self::utf16Length($text) <= $units) {
            return $text;
        }

        $out  = '';
        $used = 0;

        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $size = strlen($char) === 4 ? 2 : 1;

            if ($used + $size > $units) {
                break;
            }

            $out  .= $char;
            $used += $size;
        }

        return $out;
    }

    public static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
