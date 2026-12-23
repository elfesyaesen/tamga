<?php

declare(strict_types=1);

namespace Tamga\Exception;

use RuntimeException;

/**
 * The file to read may be fine, but Tamga cannot read its kind: password-protected, `.xls`, `.xlsb` …
 */
final class UnsupportedFileException extends RuntimeException implements TamgaException
{
}
