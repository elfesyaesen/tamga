<?php

declare(strict_types=1);

namespace Tamga;

use Closure;
use DateTimeImmutable;
use Generator;
use Tamga\Exception\ImportException;
use Tamga\Exception\InvalidStateException;
use Tamga\Exception\InvalidValueException;
use Tamga\Internal\ImportColumn;
use Tamga\Internal\ImportType;

/**
 * Schema-based import, the counterpart of `Export`: columns are found by
 * their header and every value has the type you asked for.
 *
 *     $orders = Import::from($book->sheet('Orders'))
 *         ->int('id', 'Order')
 *         ->date('created_at', 'Date')
 *         ->string('customer', 'Customer', nullable: true)
 *         ->float('total', 'Total')
 *         ->column('status', 'Status', fn (mixed $v) => Status::from($v));
 *
 *     foreach ($orders->rows() as $number => $row) {
 *         // ['id' => 1001, 'created_at' => DateTimeImmutable, …]
 *     }
 *
 * The order of the columns in the file does not matter and other columns are
 * ignored. A missing header, an empty cell in a column that is not nullable
 * or a value of another type raises an `ImportException` that names the
 * cell. Empty rows are skipped.
 */
final class Import
{
    /** @var array<string, ImportColumn> */
    private array $columns = [];

    private int $headerRow = 1;

    private function __construct(private readonly SheetReader $sheet)
    {
    }

    public static function from(SheetReader $sheet): self
    {
        return new self($sheet);
    }

    /** The row that holds the headers (from 1); rows above it are ignored. */
    public function headerRow(int $row): self
    {
        if ($row < 1) {
            throw new InvalidValueException('Invalid header row: ' . $row);
        }

        $this->headerRow = $row;

        return $this;
    }

    /** Text; a number becomes its text. */
    public function string(string $key, string $header, bool $nullable = false): self
    {
        return $this->add(new ImportColumn($key, $header, ImportType::Text, $nullable));
    }

    /** A whole number, also when the cell holds it as text (long IDs). */
    public function int(string $key, string $header, bool $nullable = false): self
    {
        return $this->add(new ImportColumn($key, $header, ImportType::Int, $nullable));
    }

    /** A number, also when the cell holds it as text. */
    public function float(string $key, string $header, bool $nullable = false): self
    {
        return $this->add(new ImportColumn($key, $header, ImportType::Float, $nullable));
    }

    public function bool(string $key, string $header, bool $nullable = false): self
    {
        return $this->add(new ImportColumn($key, $header, ImportType::Bool, $nullable));
    }

    /** A cell with a date format, as `DateTimeImmutable`. */
    public function date(string $key, string $header, bool $nullable = false): self
    {
        return $this->add(new ImportColumn($key, $header, ImportType::Date, $nullable));
    }

    /**
     * Anything else: `$convert` gets the value as `SheetReader` reads it
     * (null for an empty cell) and returns yours.
     *
     * @param Closure(mixed): mixed $convert
     */
    public function column(string $key, string $header, Closure $convert): self
    {
        return $this->add(new ImportColumn($key, $header, $convert));
    }

    /**
     * The rows below the header by their number in Excel. Every call reads
     * the sheet from the start.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(): Generator
    {
        if ($this->columns === []) {
            throw new InvalidStateException('The schema has no columns.');
        }

        /** @var list<array{string, int, ImportType|Closure(mixed): mixed, bool, ImportColumn}>|null $plan */
        $plan = null;

        foreach ($this->sheet->rows() as $number => $cells) {
            if ($plan === null) {
                if ($number < $this->headerRow) {
                    continue;
                }

                if ($number > $this->headerRow) {
                    break;
                }

                $plan = $this->plan($cells);
                continue;
            }

            $out   = [];
            $empty = null;

            foreach ($plan as [$key, $index, $type, $nullable, $column]) {
                $value = $cells[$index] ?? null;

                if ($value === null) {
                    // Looked at only when a value is missing.
                    if ($empty ??= self::isEmpty($cells)) {
                        continue 2;
                    }
                }

                if ($type instanceof Closure) {
                    $out[$key] = $type($value);
                    continue;
                }

                // A formula that shows nothing returns "".
                if ($value === null || ($value === '' && $type !== ImportType::Text)) {
                    $out[$key] = $nullable ? null : throw $this->mismatch($column, $index, $number, 'the cell is empty');
                    continue;
                }

                // The type itself first: no call for the usual cell.
                $out[$key] = match ($type) {
                    ImportType::Text  => is_string($value) ? $value : self::toText($value),
                    ImportType::Int   => is_int($value) ? $value : self::toInt($value),
                    ImportType::Float => is_float($value) ? $value : self::toFloat($value),
                    ImportType::Bool  => is_bool($value) ? $value : null,
                    ImportType::Date  => $value instanceof DateTimeImmutable ? $value : null,
                } ?? throw $this->mismatch($column, $index, $number, sprintf(
                    'expected %s, %s given',
                    $type->value,
                    $value instanceof CellError ? $value->code : get_debug_type($value),
                ));
            }

            yield $number => $out;
        }

        if ($plan === null) {
            throw new ImportException(
                sprintf('Sheet "%s" has no header row %d.', $this->sheet->name, $this->headerRow),
                $this->sheet->name,
                $this->headerRow,
            );
        }
    }

    private function add(ImportColumn $column): self
    {
        if (isset($this->columns[$column->key])) {
            throw new InvalidValueException('The schema already has a column "' . $column->key . '".');
        }

        $this->columns[$column->key] = $column;

        return $this;
    }

    /**
     * Finds the schema's columns in the header row.
     *
     * @param list<mixed> $cells
     * @return list<array{string, int, ImportType|Closure(mixed): mixed, bool, ImportColumn}>
     */
    private function plan(array $cells): array
    {
        $found = [];

        foreach ($cells as $i => $cell) {
            if (is_string($cell) || is_int($cell) || is_float($cell)) {
                $found[trim((string) self::toText($cell))][] = $i;
            }
        }

        $plan = [];

        foreach ($this->columns as $column) {
            $matches = $found[trim($column->header)] ?? [];

            if (count($matches) !== 1) {
                throw new ImportException(sprintf(
                    'Sheet "%s", row %d: %s "%s"; the headers are: %s.',
                    $this->sheet->name,
                    $this->headerRow,
                    $matches === [] ? 'no column' : 'more than one column',
                    $column->header,
                    implode(', ', array_map(strval(...), array_keys($found))),
                ), $this->sheet->name, $this->headerRow, null, $column->header);
            }

            $plan[] = [$column->key, $matches[0], $column->type, $column->nullable, $column];
        }

        return $plan;
    }

    /** @param list<mixed> $cells */
    private static function isEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null) {
                return false;
            }
        }

        return true;
    }

    private static function toText(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value)    => (string) $value,
            // 15 digits are what Excel shows and what a user typed.
            is_float($value) => sprintf('%.15H', $value),
            default          => null,
        };
    }

    private static function toInt(mixed $value): ?int
    {
        if (is_float($value)) {
            return $value === floor($value) && abs($value) < 2 ** 63 ? (int) $value : null;
        }

        return is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null;
    }

    private static function toFloat(mixed $value): ?float
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }

    private function mismatch(ImportColumn $column, int $index, int $number, string $problem): ImportException
    {
        $letters = XlsxWriter::columnLetter($index);

        return new ImportException(sprintf(
            '%s!%s%d (column "%s"): %s.',
            $this->sheet->name,
            $letters,
            $number,
            $column->header,
            $problem,
        ), $this->sheet->name, $number, $letters, $column->header);
    }
}
