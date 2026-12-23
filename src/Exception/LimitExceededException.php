<?php

declare(strict_types=1);

namespace Tamga\Exception;

use OverflowException;

/**
 * More than a limit allows: Excel's rows and columns when writing, the size and count limits when reading.
 */
final class LimitExceededException extends OverflowException implements TamgaException
{
}
