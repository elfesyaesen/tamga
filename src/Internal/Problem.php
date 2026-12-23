<?php

declare(strict_types=1);

namespace Tamga\Internal;

use RuntimeException;
use Tamga\Exception\InvalidFileException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\UnsupportedFileException;

/**
 * What is wrong with a file, without where: the XML scanner does not know
 * which file and sheet it reads. `XlsxReader` and `SheetReader` turn it into a
 * public exception with `at()`; it never leaves the library.
 *
 * @internal
 */
final class Problem extends RuntimeException
{
    /** @param class-string<InvalidFileException>|class-string<UnsupportedFileException>|class-string<LimitExceededException> $type */
    private function __construct(string $message, private readonly string $type)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self($message, InvalidFileException::class);
    }

    public static function unsupported(string $message): self
    {
        return new self($message, UnsupportedFileException::class);
    }

    public static function limit(string $message): self
    {
        return new self($message, LimitExceededException::class);
    }

    public function at(string $place): InvalidFileException|UnsupportedFileException|LimitExceededException
    {
        return new ($this->type)('Cannot read ' . $place . ': ' . rtrim($this->getMessage(), '.') . '.', 0, $this->getPrevious());
    }
}
