# Contributing to Tamga

Thank you for considering a contribution. Bug reports, documentation fixes and pull requests are all welcome.

## Reporting a bug

Please open an issue and include:

- your PHP version (`php -v`) and operating system;
- the Tamga version (`composer show tamga/excel`);
- a short script that reproduces the problem;
- what you expected and what happened instead. If a file does not open correctly, name the application and its version (for example, Excel 365 or LibreOffice 24.8).

## Reporting a security issue

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the repository's Security tab).

## Proposing a feature

Tamga deliberately stays small: it writes and reads data quickly and correctly. Formulas, colours, borders, charts and editing existing files are out of scope. If you are unsure whether an idea fits, open an issue to discuss it before writing code.

## Development setup

You need PHP 8.4 or later with the `zlib`, `mbstring`, `json`, `dom` and `zip` extensions, and Composer.

```bash
git clone <your fork>
cd tamga
composer install
composer check        # static analysis + tests
```

| Command | What it does |
|---|---|
| `composer test` | Runs the PHPUnit test suite |
| `composer analyse` | Runs PHPStan at level `max` for PHP 8.4–8.5 |
| `composer check` | Runs both; this is what CI runs |

Some tests open generated files in LibreOffice and read files it saved. They are skipped when `soffice` is not installed (set `SOFFICE` to its path if it is in an unusual place); CI runs them.

## Project layout

| Path | Contents |
|---|---|
| `src/XlsxWriter.php` | The workbook: sheets, saving, streaming output |
| `src/XlsxSheet.php` | Rows, cell types, widths, freeze panes, filters |
| `src/Export.php`, `src/Column.php` | The schema-first export API |
| `src/Style.php` | Immutable cell styles |
| `src/XlsxReader.php`, `src/SheetReader.php` | The workbook reader; `SheetReader::rows()` is the hot path |
| `src/Import.php` | The schema-first import API |
| `src/Exception/` | The exceptions; every one implements `TamgaException` |
| `src/Internal/` | ZIP writer and reader, XLSX package parts, XML scanner, string table, date detection |
| `tests/` | PHPUnit tests; generated files are read back with an independent reader |

Classes in `src/Internal/` (namespace `Tamga\Internal`) and anything marked `@internal` are not part of the public API and may change in any release.

`tests/public-api.txt` lists the public API, and a test compares the code with it. If your change to the API is intended, update the list with `UPDATE_API=1 composer test` (PowerShell: `$env:UPDATE_API = 1; composer test`) and commit it. From 1.0 on, new lines need a minor release; removed or changed lines need a major one.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Add or update tests for your change. A bug fix should come with a test that fails without it.
3. Run `composer check` and make sure it passes.
4. Add a line to the "Unreleased" section of [CHANGELOG.md](CHANGELOG.md) if users will notice the change.
5. Keep each pull request focused on one change, and explain why it is needed.

## Coding guidelines

- Every file starts with `declare(strict_types=1);`.
- Code, comments and messages are written in English.
- Public methods have precise types; use PHPDoc generics where PHP's types are not enough.
- Throw only the exceptions of `src/Exception/`. Their messages should say what was wrong and where, for example the cell address (`B7`).
- Changes to the hot path (`XlsxSheet::row()` and cell writing, `SheetReader::rows()`) should not slow it down. Measure a large file before and after.

## License

By contributing, you agree that your contributions are licensed under the [MIT license](LICENSE).
