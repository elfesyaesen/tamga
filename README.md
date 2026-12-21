# Tamga

**Fast, lightweight PHP library to export data to Excel (XLSX): a streaming, dependency-free spreadsheet writer.**

Tamga exports PHP data to Excel: it turns any iterable (an array, a generator, a database cursor) into a clean `.xlsx` workbook. Rows stream to disk as they are written, so memory stays flat whether you export a hundred rows or a million.

> *Tamga*: the seal old Turkic tribes stamped on what was theirs.

[Türkçe](README.tr.md)

A lightweight alternative to PhpSpreadsheet when all you need is to write large Excel files quickly.

## Features

- **Fast.** 100,000 rows × 10 columns in about a second. In our measurements that is 2–10× faster than popular PHP spreadsheet libraries.
- **Constant memory.** At most about 6 MB of peak memory, at 10,000 rows and at 1,000,000 rows alike.
- **Real types.** Numbers, dates and booleans become real Excel values that sort, filter and sum correctly.
- **Safe by default.** Text is never treated as a formula, long IDs are never rounded, and a value Tamga cannot write raises an exception instead of being written wrong.
- **Schema-first exports.** Define each column's header, value, format and width once; PHPStan checks the types.
- **No dependencies.** Only PHP's built-in `zlib`, `mbstring` and `json` extensions.

## Installation

```bash
composer require tamga/excel
```

Requires PHP 8.4 or later.

## Usage

### Write rows

```php
use Tamga\Cell;
use Tamga\Style;
use Tamga\XlsxWriter;

$book  = new XlsxWriter();
$sheet = $book->addSheet('Products');

$sheet->row(['Product', 'Price', 'Discount', 'In stock'], Style::bold())
      ->row(['Keyboard', new Cell(49.9, Style::number(2)), new Cell(0.15, Style::percent()), true])
      ->row(['Monitor', new Cell(219.0, Style::number(2)), new Cell(0.05, Style::percent()), false])
      ->freeze(1)
      ->autoFilter();

$book->save('products.xlsx');
```

### Export with a schema

Describe the columns once, then pass any iterable. A column's value is an array key, an `ArrayAccess` offset, an object property or a closure.

```php
use Tamga\Export;
use Tamga\Style;
use Tamga\XlsxWriter;

$book = new XlsxWriter();

Export::of($orders)
    ->column('Order', 'id')
    ->column('Date', fn (array $o) => new DateTimeImmutable($o['created_at']), Style::date())
    ->column('Customer', 'customer', width: 30)
    ->column('Total', 'total', Style::number(2))
    ->freezeHeader()
    ->autoFilter()
    ->writeTo($book->addSheet('Orders'));

$book->save('orders.xlsx');
```

### Stream from MariaDB / MySQL

Use an unbuffered query: rows go straight from the database to the file without being held in memory. The example continues the one above (`$book`, `Export`, `Style`); `$pdo` is your PDO connection.

```php
$stmt = $pdo->prepare(
    'SELECT id, created_at, customer, total FROM orders ORDER BY id',
    [Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false],
);
$stmt->setFetchMode(PDO::FETCH_ASSOC);
$stmt->execute();

Export::of($stmt)
    ->column('Order', 'id')
    ->column('Date', fn (array $o) => new DateTimeImmutable($o['created_at']), Style::date())
    ->column('Customer', 'customer')
    ->column('Total', fn (array $o) => (float) $o['total'], Style::number(2))
    ->writeTo($book->addSheet('Orders'));
```

`pdo_mysql` returns `DECIMAL` and `DATE` columns as strings. Convert them as shown above; otherwise Excel treats them as text.

While an unbuffered result is being read, the same connection cannot run other queries. Run them before the export, or use a second connection.

### Send as a download

```php
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="orders.xlsx"');

$book->writeTo(fopen('php://output', 'wb'));
```

`writeTo()` compresses the workbook directly into the response, with no temporary archive. Fill every sheet before sending headers, so that a failed query produces an error page instead of a broken download.

## Styles

| Style | Displays as |
|---|---|
| `Style::bold()` | **Total** |
| `Style::number(2)` | 1,234.50 |
| `Style::percent(1)` | 7.2% |
| `Style::date()` | 15.01.2026 or 1/15/2026, following the reader's locale |
| `Style::dateTime()` | 15.01.2026 14:30 |
| `Style::date('yyyy-mm-dd')` | 2026-01-15 |
| `Style::format('#,##0.00 "₺"')` | 1,234.50 ₺ |
| `Style::format('00000')` | 00042 |
| `Style::format('#,##0.00;[Red]-#,##0.00')` | negative numbers in red |

`Style::format()` takes any Excel number format code; put text and currency symbols in double quotes. Styles are immutable and can be combined: `Style::number(2)->withBold()`. A style applies to a whole row, to columns by index (`[2 => Style::number(2)]`) or to a single `Cell`.

## Good to know

- A workbook is single-use. After `save()` or `writeTo()` it is closed, and further writes throw a `LogicException`.
- `save()` writes to a temporary file and renames it into place, so a failed export never leaves a half-written file.
- Sheet names are adjusted to Excel's rules (at most 31 characters, no `[ ] : * ? / \`) and made unique.
- Dates are written as wall-clock time, without time-zone conversion.
- Integers longer than 15 digits are written as text, so no digit is lost.
- Text with line breaks wraps onto several lines in the cell.
- Column widths are calculated automatically; `columnWidths()` or a column's `width:` sets them explicitly.
- Sheets and workbooks of 4 GiB or more are written as ZIP64 automatically (64-bit PHP); smaller files stay plain ZIP for the widest compatibility. Excel's own limits still apply: 1,048,576 rows and 16,384 columns per sheet.
- Rows are compressed as they are written, so the temporary files take about as much disk space as the finished workbook, and saving mostly copies them.
- Files are compressed at deflate level 1 by default, for speed. For smaller files (about a fifth smaller, a little slower) pass a higher level: `new XlsxWriter(compression: 6)`; `0` stores without compression.
- For the best speed in production, enable OPcache (and optionally its JIT); it cuts the time spent per cell by about a third.
- Out of scope: formulas, colours, borders, merged cells, charts and reading files. For those, see [PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet).

## Contributing

Bug reports, ideas and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) to get started.

## License

Tamga is open-source software licensed under the [MIT license](LICENSE).
