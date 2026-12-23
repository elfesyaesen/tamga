# Tamga: read and write Excel (XLSX) files in PHP

**Fast, lightweight PHP library to export data to Excel and import `.xlsx` files: a streaming XLSX writer and reader with low memory use and no dependencies.**

Tamga exports PHP data to Excel: it turns any iterable (an array, a generator, a database cursor) into a clean `.xlsx` workbook. Rows stream to disk as they are written, so memory stays flat whether you export a hundred rows or a million. It reads `.xlsx` files the same way: row by row, as real PHP values.

> *Tamga*: the seal old Turkic tribes stamped on what was theirs.

[Türkçe](README.tr.md)

A lightweight alternative to PhpSpreadsheet when all you need is to write or read large Excel files quickly.

## Features

- **Fast.** 100,000 rows × 10 columns in about a second. In our measurements that is 2–10× faster than popular PHP spreadsheet libraries.
- **Fast to read, too.** 100,000 rows × 10 columns in about half a second.
- **Constant memory.** Writing takes at most about 6 MB of peak memory, at 10,000 rows and at 1,000,000 rows alike. Reading is bounded as well; see [Reading](#read-excel-files-in-php).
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

### Create an Excel file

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

### Export data to Excel with a schema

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

### Export from MySQL / MariaDB to Excel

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

### Send the Excel file as a download

```php
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="orders.xlsx"');

$book->writeTo(fopen('php://output', 'wb'));
```

`writeTo()` compresses the workbook directly into the response, with no temporary archive. Fill every sheet before sending headers, so that a failed query produces an error page instead of a broken download.

## Read Excel files in PHP

Read large `.xlsx` files row by row, without loading them into memory:

```php
use Tamga\XlsxReader;

$book = new XlsxReader('orders.xlsx');

foreach ($book->sheet('Orders')->rows() as $number => $row) {
    // 2 => [1001, DateTimeImmutable, 'Ayşe', 49.9]
}
```

`sheet()` takes a name or a position and defaults to the first sheet; `sheetNames()` lists them. The keys are Excel's row numbers.

| Cell | PHP value |
|---|---|
| Number | `int` or `float` (Excel does not tell `5` from `5.0`: you get `5`) |
| Number with a date format | `DateTimeImmutable` |
| Text | `string` |
| Boolean | `bool` |
| Formula | its saved result |
| Error such as `#N/A` | `CellError` |
| Empty | `null` |

### Import Excel data with a schema

The counterpart of `Export`: columns are found by their header, whatever their order, and every value has the type you asked for.

```php
use Tamga\Import;

$orders = Import::from($book->sheet('Orders'))
    ->int('id', 'Order')
    ->date('created_at', 'Date')
    ->string('customer', 'Customer', nullable: true)
    ->float('total', 'Total')
    ->column('status', 'Status', fn (mixed $value) => Status::from($value));

foreach ($orders->rows() as $number => $order) {
    // ['id' => 1001, 'created_at' => DateTimeImmutable, 'customer' => 'Ayşe', …]
}
```

A missing header, an empty cell in a column that is not `nullable` or a value of another type raises an exception that names the cell: `Orders!B7 (column "Date"): expected a date, string given.` Empty rows are skipped. Use `headerRow(3)` when the headers are not in the first row.

### Damaged and untrusted files

Rows arrive while the file is being read, and its checksum can only be compared at the end. A loop that runs to its end has therefore been verified, and damage raises an exception; the rows of a loop you leave early have not been verified. When no row may be processed before the file is known to be intact, call `$book->verify()` first (it is quick: it only decompresses) or import inside a database transaction.

A small file can expand enormously. For uploads, check the size of the file yourself and lower the limits:

```php
$book = new XlsxReader($path, maxPartBytes: 200_000_000, maxTotalBytes: 300_000_000);
```

| Limit | Default |
|---|---|
| One sheet, unpacked (`maxPartBytes`) | 16 GiB |
| The whole file, unpacked (`maxTotalBytes`) | 32 GiB |
| Shared strings, unpacked | 1 GiB, or `maxPartBytes` if lower |
| XML of one row | 16 MiB |
| Cells in a row, rows in a sheet | Excel's own limits |

Document type declarations and external entities are refused, encrypted parts and unknown compression methods raise an exception, and nothing is ever extracted under a name taken from the file.

### Supported ZIP features

| | Writing | Reading |
|---|---|---|
| ZIP | Yes | Yes |
| ZIP64 (4 GiB or more, 64-bit PHP) | Yes, when needed | Yes |
| Deflate and stored entries | Yes | Yes |
| Password-protected files | No | No |

### Good to know when reading

- Memory stays at a few MB, plus the workbook's table of shared strings: up to about 45 MB, after which the table moves to a temporary file. If you have the memory, `stringMemory:` raises the limit, which is faster for files with very many different strings.
- Dates have the wall-clock time of the cell, in PHP's default time zone or the one given as `timezone:`. Use `new DateTimeZone('UTC')` if your zone has daylight saving time and the file has times inside the skipped hour.
- A time without a date and elapsed time (`[h]:mm`) stay numbers, in days: `0.5` is 12 hours.
- Of merged cells, the first one has the value and the others are `null`.
- Not supported: `.xls`, `.xlsb` and password-protected files.

## Error handling

Every exception Tamga throws implements `Tamga\Exception\TamgaException`, so one `catch` covers the whole library. The class tells what went wrong:

| Exception | Meaning | Extends |
|---|---|---|
| `InvalidFileException` | The file is damaged or not an `.xlsx` file | `RuntimeException` |
| `UnsupportedFileException` | Password-protected, `.xls`, `.xlsb` … | `RuntimeException` |
| `LimitExceededException` | A size or count limit was reached | `OverflowException` |
| `ImportException` | A header or a cell does not match the schema; has `sheet`, `row`, `column` and `header` | `UnexpectedValueException` |
| `FileAccessException` | A file cannot be opened, read or written | `RuntimeException` |
| `InvalidValueException` | An argument or cell value Tamga cannot use, or a missing file | `InvalidArgumentException` |
| `InvalidStateException` | A call at the wrong time, such as writing after `save()` | `LogicException` |

```php
use Tamga\Exception\ImportException;
use Tamga\Exception\LimitExceededException;
use Tamga\Exception\TamgaException;

try {
    foreach ($orders->rows() as $order) {
        // …
    }
} catch (ImportException $e) {
    echo "Row {$e->row}, column {$e->header}: {$e->getMessage()}";
} catch (LimitExceededException) {
    echo 'The file is too large.';
} catch (TamgaException $e) {
    echo 'The file could not be read.';
}
```

Exceptions thrown by your own closures and iterators are passed on unchanged.

## Number formats and styles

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

- A workbook is single-use. After `save()` or `writeTo()` it is closed, and further writes throw an `InvalidStateException`.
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
- Out of scope: formulas, colours, borders, merged cells, charts and editing existing files. For those, see [PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet).

## Versions and compatibility

Tamga follows [Semantic Versioning](https://semver.org). From 1.0 on, code that uses the public API keeps working in every 1.x release. Until then a 0.x minor release may contain breaking changes; the [changelog](CHANGELOG.md) names them.

- **Covered:** the classes in `Tamga` and `Tamga\Exception`, their public methods, parameter names, properties and constants, and which exception class is thrown for which problem.
- **Not covered:** everything in `Tamga\Internal` or marked `@internal`, the wording of exception messages, the exact bytes of a written file and automatic column widths.
- **Limits** for reading untrusted files may become stricter in any release if security requires it.
- **PHP:** 8.4 and 8.5 are supported and tested. A minor release may drop a PHP version that no longer receives security fixes; Composer then keeps installing the last release that fits.

## Contributing

Bug reports, ideas and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) to get started.

## License

Tamga is open-source software licensed under the [MIT license](LICENSE).
