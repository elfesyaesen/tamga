<?php

declare(strict_types=1);

namespace Tamga\Exception;

use InvalidArgumentException;

/**
 * An argument, a cell value or a style that Tamga cannot use, or a file that does not exist.
 */
final class InvalidValueException extends InvalidArgumentException implements TamgaException
{
}
