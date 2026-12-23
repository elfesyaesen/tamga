<?php

declare(strict_types=1);

namespace Tamga\Exception;

use RuntimeException;

/**
 * A file or stream that cannot be opened, read or written: permissions, a full disk, a file that changed.
 */
final class FileAccessException extends RuntimeException implements TamgaException
{
}
