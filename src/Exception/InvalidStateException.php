<?php

declare(strict_types=1);

namespace Tamga\Exception;

use LogicException;

/**
 * A call at the wrong time: writing to a saved workbook, a schema without columns.
 */
final class InvalidStateException extends LogicException implements TamgaException
{
}
