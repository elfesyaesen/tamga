<?php

declare(strict_types=1);

namespace Tamga;

/**
 * Maps `Style` → `cellXfs` index (the `s` attribute) and renders `styles.xml`.
 *
 * Index 0 is always the default style; cells using it get no `s` attribute.
 * Custom number formats start at 164 (0–163 are Excel's built-in formats).
 *
 * @internal
 */
final class StyleRegistry
{
    private const FIRST_CUSTOM_FORMAT = 164;

    /** @var array<string, int> `Style::$key` → `cellXfs` index */
    private array $ids = [];

    /** @var list<Style> */
    private array $styles = [];

    /** @var array<string, int> format code → `numFmtId` */
    private array $formats = [];

    public function __construct()
    {
        $this->id(Style::default());
    }

    public function id(Style $style): int
    {
        return $this->ids[$style->key] ?? $this->register($style);
    }

    public function style(int $id): Style
    {
        return $this->styles[$id];
    }

    public function count(): int
    {
        return count($this->styles);
    }

    public function xml(): string
    {
        $numFmts = '';

        foreach ($this->formats as $code => $id) {
            $numFmts .= '<numFmt numFmtId="' . $id . '" formatCode="' . Text::xml((string) $code) . '"/>';
        }

        $xfs = '';

        foreach ($this->styles as $style) {
            $code   = $style->formatCode();
            $numFmt = $style->builtinFormat ?? ($code === null ? 0 : $this->formats[$code]);

            $xfs .= '<xf numFmtId="' . $numFmt . '" fontId="' . ($style->bold ? 1 : 0) . '" fillId="0" borderId="0" xfId="0"'
                . ($numFmt !== 0 ? ' applyNumberFormat="1"' : '')
                . ($style->bold ? ' applyFont="1"' : '')
                . '/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($numFmts === '' ? '' : '<numFmts count="' . count($this->formats) . '">' . $numFmts . '</numFmts>')
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->styles) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function register(Style $style): int
    {
        $code = $style->formatCode();

        if ($code !== null) {
            $this->formats[$code] ??= self::FIRST_CUSTOM_FORMAT + count($this->formats);
        }

        $this->styles[] = $style;

        return $this->ids[$style->key] = count($this->styles) - 1;
    }
}
