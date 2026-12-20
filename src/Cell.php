<?php

declare(strict_types=1);

namespace Tamga;

use BackedEnum;
use DateTimeInterface;
use Stringable;

/**
 * A cell that carries its own style — `new Cell(0.0715, Style::percent(2))`.
 *
 * Without a style the cell uses its row's (or column's) style.
 */
final readonly class Cell
{
    public function __construct(
        public string|int|float|bool|DateTimeInterface|Stringable|BackedEnum|null $value,
        public ?Style $style = null,
    ) {
    }
}
