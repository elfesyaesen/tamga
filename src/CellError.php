<?php

declare(strict_types=1);

namespace Tamga;

use Stringable;

/**
 * An Excel error read from a cell: `#N/A`, `#DIV/0!`, `#REF!` …
 *
 * A value of its own, so that an error is neither lost nor mistaken for text.
 */
final readonly class CellError implements Stringable
{
    public function __construct(public string $code)
    {
    }

    public function __toString(): string
    {
        return $this->code;
    }
}
