<?php

declare(strict_types=1);

namespace Tamga;

/**
 * The kind of number format a `Style` applies.
 *
 * @internal Use the factories of `Style`.
 */
enum FormatKind
{
    /** Excel's General format (`numFmtId="0"`). */
    case General;

    /** Number with thousands separator: `#,##0.00`. */
    case Number;

    /** Percentage: `0.00%` (0.0715 → 7.15%). */
    case Percent;

    /** Date / date-time. */
    case Date;

    /** Any Excel format code given to `Style::format()`. */
    case Custom;
}
