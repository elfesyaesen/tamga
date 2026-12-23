<?php

declare(strict_types=1);

namespace Tamga\Exception;

use RuntimeException;

/**
 * The file to read is damaged or is not an .xlsx file.
 */
final class InvalidFileException extends RuntimeException implements TamgaException
{
}
