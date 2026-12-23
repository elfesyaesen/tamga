<?php

declare(strict_types=1);

namespace Tamga\Exception;

use Throwable;

/**
 * Every exception Tamga throws: catch this one to catch them all.
 *
 * Each class also extends the PHP exception that fits it, so catching
 * `RuntimeException` or `InvalidArgumentException` works as well. Exceptions
 * from your own closures and iterators are passed on unchanged.
 */
interface TamgaException extends Throwable
{
}
