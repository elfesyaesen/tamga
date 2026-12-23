# Changelog

All notable changes to Tamga, the PHP library to read and write Excel (XLSX) files. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); details and measurements are on the [releases page](https://github.com/elfesyaesen/tamga/releases).

## Unreleased

## 0.9.0 - 2026-12-23

This release settles the public API for 1.0. Code that uses the documented API needs no changes.

### Changed
- Marked `@internal`, because only Tamga itself needs them: `FormatKind`; the `Style` properties `key`, `kind`, `decimals`, `pattern` and `builtinFormat`, its `BUILTIN_*` constants and `displayWidth()`; `XlsxSheet::MAX_SHEET_BYTES` and `autoFilterRange()`; `Column::read()`; the constructor of `ImportException`. They still work, but may change in any release. `Style::formatCode()`, `isDate()` and `bold` stay public.

### Added
- A [compatibility promise](README.md#versions-and-compatibility): what a version number covers and which PHP versions are supported.
- This changelog.
- Tests that read workbooks saved by LibreOffice, a test that guards the public API, and CI on Windows.

## 0.8.1 - 2026-12-23

### Fixed
- Whole numbers are read as `int` even when the file writes them as `419.0`, as Google Sheets does.

## 0.8.0 - 2026-12-23

### Added
- Exceptions in `Tamga\Exception`, all implementing `TamgaException`. They extend the PHP exceptions thrown before, so existing `catch` blocks keep working.

## 0.7.1 - 2026-12-23

### Security
- A crafted `.xlsx` file could make the reader of 0.7.0 use more than 1 GB of memory. Cells per row, styles, sheets, relationships, parts and XML tags now have limits.

### Added
- `XlsxReader` accepts `maxTotalBytes`.

### Changed
- The XML of a single row is limited to 16 MiB (was 64 MiB).

## 0.7.0 - 2026-12-23

### Added
- `XlsxReader` reads `.xlsx` files row by row, and `Import` reads them with a schema.

### Changed
- Internal classes moved to `Tamga\Internal`.

### Fixed
- Text such as `_x000D_` is written so that it reads back unchanged.

## 0.6.0 - 2026-12-21

### Changed
- **Breaking:** PHP 8.4 or later is required.
- Dates are written about 12% faster.

### Fixed
- Memory use of workbooks with hundreds of sheets.

## 0.5.0 - 2026-12-21

### Changed
- Rows are compressed as they are written: temporary files take about as much space as the finished workbook.

## 0.4.0 - 2026-12-21

### Changed
- The default compression level is 1 (was 6): faster, with files about a quarter larger. Use `new XlsxWriter(compression: 6)` for the previous size.
- Rows are written about twice as fast.

## 0.3.0 - 2026-12-21

### Added
- Sheets and workbooks of 4 GiB or more are written as ZIP64.

## 0.2.0 - 2026-12-21

### Added
- `Style::format()` for any Excel number format code.

### Fixed
- `ArrayAccess` rows with `null` values, such as Eloquent models.

## 0.1.1 - 2026-12-21

### Added
- `Export` reads `ArrayAccess` rows by key.

### Fixed
- Saved files get the usual permissions instead of `0600`.
- A sheet that would exceed 4 GiB fails at the row that crosses the limit, not after all rows are written.
- Cells with line breaks wrap.

## 0.1.0 - 2026-12-21

First release: a streaming XLSX writer for PHP without dependencies.
