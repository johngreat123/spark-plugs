<?php

declare(strict_types=1);

/**
 * Reads an uploaded .csv or .xlsx into a plain grid of strings — row 0 is the
 * header row. No library: an .xlsx is a zip of XML parts, and all an import
 * needs is the cell text of one sheet.
 *
 * For an .xlsx the sheet named "Sheet1" is read, or the first sheet when the
 * workbook has none by that name.
 *
 * Hostile files (2026-12-07): the file has to be what its name says (a zip
 * for .xlsx, text for .csv); a workbook is refused before it is unpacked when
 * it has too many parts or would unpack too large (a zip bomb); an XML part
 * with a DOCTYPE is refused (no entities, so no XXE or "billion laughs"), and
 * no part is ever fetched from the network; a cell reference past Excel's
 * last column is refused rather than filling memory.
 */
final class SheetReader
{
    /** The uploaded file itself. */
    public const MAX_FILE_BYTES = 20 * 1024 * 1024;
    /** One part unpacked (a sheet's XML is about 10x its share of the zip). */
    private const MAX_PART_BYTES = 120 * 1024 * 1024;
    /** Every part unpacked. */
    private const MAX_TOTAL_BYTES = 250 * 1024 * 1024;
    private const MAX_PARTS = 2000;
    /** Excel's own limits. */
    private const MAX_COLUMNS = 16384;
    private const MAX_ROWS = 1048576;

    /**
     * @return array<int, array<int, string>>
     */
    public static function read(string $path, string $originalName): array
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new RuntimeException('The uploaded file could not be opened.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('The file is larger than ' . (self::MAX_FILE_BYTES >> 20) . ' MB.');
        }
        $head = (string) @file_get_contents($path, false, null, 0, 8);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'csv' || $ext === 'txt') {
            // A zip, a PDF, an executable... named .csv.
            if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, '%PDF') || str_starts_with($head, 'MZ') || str_contains($head, "\0")) {
                throw new RuntimeException('That file is not a CSV text file.');
            }
            return self::readCsv($path);
        }
        if ($ext === 'xlsx') {
            if (!str_starts_with($head, "PK\x03\x04")) {
                throw new RuntimeException('That file is not an .xlsx workbook.');
            }
            return self::readXlsx($path);
        }
        throw new RuntimeException('Only .csv and .xlsx files can be imported.');
    }

    /** Sizes checked from the zip's directory, before anything is unpacked. */
    private static function checkZip(ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_PARTS) {
            throw new RuntimeException('The workbook has too many parts to be a spreadsheet.');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                throw new RuntimeException('The workbook is damaged.');
            }
            $total += (int) $st['size'];
            if ((int) $st['size'] > self::MAX_PART_BYTES || $total > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('The workbook unpacks far larger than a spreadsheet should.');
            }
            // A compression ratio no real sheet has.
            if ((int) $st['comp_size'] > 0 && (int) $st['size'] > 1048576 && (int) $st['size'] / (int) $st['comp_size'] > 500) {
                throw new RuntimeException('The workbook unpacks far larger than a spreadsheet should.');
            }
        }
    }

    /** One XML part: no DOCTYPE (so no entities), nothing from the network. */
    private static function xml(string $xml, string $part): SimpleXMLElement
    {
        if (stripos(substr($xml, 0, 4096), '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new RuntimeException('The workbook contains a part this import does not accept (' . $part . ').');
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            throw new RuntimeException('The workbook is damaged (' . $part . ').');
        }
        return $doc;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readCsv(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException('The uploaded file could not be opened.');
        }
        $rows = [];
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue; // blank line
            }
            $rows[] = array_map(static fn($v) => (string) $v, $row);
        }
        fclose($fh);

        // Excel's "CSV UTF-8" puts a byte-order mark in front of the first header.
        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]);
        }
        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readXlsx(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The server cannot read .xlsx files (PHP zip extension is off). Save the sheet as .csv instead.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The uploaded file is not a readable .xlsx workbook.');
        }

        try {
            self::checkZip($zip);
            $sheetPath = self::sheetPath($zip);

            $shared = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $ss = self::xml($ssXml, 'sharedStrings');
                foreach ($ss->si as $si) {
                    $shared[] = self::richText($si);
                }
            }

            $sheetXml = $zip->getFromName($sheetPath);
            if ($sheetXml === false) {
                throw new RuntimeException('Sheet1 could not be found in the workbook.');
            }
            $sheet = self::xml($sheetXml, 'sheet');
            unset($sheetXml, $ssXml);
        } finally {
            $zip->close();
        }

        $rows = [];
        if (!isset($sheet->sheetData->row)) {
            return $rows;
        }
        foreach ($sheet->sheetData->row as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                throw new RuntimeException('The sheet has more rows than Excel allows.');
            }
            $cells = [];
            $next = 0;
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $col = $ref !== '' ? self::colIndex($ref) : $next;
                if ($col < 0 || $col >= self::MAX_COLUMNS) {
                    throw new RuntimeException('The sheet has a cell past the last column Excel allows (' . mb_substr($ref, 0, 12) . ').');
                }
                $next = $col + 1;

                $type = (string) $c['t'];
                if ($type === 's') {
                    $v = $shared[(int) $c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $v = self::richText($c->is);
                } else {
                    $v = (string) $c->v;
                    // Numbers come back as stored binary floats ("1.3999999999999999");
                    // PHP's own float-to-string gives the value as typed ("1.4").
                    if ($type !== 'str' && $v !== '' && is_numeric($v) && preg_match('/[.eE]/', $v)) {
                        $v = (string) (float) $v;
                    }
                }
                $cells[$col] = $v;
            }
            if ($cells === []) {
                continue;
            }
            $out = [];
            $max = max(array_keys($cells));
            for ($i = 0; $i <= $max; $i++) {
                $out[] = $cells[$i] ?? '';
            }
            $rows[] = $out;
        }
        return $rows;
    }

    /** Zip path of the sheet named Sheet1, else the first sheet. */
    private static function sheetPath(ZipArchive $zip): string
    {
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbXml === false || $relsXml === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $targets = [];
        $rels = self::xml($relsXml, 'workbook.xml.rels');
        foreach ($rels->Relationship as $rel) {
            $targets[(string) $rel['Id']] = (string) $rel['Target'];
        }

        $wb = self::xml($wbXml, 'workbook');
        $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $chosen = null;
        foreach ($wb->sheets->sheet as $s) {
            $rid = (string) $s->attributes($rNs)['id'];
            if ($chosen === null) {
                $chosen = $rid;
            }
            if (strcasecmp((string) $s['name'], 'Sheet1') === 0) {
                $chosen = $rid;
                break;
            }
        }

        $target = $targets[(string) $chosen] ?? 'worksheets/sheet1.xml';
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
        // A part inside the zip, never a URL or a path climbing out of it.
        if (str_contains($path, '..') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            return 'xl/worksheets/sheet1.xml';
        }
        return $path;
    }

    private static function richText(SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $t = '';
        foreach ($node->r as $r) {
            $t .= (string) $r->t;
        }
        return $t;
    }

    /** "AB12" -> 27 (zero-based column). */
    private static function colIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', strtoupper($ref), $m);
        $letters = $m[0] ?? 'A';
        if (strlen($letters) > 3) {
            return self::MAX_COLUMNS;   // past XFD: refused by the caller
        }
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }
}
