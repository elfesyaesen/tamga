<?php

declare(strict_types=1);

namespace Tamga\Internal;

/**
 * The type an `Import` column insists on.
 *
 * @internal
 */
enum ImportType: string
{
    case Text = 'text';
    case Int = 'an integer';
    case Float = 'a number';
    case Bool = 'a boolean';
    case Date = 'a date';
}
