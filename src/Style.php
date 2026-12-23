<?php

declare(strict_types=1);

namespace Tamga;

use Tamga\Exception\InvalidValueException;


/**
 * Immutable cell style: bold + number format.
 *
 *     Style::number(6)               #,##0.000000
 *     Style::percent(2)->withBold()  bold 0.00%
 *     Style::date()                  the reader's short date (15.01.2026, 1/15/2026 …)
 *     Style::date('yyyy-mm-dd')      a fixed pattern
 *     Style::format('#,##0.00 "₺"')  any Excel format code
 *
 * The constructor is private and decimals are clamped to 0–10, so an invalid
 * style cannot be built. Styles that look the same become a single entry in
 * `styles.xml`.
 */
final readonly class Style
{
    public const MAX_DECIMALS = 10;

    /** Built-in "short date" format: follows the regional settings of whoever opens the file. @internal */
    public const BUILTIN_DATE = 14;

    /** Built-in "short date + time" format, also regional. @internal */
    public const BUILTIN_DATE_TIME = 22;

    private const MAX_PATTERN_LENGTH = 255;

    /** Excel allows positive;negative;zero;text. */
    private const MAX_SECTIONS = 4;

    /** Identifies the appearance; equal for styles that render identically. @internal */
    public string $key;

    private ?string $code;

    /** @var list<string> sections of a custom format code, for `displayWidth()` */
    private array $sections;

    private function __construct(
        public bool $bold,
        /** @internal */
        public FormatKind $kind,
        /** @internal */
        public int $decimals,
        /** @internal */
        public ?string $pattern,
        /** @internal */
        public ?int $builtinFormat,
    ) {
        $fraction = $decimals > 0 ? '.' . str_repeat('0', $decimals) : '';

        $this->code = match ($kind) {
            FormatKind::General => null,
            FormatKind::Number  => '#,##0' . $fraction,
            FormatKind::Percent => '0' . $fraction . '%',
            FormatKind::Date, FormatKind::Custom => $pattern,
        };

        $this->sections = $kind === FormatKind::Custom && $pattern !== null ? self::sections($pattern) : [];

        $this->key = ($bold ? 'b' : '-') . '|' . ($builtinFormat !== null ? '#' . $builtinFormat : (string) $this->code);
    }

    public static function default(): self
    {
        return new self(false, FormatKind::General, 0, null, null);
    }

    public static function bold(): self
    {
        return new self(true, FormatKind::General, 0, null, null);
    }

    /** Number with thousands separator and `$decimals` decimals. */
    public static function number(int $decimals = 2): self
    {
        return new self(false, FormatKind::Number, self::clamp($decimals), null, null);
    }

    /** Percentage (0.0715 → 7.15%) with `$decimals` decimals. */
    public static function percent(int $decimals = 2): self
    {
        return new self(false, FormatKind::Percent, self::clamp($decimals), null, null);
    }

    /**
     * Date. Without a pattern Excel shows the reader's regional short date
     * (15.01.2026 in Turkey, 1/15/2026 in the US); with one, e.g.
     * `'yyyy-mm-dd'`, everyone sees the same thing.
     */
    public static function date(?string $pattern = null): self
    {
        return $pattern === null
            ? new self(false, FormatKind::Date, 0, null, self::BUILTIN_DATE)
            : new self(false, FormatKind::Date, 0, self::validPattern($pattern), null);
    }

    /** Date + time; regional without a pattern, like `date()`. */
    public static function dateTime(?string $pattern = null): self
    {
        return $pattern === null
            ? new self(false, FormatKind::Date, 0, null, self::BUILTIN_DATE_TIME)
            : new self(false, FormatKind::Date, 0, self::validPattern($pattern), null);
    }

    /**
     * Any Excel number format code, for what the other factories do not cover:
     *
     *     Style::format('#,##0.00 "₺"')               currency: 1,234.50 ₺
     *     Style::format('00000')                      leading zeros: 00042
     *     Style::format('#,##0.00;[Red]-#,##0.00')    negative numbers in red
     *     Style::format('dd.mm.yyyy hh:mm')           also works for dates
     *
     * Put text and currency symbols in double quotes. The code is checked for
     * length, control characters, unclosed quotes or brackets and at most four
     * `;` sections; Excel checks the rest when it opens the file.
     */
    public static function format(string $code): self
    {
        if ($code === '' || strlen($code) > self::MAX_PATTERN_LENGTH) {
            throw new InvalidValueException('A format code must be 1–255 bytes long.');
        }

        if (!mb_check_encoding($code, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $code) === 1) {
            throw new InvalidValueException('A format code must be valid UTF-8 without control characters.');
        }

        self::sections($code);   // validates quotes, brackets and sections

        return new self(false, FormatKind::Custom, 0, $code, null);
    }

    public function withBold(bool $bold = true): self
    {
        return new self($bold, $this->kind, $this->decimals, $this->pattern, $this->builtinFormat);
    }

    public function isDate(): bool
    {
        return $this->kind === FormatKind::Date;
    }

    /** Custom Excel format code; `null` for General and for built-in formats. */
    public function formatCode(): ?string
    {
        return $this->builtinFormat === null ? $this->code : null;
    }

    /**
     * Approximate number of characters `$value` takes on screen in this
     * format — used for automatic column widths.
     *
     * @internal
     */
    public function displayWidth(int|float $value): int
    {
        return match ($this->kind) {
            FormatKind::General => strlen((string) $value),
            FormatKind::Number  => strlen(number_format((float) $value, $this->decimals, '.', ',')),
            FormatKind::Percent => strlen(number_format((float) $value * 100, $this->decimals, '.', ',')) + 1,
            FormatKind::Date    => match ($this->builtinFormat) {
                self::BUILTIN_DATE      => 10,
                self::BUILTIN_DATE_TIME => 16,
                default                 => strlen((string) $this->pattern),
            },
            FormatKind::Custom  => $this->customWidth((float) $value),
        };
    }

    /**
     * Width of `$value` in a custom format code: the number as the code
     * formats it (decimals, thousands separator, `%`, trailing `,` scaling)
     * plus the literal characters around it. An approximation — month names
     * and scientific notation, for example, are not spelled out.
     */
    private function customWidth(float $value): int
    {
        $section  = $value < 0 && isset($this->sections[1]) ? $this->sections[1] : $this->sections[0];
        $sign     = $value < 0 && !isset($this->sections[1]) ? 1 : 0;   // one section: Excel adds the minus sign
        $chars    = mb_str_split($section, 1, 'UTF-8');
        $count    = count($chars);
        $literal  = 0;
        $digits   = '';
        $percent  = false;

        for ($i = 0; $i < $count; $i++) {
            $ch = $chars[$i];

            switch ($ch) {
                case '"':
                    while (++$i < $count && $chars[$i] !== '"') {
                        $literal++;
                    }
                    break;

                case '\\':
                    $i++;
                    $literal++;
                    break;

                case '[':
                    // [Red], [>100]: no width. [$€-407]: the currency symbol.
                    $inner = '';

                    while (++$i < $count && $chars[$i] !== ']') {
                        $inner .= $chars[$i];
                    }

                    if (str_starts_with($inner, '$')) {
                        $literal += mb_strlen(explode('-', substr($inner, 1), 2)[0], 'UTF-8');
                    }
                    break;

                case '_':   // space as wide as the next character
                    $i++;
                    $literal++;
                    break;

                case '*':   // repeat the next character to fill the cell
                    $i++;
                    break;

                case '0':
                case '#':
                case '?':
                case '.':
                case ',':
                    $digits .= $ch;
                    break;

                case '%':
                    $percent = true;
                    $literal++;
                    break;

                default:
                    $literal++;
            }
        }

        if (strpbrk($digits, '0#?') === false) {
            // No number in the code (a date, or text only): `.` and `,` are literal.
            return $literal + strlen($digits);
        }

        // Trailing commas scale by 1000 each: #,##0, shows thousands.
        $scaled   = rtrim($digits, ',');
        $value    = abs($value) / 1000 ** (strlen($digits) - strlen($scaled));
        $parts    = explode('.', $scaled, 2);
        $decimals = isset($parts[1]) ? strlen(str_replace(',', '', $parts[1])) : 0;
        $number   = number_format($percent ? $value * 100 : $value, $decimals, '.', str_contains($parts[0], ',') ? ',' : '');

        return max($sign + strlen($number) + $literal, strlen(str_replace([',', '.'], '', $scaled)) + $literal);
    }

    /**
     * Splits a format code into its `;` sections, ignoring `;` inside quotes
     * and brackets.
     *
     * @return list<string>
     */
    private static function sections(string $code): array
    {
        $sections = [];
        $current  = '';
        $length   = strlen($code);

        for ($i = 0; $i < $length; $i++) {
            $ch = $code[$i];

            if ($ch === '"' || $ch === '[') {
                $close = strpos($code, $ch === '"' ? '"' : ']', $i + 1);

                if ($close === false) {
                    throw new InvalidValueException(sprintf('Unclosed %s in format code: %s', $ch === '"' ? 'quote' : 'bracket', $code));
                }

                $current .= substr($code, $i, $close - $i + 1);
                $i        = $close;
            } elseif ($ch === '\\' && $i + 1 < $length) {
                $current .= $ch . $code[++$i];
            } elseif ($ch === ';') {
                $sections[] = $current;
                $current    = '';
            } else {
                $current .= $ch;
            }
        }

        $sections[] = $current;

        if (count($sections) > self::MAX_SECTIONS) {
            throw new InvalidValueException('A format code has at most 4 sections separated by ";": ' . $code);
        }

        return $sections;
    }

    private static function clamp(int $decimals): int
    {
        return max(0, min(self::MAX_DECIMALS, $decimals));
    }

    private static function validPattern(string $pattern): string
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new InvalidValueException('A date pattern must be 1–255 characters long.');
        }

        return $pattern;
    }
}
