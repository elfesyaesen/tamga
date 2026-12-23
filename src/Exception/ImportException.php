<?php

declare(strict_types=1);

namespace Tamga\Exception;

use UnexpectedValueException;

/**
 * The sheet does not match the `Import` schema: a header is missing or a cell has another type.
 */
final class ImportException extends UnexpectedValueException implements TamgaException
{
    /**
     * @internal Thrown by `Import`.
     *
     * @param int         $row    row number in Excel (from 1)
     * @param string|null $column column letters; null when the problem is a header
     * @param string|null $header header the schema asked for; null when the header row itself is missing
     */
    public function __construct(
        string $message,
        public readonly string $sheet,
        public readonly int $row,
        public readonly ?string $column = null,
        public readonly ?string $header = null,
    ) {
        parent::__construct($message);
    }
}
