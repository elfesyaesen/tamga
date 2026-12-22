<?php

declare(strict_types=1);

namespace Tamga\Internal;

use Tamga\XlsxSheet;

/**
 * The OOXML package parts other than sheets and styles.
 *
 * @internal
 */
final class XlsxPackage
{
    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    public static function contentTypes(int $sheetCount): string
    {
        $sheets = '';

        for ($i = 1; $i <= $sheetCount; $i++) {
            $sheets .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" '
                . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return self::XML
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheets
            . '</Types>';
    }

    public static function rootRels(): string
    {
        return self::XML
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * @param list<XlsxSheet> $sheets finished sheets
     */
    public static function workbook(array $sheets): string
    {
        $entries = '';
        $names   = '';

        foreach ($sheets as $i => $sheet) {
            $entries .= '<sheet name="' . Text::xml($sheet->name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';

            $range = $sheet->autoFilterRange();

            if ($range !== null) {
                // Excel identifies the filter by this hidden name; without it the
                // arrows show up but "Clear" / "Reapply" misbehave.
                $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">'
                    . Text::xml(self::absoluteRange($sheet->name, $range))
                    . '</definedName>';
            }
        }

        return self::XML
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView/></bookViews>'
            . '<sheets>' . $entries . '</sheets>'
            . ($names === '' ? '' : '<definedNames>' . $names . '</definedNames>')
            . '</workbook>';
    }

    public static function workbookRels(int $sheetCount): string
    {
        $rels = '';

        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" '
                . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
                . 'Target="worksheets/sheet' . $i . '.xml"/>';
        }

        return self::XML
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '<Relationship Id="rId' . ($sheetCount + 1) . '" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /** `A1:C10` → `'Sheet name'!$A$1:$C$10` */
    public static function absoluteRange(string $sheetName, string $range): string
    {
        $absolute = preg_replace('/([A-Z]+)(\d+)/', '\$$1\$$2', $range) ?? $range;

        return "'" . str_replace("'", "''", $sheetName) . "'!" . $absolute;
    }
}
