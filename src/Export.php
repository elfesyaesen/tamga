<?php

declare(strict_types=1);

namespace Tamga;

use ArrayAccess;
use Closure;
use Tamga\Exception\InvalidStateException;

/**
 * Schema-based export: header, value and format are defined in one place.
 *
 *     Export::of($funds)                              // array, generator, DB cursor …
 *         ->column('Date',   'date',  Style::date())
 *         ->column('Fund',   'code')
 *         ->column('Price',  'price', Style::number(6))
 *         ->column('Return', fn ($r) => $r->yield / 100, Style::percent(2))
 *         ->freezeHeader()
 *         ->autoFilter()
 *         ->writeTo($book->addSheet('2026-01'));
 *
 * Rows are read one by one and written immediately; given a generator,
 * nothing piles up in memory. A generator can be consumed only once, so call
 * `writeTo()` once per schema.
 *
 * @template TKey
 * @template TRow
 */
final class Export
{
    /** @var list<Column<TKey, TRow>> */
    private array $columns = [];

    private Style $headerStyle;

    private bool $freezeHeader = false;

    private bool $autoFilter = false;

    /**
     * @param iterable<TKey, TRow> $rows
     */
    private function __construct(private readonly iterable $rows)
    {
        $this->headerStyle = Style::bold();
    }

    /**
     * @template K
     * @template R
     * @param iterable<K, R> $rows
     * @return self<K, R>
     */
    public static function of(iterable $rows): self
    {
        return new self($rows);
    }

    /**
     * @param string|int|Closure(TRow, TKey): mixed $value key / `ArrayAccess` offset / property name, or a reader
     * @param float|null $width explicit width; computed from the content when omitted
     * @return $this
     */
    public function column(string $header, string|int|Closure $value, ?Style $style = null, ?float $width = null): self
    {
        $this->columns[] = new Column($header, $value, $style, $width);

        return $this;
    }

    /** @return $this */
    public function headerStyle(Style $style): self
    {
        $this->headerStyle = $style;

        return $this;
    }

    /** @return $this */
    public function freezeHeader(bool $freeze = true): self
    {
        $this->freezeHeader = $freeze;

        return $this;
    }

    /** @return $this */
    public function autoFilter(bool $enabled = true): self
    {
        $this->autoFilter = $enabled;

        return $this;
    }

    /** @return list<Column<TKey, TRow>> */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * Writes the header and the rows below the sheet's current content;
     * returns the number of DATA rows written.
     */
    public function writeTo(XlsxSheet $sheet): int
    {
        if ($this->columns === []) {
            throw new InvalidStateException('The schema has no columns.');
        }

        $headerRow = $sheet->rowCount() + 1;

        $sheet->row(array_map(static fn (Column $c): string => $c->header, $this->columns), $this->headerStyle);

        $styles = [];
        $fixed  = [];

        foreach ($this->columns as $i => $column) {
            if ($column->style !== null) {
                $styles[$i] = $column->style;
            }

            if ($column->width !== null) {
                $fixed[$i] = $column->width;
            }
        }

        if ($fixed !== []) {
            $sheet->columnWidths($fixed);
        }

        if ($this->freezeHeader) {
            $sheet->freeze($headerRow);
        }

        if ($this->autoFilter) {
            $sheet->autoFilter($headerRow);
        }

        // Per column: its reader, or the key it reads. Kept in plain arrays so
        // that the common case — a key that is set — needs no method call.
        $readers = [];
        $keys    = [];

        foreach ($this->columns as $i => $column) {
            if ($column->value instanceof Closure) {
                $readers[$i] = $column->value;
            } else {
                $keys[$i] = $column->value;
            }
        }

        $count = 0;

        foreach ($this->rows as $key => $row) {
            $cells = [];

            // `$data` is checked, `$row` (still typed TRow) is passed on.
            if (is_array($data = $row)) {
                foreach ($this->columns as $i => $column) {
                    $k = $keys[$i] ?? null;

                    $cells[] = match (true) {
                        isset($readers[$i])             => $readers[$i]($row, $key),
                        $k !== null && isset($data[$k]) => $data[$k],
                        default                         => $column->read($row, $key),   // null or missing
                    };
                }
            } elseif (is_object($data) && !$data instanceof ArrayAccess) {
                foreach ($this->columns as $i => $column) {
                    $k = $keys[$i] ?? null;

                    $cells[] = match (true) {
                        isset($readers[$i])                => $readers[$i]($row, $key),
                        $k !== null && isset($data->{$k})  => $data->{$k},
                        default                           => $column->read($row, $key),
                    };
                }
            } else {
                foreach ($this->columns as $column) {
                    $cells[] = $column->read($row, $key);
                }
            }

            // Column styles go to the row as an array: no Cell per value.
            $sheet->row($cells, $styles);
            $count++;
        }

        return $count;
    }
}
