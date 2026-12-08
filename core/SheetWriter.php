<?php

declare(strict_types=1);

/**
 * Writes an .xlsx workbook with no library — the counterpart of SheetReader.
 * An .xlsx is a zip of XML parts; this builds the few a template needs:
 * several sheets (one may be hidden), cell styles, formulas (shared down a
 * column, so 2,000 rows cost one formula), dropdown lists and input
 * messages (data validation), defined names, column widths and frozen panes.
 *
 * Formulas are written without a value: the workbook asks Excel to work
 * every one out when it opens (fullCalcOnLoad).
 *
 *   $w = new SheetWriter();
 *   $s = $w->addSheet('Data');
 *   $bold = $w->addStyle(['bold' => true, 'fill' => 'F0F0F0']);
 *   $w->setCell($s, 1, 1, 'vin', $bold);
 *   $w->setColumnFormula($s, 2, 2, 2001, 'IF(A2="","",LEN(A2))');
 *   file_put_contents('x.xlsx', $w->toBytes());
 */
final class SheetWriter
{
    /** @var array<int, array<string, mixed>> */
    private array $sheets = [];

    /** @var array<int, string> font XML, index = fontId */
    private array $fonts = ['<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'];
    /** @var array<int, string> fill XML, index = fillId (the first two are required by Excel) */
    private array $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
    /** @var array<int, string> border XML */
    private array $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>'];
    /** @var array<int, string> cellXfs entries, index = style id used by cells */
    private array $xfs = ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'];
    /** @var array<string, int> style spec hash => xf index */
    private array $styleIds = [];

    /** @var array<int, array{name: string, ref: string, sheet: ?int}> */
    private array $names = [];

    private int $sharedIndex = 0;

    /** A new sheet; returns its index for the other calls. */
    public function addSheet(string $name, bool $hidden = false): int
    {
        $this->sheets[] = [
            'name' => self::sheetName($name),
            'hidden' => $hidden,
            'cells' => [],        // row => col => xml
            'cols' => [],         // col => [width, style]
            'freeze' => null,     // [cols, rows]
            'validations' => [],
            'ignoreText' => [],
            'tab' => null,
        ];
        return count($this->sheets) - 1;
    }

    /** The sheet's tab colour, e.g. "C9793D". */
    public function setTabColor(int $sheet, string $rgb): void
    {
        $this->sheets[$sheet]['tab'] = strtoupper(ltrim($rgb, '#'));
    }

    /**
     * A cell style; returns its id. Spec keys (all optional):
     *   bold, italic (bool), color (font "RRGGBB"), size (pt),
     *   fill ("RRGGBB" solid), text (bool: "@" text format),
     *   wrap (bool), border (bool: thin bottom border), align ("center"|"left"|"right").
     *
     * @param array<string, mixed> $spec
     */
    public function addStyle(array $spec): int
    {
        ksort($spec);
        $key = json_encode($spec);
        if (isset($this->styleIds[$key])) {
            return $this->styleIds[$key];
        }

        $font = '<font>' . (!empty($spec['bold']) ? '<b/>' : '') . (!empty($spec['italic']) ? '<i/>' : '')
            . '<sz val="' . (int) ($spec['size'] ?? 11) . '"/>'
            . (!empty($spec['color']) ? '<color rgb="FF' . strtoupper((string) $spec['color']) . '"/>' : '')
            . '<name val="Calibri"/><family val="2"/></font>';
        $fontId = $this->indexOf($this->fonts, $font);

        $fillId = 0;
        if (!empty($spec['fill'])) {
            $fill = '<fill><patternFill patternType="solid"><fgColor rgb="FF' . strtoupper((string) $spec['fill'])
                . '"/><bgColor indexed="64"/></patternFill></fill>';
            $fillId = $this->indexOf($this->fills, $fill);
        }

        $borderId = 0;
        if (!empty($spec['border'])) {
            $line = '<bottom style="thin"><color rgb="FFBFB5A6"/></bottom>';
            $borderId = $this->indexOf($this->borders, '<border><left/><right/><top/>' . $line . '<diagonal/></border>');
        }

        $numFmt = !empty($spec['text']) ? 49 : 0;
        $align = '';
        if (!empty($spec['wrap']) || !empty($spec['align'])) {
            $align = '<alignment' . (!empty($spec['align']) ? ' horizontal="' . $spec['align'] . '"' : '')
                . ' vertical="center"' . (!empty($spec['wrap']) ? ' wrapText="1"' : '') . '/>';
        }
        // 'unlocked': stays typeable on a sheet under protect().
        $open = !empty($spec['unlocked']) ? '<protection locked="0"/>' : '';
        $xf = '<xf numFmtId="' . $numFmt . '" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="' . $borderId . '" xfId="0"'
            . ($numFmt ? ' applyNumberFormat="1"' : '') . ($fontId ? ' applyFont="1"' : '')
            . ($fillId ? ' applyFill="1"' : '') . ($borderId ? ' applyBorder="1"' : '')
            . ($align !== '' ? ' applyAlignment="1"' : '') . ($open !== '' ? ' applyProtection="1"' : '')
            . ($align . $open !== '' ? '>' . $align . $open . '</xf>' : '/>');
        $this->xfs[] = $xf;
        return $this->styleIds[$key] = count($this->xfs) - 1;
    }

    /**
     * One cell (1-based row and column). A string is written as text, an int
     * or float as a number, ['f' => 'SUM(A1:A3)'] as a formula (no "=").
     *
     * @param string|int|float|array{f: string}|null $value
     */
    public function setCell(int $sheet, int $row, int $col, string|int|float|array|null $value, int $style = 0): void
    {
        $ref = self::colName($col) . $row;
        $s = $style ? ' s="' . $style . '"' : '';
        if ($value === null || $value === '') {
            $xml = $style ? '<c r="' . $ref . '"' . $s . '/>' : '';
        } elseif (is_array($value)) {
            $xml = '<c r="' . $ref . '"' . $s . '><f>' . self::esc((string) $value['f']) . '</f></c>';
        } elseif (is_int($value) || is_float($value)) {
            $xml = '<c r="' . $ref . '"' . $s . '><v>' . $value . '</v></c>';
        } else {
            $xml = '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . self::esc($value) . '</t></is></c>';
        }
        if ($xml !== '') {
            $this->sheets[$sheet]['cells'][$row][$col] = $xml;
        }
    }

    /**
     * The same formula down a column, rows $from..$to — written once as a
     * shared formula, as Excel itself does. $formula is the one for row $from;
     * relative references move down with each row.
     */
    public function setColumnFormula(int $sheet, int $col, int $from, int $to, string $formula, int $style = 0): void
    {
        $si = $this->sharedIndex++;
        $c = self::colName($col);
        $s = $style ? ' s="' . $style . '"' : '';
        $this->sheets[$sheet]['cells'][$from][$col] = '<c r="' . $c . $from . '"' . $s . '><f t="shared" ref="'
            . $c . $from . ':' . $c . $to . '" si="' . $si . '">' . self::esc($formula) . '</f></c>';
        for ($r = $from + 1; $r <= $to; $r++) {
            $this->sheets[$sheet]['cells'][$r][$col] = '<c r="' . $c . $r . '"' . $s . '><f t="shared" si="' . $si . '"/></c>';
        }
    }

    /** A column's width (characters) and the style its empty cells take. */
    public function setColumn(int $sheet, int $col, float $width, int $style = 0): void
    {
        $this->sheets[$sheet]['cols'][$col] = [$width, $style];
    }

    /** Keeps the first $cols columns and $rows rows in view while scrolling. */
    public function freeze(int $sheet, int $cols, int $rows): void
    {
        $this->sheets[$sheet]['freeze'] = [$cols, $rows];
    }

    /**
     * Data validation on a range ("B2:B2001"). Spec keys:
     *   list:   a list formula (a defined name, a range, or an IF/OFFSET
     *           formula — relative to the range's first cell), or
     *   values: a fixed list of values;
     *   strict: false (default) lets any other value be typed too;
     *   title / prompt: the message shown when a cell is selected.
     *
     * @param array<string, mixed> $spec
     */
    public function addValidation(int $sheet, string $sqref, array $spec): void
    {
        $this->sheets[$sheet]['validations'][] = [$sqref, $spec];
    }

    /**
     * Locks every cell not styled 'unlocked', with no password. Columns and
     * rows can still be resized, and rows sorted and filtered.
     */
    public function protect(int $sheet): void
    {
        $this->sheets[$sheet]['protected'] = true;
    }

    /** No "number stored as text" warnings on this range. */
    public function ignoreNumberAsText(int $sheet, string $sqref): void
    {
        $this->sheets[$sheet]['ignoreText'][] = $sqref;
    }

    /** A workbook-wide name for a range, e.g. defineName('L_Make', "'Lists'!\$A\$2:\$A\$40"). */
    public function defineName(string $name, string $ref): void
    {
        $this->names[] = ['name' => $name, 'ref' => $ref, 'sheet' => null];
    }

    /** "Lists" -> 'Lists'!  — for building references. */
    public function sheetRef(int $sheet): string
    {
        return "'" . str_replace("'", "''", $this->sheets[$sheet]['name']) . "'!";
    }

    /** The workbook as .xlsx bytes. */
    public function toBytes(): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The server cannot write .xlsx files (PHP zip extension is off).');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($tmp === false) {
            throw new RuntimeException('No temporary file could be made for the workbook.');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The workbook could not be written.');
        }
        try {
            foreach ($this->parts() as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->close();
            $bytes = (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
        return $bytes;
    }

    /** 1 -> A, 27 -> AA. */
    public static function colName(int $col): string
    {
        $s = '';
        for ($n = $col; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    /** @return array<string, string> zip path => XML */
    private function parts(): array
    {
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';

        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wbRels = '<Relationships xmlns="' . $pkg . '">';
        $sheetsXml = '';
        $parts = [];
        $active = 0;
        foreach ($this->sheets as $i => $sh) {
            if (!$sh['hidden']) {
                $active = $i;
                break;
            }
        }
        foreach ($this->sheets as $i => $sh) {
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbRels .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $sheetsXml .= '<sheet name="' . self::esc($sh['name']) . '" sheetId="' . $n . '"' . ($sh['hidden'] ? ' state="hidden"' : '') . ' r:id="rId' . $n . '"/>';
            $parts['xl/worksheets/sheet' . $n . '.xml'] = $head . $this->sheetXml($sh, $i === $active, $ns);
        }
        $types .= '</Types>';
        $stylesId = count($this->sheets) + 1;
        $wbRels .= '<Relationship Id="rId' . $stylesId . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>';

        $names = '';
        foreach ($this->names as $dn) {
            $names .= '<definedName name="' . self::esc($dn['name']) . '">' . self::esc($dn['ref']) . '</definedName>';
        }

        $workbook = '<workbook xmlns="' . $ns . '" xmlns:r="' . $rel . '">'
            . '<bookViews><workbookView activeTab="' . $active . '" firstSheet="0"/></bookViews>'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . ($names !== '' ? '<definedNames>' . $names . '</definedNames>' : '')
            . '<calcPr calcId="191029" fullCalcOnLoad="1"/>'
            . '</workbook>';

        $styles = '<styleSheet xmlns="' . $ns . '">'
            . '<fonts count="' . count($this->fonts) . '">' . implode('', $this->fonts) . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . implode('', $this->fills) . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . implode('', $this->borders) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . implode('', $this->xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';

        return [
            '[Content_Types].xml' => $head . $types,
            '_rels/.rels' => $head . '<Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $head . $workbook,
            'xl/_rels/workbook.xml.rels' => $head . $wbRels,
            'xl/styles.xml' => $head . $styles,
        ] + $parts;
    }

    /** @param array<string, mixed> $sh */
    private function sheetXml(array $sh, bool $selected, string $ns): string
    {
        $xml = '<worksheet xmlns="' . $ns . '">';
        if ($sh['tab'] !== null) {
            $xml .= '<sheetPr><tabColor rgb="FF' . $sh['tab'] . '"/></sheetPr>';
        }
        $xml .= '<sheetViews><sheetView workbookViewId="0"' . ($selected ? ' tabSelected="1"' : '') . '>';
        if ($sh['freeze'] !== null) {
            [$fc, $fr] = $sh['freeze'];
            $top = self::colName($fc + 1) . ($fr + 1);
            $pane = $fc > 0 && $fr > 0 ? 'bottomRight' : ($fr > 0 ? 'bottomLeft' : 'topRight');
            $xml .= '<pane' . ($fc > 0 ? ' xSplit="' . $fc . '"' : '') . ($fr > 0 ? ' ySplit="' . $fr . '"' : '')
                . ' topLeftCell="' . $top . '" activePane="' . $pane . '" state="frozen"/>'
                . '<selection pane="' . $pane . '" activeCell="' . $top . '" sqref="' . $top . '"/>';
        }
        $xml .= '</sheetView></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="15"/>';

        if ($sh['cols'] !== []) {
            ksort($sh['cols']);
            $xml .= '<cols>';
            foreach ($sh['cols'] as $c => [$w, $st]) {
                $xml .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"' . ($st ? ' style="' . $st . '"' : '') . '/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        $rows = $sh['cells'];
        ksort($rows);
        foreach ($rows as $r => $cells) {
            ksort($cells);
            $xml .= '<row r="' . $r . '">' . implode('', $cells) . '</row>';
        }
        $xml .= '</sheetData>';
        if (!empty($sh['protected'])) {
            $xml .= '<sheetProtection sheet="1" objects="1" scenarios="1" formatCells="0" formatColumns="0" formatRows="0" sort="0" autoFilter="0"/>';
        }

        if ($sh['validations'] !== []) {
            $xml .= '<dataValidations count="' . count($sh['validations']) . '">';
            foreach ($sh['validations'] as [$sqref, $spec]) {
                $isList = isset($spec['list']) || isset($spec['values']);
                $strict = !empty($spec['strict']);
                $xml .= '<dataValidation' . ($isList ? ' type="list"' : '') . ' allowBlank="1"'
                    . (isset($spec['prompt']) ? ' showInputMessage="1"' : '')
                    . ($strict ? ' showErrorMessage="1"' : ' showErrorMessage="0"')
                    . (isset($spec['title']) ? ' promptTitle="' . self::esc(mb_substr((string) $spec['title'], 0, 32)) . '"' : '')
                    . (isset($spec['prompt']) ? ' prompt="' . self::esc(mb_substr((string) $spec['prompt'], 0, 255)) . '"' : '')
                    . ' sqref="' . $sqref . '">';
                if (isset($spec['values'])) {
                    $xml .= '<formula1>' . self::esc('"' . implode(',', $spec['values']) . '"') . '</formula1>';
                } elseif (isset($spec['list'])) {
                    $xml .= '<formula1>' . self::esc((string) $spec['list']) . '</formula1>';
                }
                $xml .= '</dataValidation>';
            }
            $xml .= '</dataValidations>';
        }
        $xml .= '<pageMargins left="0.5" right="0.5" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>';
        if ($sh['ignoreText'] !== []) {
            $xml .= '<ignoredErrors><ignoredError sqref="' . implode(' ', $sh['ignoreText']) . '" numberStoredAsText="1"/></ignoredErrors>';
        }
        return $xml . '</worksheet>';
    }

    /** @param array<int, string> $list */
    private function indexOf(array &$list, string $xml): int
    {
        $i = array_search($xml, $list, true);
        if ($i !== false) {
            return (int) $i;
        }
        $list[] = $xml;
        return count($list) - 1;
    }

    private static function sheetName(string $name): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name));
        return mb_substr($name !== '' ? $name : 'Sheet', 0, 31);
    }

    private static function esc(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
