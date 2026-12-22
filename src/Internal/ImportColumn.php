<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Closure;

/**
 * One column of an `Import` schema: which header it reads, as what, under which key.
 *
 * @internal
 */
final readonly class ImportColumn
{
    /** @param ImportType|Closure(mixed): mixed $type */
    public function __construct(
        public string $key,
        public string $header,
        public ImportType|Closure $type,
        public bool $nullable = false,
    ) {
    }
}
