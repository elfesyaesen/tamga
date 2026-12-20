<?php

declare(strict_types=1);

namespace Tamga;

use InvalidArgumentException;

/**
 * Immutable cell style: bold + number format.
 *
 *     Style::number(6)               #,##0.000000
 *     Style::percent(2)->withBold()  bold 0.00%
 *     Style::date()                  the reader's short date (15.01.2026, 1/15/2026 …)
 *     Style::date('yyyy-mm-dd')      a fixed pattern
 *
 * The constructor is private and decimals are clamped to 0–10, so an invalid
 * style cannot be built. Styles that look the same share the same `$key` and
 * become a single entry in `styles.xml`.
 */
final readonly class Style
{
    public const MAX_DECIMALS = 10;

    /** Built-in "short date" format: follows the regional settings of whoever opens the file. */
    public const BUILTIN_DATE = 14;

    /** Built-in "short date + time" format, also regional. */
    public const BUILTIN_DATE_TIME = 22;

    private const MAX_PATTERN_LENGTH = 255;

    /** Identifies the appearance; equal for styles that render identically. */
    public string $key;

    private ?string $code;

    private function __construct(
        public bool $bold,
        public FormatKind $kind,
        public int $decimals,
        public ?string $pattern,
        public ?int $builtinFormat,
    ) {
        $fraction = $decimals > 0 ? '.' . str_repeat('0', $decimals) : '';

        $this->code = match ($kind) {
            FormatKind::General => null,
            FormatKind::Number  => '#,##0' . $fraction,
            FormatKind::Percent => '0' . $fraction . '%',
            FormatKind::Date    => $pattern,
        };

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
        };
    }

    private static function clamp(int $decimals): int
    {
        return max(0, min(self::MAX_DECIMALS, $decimals));
    }

    private static function validPattern(string $pattern): string
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new InvalidArgumentException('A date pattern must be 1–255 characters long.');
        }

        return $pattern;
    }
}
