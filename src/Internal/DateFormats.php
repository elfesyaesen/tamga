<?php

declare(strict_types=1);

namespace Tamga\Internal;

use RuntimeException;

/**
 * Tells which cell styles show a number as a date.
 *
 * @internal
 */
final class DateFormats
{
    /**
     * @param string $styles the `styles.xml` part
     * @return list<bool> by cell style index: is it a date?
     */
    public static function read(string $styles): array
    {
        $codes  = [];
        $out    = [];
        $inside = '';

        foreach (Xml::document($styles) as [$kind, $name, $raw]) {
            if ($name === 'numFmts' || $name === 'cellXfs') {
                $inside = $kind === 1 ? $name : '';
            } elseif (count($codes) > Xml::MAX_ITEMS || count($out) > Xml::MAX_ITEMS) {
                throw new RuntimeException('The workbook has too many cell styles.');
            } elseif ($name === 'numFmt' && $kind !== 0 && $inside === 'numFmts') {
                $attributes = Xml::attributes($raw);

                $codes[(int) ($attributes['numFmtId'] ?? 0)] = Xml::unescape($attributes['formatCode'] ?? '');
            } elseif ($name === 'xf' && $kind !== 0 && $inside === 'cellXfs') {
                $id    = (int) (Xml::attributes($raw)['numFmtId'] ?? 0);
                $out[] = isset($codes[$id]) ? self::isDate($codes[$id]) : self::isBuiltinDate($id);
            }
        }

        return $out;
    }

    /**
     * True for a format that shows a point in time. Elapsed time (`[h]:mm`)
     * is an amount, not a date.
     */
    public static function isDate(string $code): bool
    {
        // Literal text: "quoted", \x, and _x / *x (padding).
        $code = preg_replace('/"[^"]*"?|[\\\\_*]./su', '', $code) ?? '';

        $sections = explode(';', $code);

        // Without conditions the first section shows positive numbers.
        if (preg_match('/\[[<>=]/', $code) !== 1) {
            $sections = [$sections[0]];
        }

        $date = false;

        foreach ($sections as $section) {
            if (preg_match('/\[(?:h+|m+|s+)\]/i', $section) === 1) {
                return false;
            }

            $section = preg_replace('/\[[^\]]*\]|General/i', '', $section) ?? '';
            $date    = $date || preg_match('/[ymdhsbg]|(?<![0#?.])e(?![+-])/i', $section) === 1;
        }

        return $date;
    }

    /** Built-in formats, including the East Asian and Thai ones that files use without defining them. */
    private static function isBuiltinDate(int $id): bool
    {
        return ($id >= 14 && $id <= 22)
            || ($id >= 27 && $id <= 36)
            || $id === 45
            || $id === 47
            || ($id >= 50 && $id <= 58)
            || ($id >= 71 && $id <= 81);
    }
}
