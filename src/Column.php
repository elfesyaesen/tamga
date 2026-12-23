<?php

declare(strict_types=1);

namespace Tamga;

use ArrayAccess;
use Closure;
use Tamga\Exception\InvalidValueException;

/**
 * One column of an `Export` schema: header + where the value comes from + style.
 *
 * `$value` is an array key / `ArrayAccess` offset / property name (`'price'`) or a reader
 * `fn ($row, $key) => …`. A string is ALWAYS a key — `'date'` is never
 * called as a function even though PHP considers it callable.
 *
 * @template TKey
 * @template TRow
 */
final readonly class Column
{
    /**
     * @param string|int|Closure(TRow, TKey): mixed $value
     */
    public function __construct(
        public string $header,
        public string|int|Closure $value,
        public ?Style $style = null,
        public ?float $width = null,
    ) {
    }

    /**
     * @internal Called by `Export`.
     *
     * @param TRow $row
     * @param TKey $key
     */
    public function read(mixed $row, mixed $key): mixed
    {
        $name = $this->value;

        if ($name instanceof Closure) {
            return $name($row, $key);
        }

        if (is_array($row)) {
            if (isset($row[$name]) || array_key_exists($name, $row)) {
                return $row[$name];
            }

            throw new InvalidValueException(sprintf('Row has no key "%s" (column "%s").', $name, $this->header));
        }

        if (is_object($row)) {
            // ArrayObject, collections, ORM rows …: the key first, then a property.
            if ($row instanceof ArrayAccess && $row->offsetExists($name)) {
                return $row->offsetGet($name);
            }

            $property = (string) $name;

            if (isset($row->{$property}) || property_exists($row, $property)) {
                return $row->{$property};
            }

            if ($row instanceof ArrayAccess) {
                return $this->offsetOrFail($row, $name);
            }

            throw new InvalidValueException(sprintf('Object has no property "%s" (column "%s").', $property, $this->header));
        }

        throw new InvalidValueException(sprintf('A row must be an array or an object, %s given (column "%s").', get_debug_type($row), $this->header));
    }

    /**
     * Many `ArrayAccess` classes (Eloquent models, Laravel collections …)
     * implement `offsetExists()` with `isset()`, so it is false for a key
     * whose value is null as well as for a missing key. Read the offset
     * anyway: a null value becomes an empty cell. For a missing key such
     * classes raise a warning ("Undefined array key"), which is turned into
     * the usual error naming the column.
     *
     * @param ArrayAccess<mixed, mixed> $row
     */
    private function offsetOrFail(ArrayAccess $row, string|int $name): mixed
    {
        $header = $this->header;

        set_error_handler(static function () use ($name, $header): never {
            throw new InvalidValueException(sprintf('Row has no key or property "%s" (column "%s").', $name, $header));
        }, E_WARNING | E_NOTICE);

        try {
            return $row->offsetGet($name);
        } finally {
            restore_error_handler();
        }
    }
}
