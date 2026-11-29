<?php
declare(strict_types=1);

/**
 * Well-organised Excel (.xlsx) files: a title, group bands over the columns, a coloured header row,
 * banded rows, frozen header + first columns, filters on every column and sensible column widths.
 * Text is written as plain text (never as formulas). Needs PHP's ZipArchive (installed in the Docker image).
 *
 * A sheet: [
 *   'name'     => 'Students',                       // tab name (max 31 chars)
 *   'title'    => 'Students — Minahil',             // optional big title on row 1
 *   'subtitle' => 'Exported 27 Nov 2026 · 91 rows', // optional line under the title
 *   'groups'   => [['Student basics', 5], ...],     // optional bands over the headers: [label, number of columns]
 *   'headers'  => ['SR #', 'Name', ...],
 *   'rows'     => [[...], ...],
 *   'freeze_cols' => 2,                             // columns kept in view while scrolling right
 *   'wrap'     => [9, 10],                          // column indexes whose long text wraps
 *   'filter'   => true,
 * ]
 */

function xlsx_col(int $i): string {
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + (($i - 1) % 26)) . $s;
    return $s;
}
function xlsx_text(string $v): string {
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '';
    if (mb_strlen($v) > 32000) $v = mb_substr($v, 0, 32000);
    return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function xlsx_styled_build(array $sheets): string {
    if (!class_exists('ZipArchive')) return '';
    // style ids (cellXfs order below)
    $S = ['title' => 1, 'sub' => 2, 'group' => 3, 'head' => 4, 'body' => 5, 'band' => 6, 'wrap' => 7, 'wrapBand' => 8, 'label' => 9, 'num' => 10];
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="6">'
        . '<font><sz val="10.5"/><color rgb="FF1F2937"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="16"/><color rgb="FF0F5D9E"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><i/><sz val="10"/><color rgb="FF4A6580"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="10.5"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="10.5"/><color rgb="FF12304B"/><name val="Calibri"/><family val="2"/></font>'
        . '</fonts>'
        . '<fills count="5">'
        . '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F5D9E"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF12304B"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF6FC"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFD6E2EE"/></left><right style="thin"><color rgb="FFD6E2EE"/></right><top style="thin"><color rgb="FFD6E2EE"/></top><bottom style="thin"><color rgb="FFD6E2EE"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="11">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                                       // 0 default
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="center"/></xf>'                                                       // 1 title
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                                         // 2 subtitle
        . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'   // 3 group band
        . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'       // 4 header
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'                                     // 5 body
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'                       // 6 body, banded
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'                        // 7 wrap
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'          // 8 wrap, banded
        . '<xf numFmtId="0" fontId="5" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'                                                           // 9 label
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                                                                 // 10 number
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $sheetXml = [];
    $names = [];
    foreach (array_values($sheets) as $si => $sh) {
        $headers = array_values($sh['headers'] ?? []);
        $rows = array_values($sh['rows'] ?? []);
        $nCols = max(1, count($headers));
        $wrap = array_flip($sh['wrap'] ?? []);
        $r = 0; $out = ''; $merges = [];
        $cell = function (int $row, int $col, $v, int $style) {
            $ref = xlsx_col($col) . $row;
            if ($v === null || $v === '') return '<c r="' . $ref . '" s="' . $style . '"/>';
            if (is_int($v) || is_float($v)) return '<c r="' . $ref . '" s="' . $style . '"><v>' . $v . '</v></c>';
            return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_text((string)$v) . '</t></is></c>';
        };
        if (!empty($sh['title'])) {
            $r++; $out .= '<row r="' . $r . '" ht="26" customHeight="1">' . $cell($r, 0, $sh['title'], $S['title']) . '</row>';
            $merges[] = 'A' . $r . ':' . xlsx_col(min($nCols, 12) - 1) . $r;
        }
        if (!empty($sh['subtitle'])) {
            $r++; $out .= '<row r="' . $r . '">' . $cell($r, 0, $sh['subtitle'], $S['sub']) . '</row>';
            $merges[] = 'A' . $r . ':' . xlsx_col(min($nCols, 12) - 1) . $r;
        }
        if (!empty($sh['title']) || !empty($sh['subtitle'])) { $r++; $out .= '<row r="' . $r . '" ht="6" customHeight="1"/>'; }
        if (!empty($sh['groups'])) {
            $r++; $c = 0; $line = '';
            foreach ($sh['groups'] as [$label, $span]) {
                $span = max(1, (int)$span);
                for ($k = 0; $k < $span; $k++) $line .= $cell($r, $c + $k, $k === 0 ? $label : '', $S['group']);
                if ($span > 1) $merges[] = xlsx_col($c) . $r . ':' . xlsx_col($c + $span - 1) . $r;
                $c += $span;
            }
            $out .= '<row r="' . $r . '" ht="20" customHeight="1">' . $line . '</row>';
        }
        $r++; $headRow = $r; $line = '';
        foreach ($headers as $c => $h) $line .= $cell($r, $c, (string)$h, $S['head']);
        $out .= '<row r="' . $r . '" ht="32" customHeight="1">' . $line . '</row>';
        // widths from the content
        $w = [];
        foreach ($headers as $c => $h) $w[$c] = min(30, max(8, mb_strlen((string)$h) * 0.9 + 2));
        foreach ($rows as $i => $row) {
            $r++; $line = ''; $banded = $i % 2 === 1;
            foreach (array_values($row) as $c => $v) {
                if (is_string($v) && preg_match('/^-?\d{1,12}$/', $v) && !preg_match('/^0\d/', $v) && empty($sh['text_cols'][$c])) $v = (int)$v;   // whole numbers as numbers (keeps phone numbers and leading zeros as text)
                $style = isset($wrap[$c]) ? ($banded ? $S['wrapBand'] : $S['wrap']) : ($banded ? $S['band'] : $S['body']);
                $line .= $cell($r, $c, $v, $style);
                $len = is_string($v) ? max(array_map('mb_strlen', explode("\n", $v))) : strlen((string)$v);
                $w[$c] = max($w[$c] ?? 8, min(isset($wrap[$c]) ? 48 : 40, $len + 2));
            }
            $out .= '<row r="' . $r . '">' . $line . '</row>';
        }
        $cols = '<cols>';
        foreach ($w as $c => $width) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . round($width, 1) . '" customWidth="1"/>';
        $cols .= '</cols>';
        $fc = (int)($sh['freeze_cols'] ?? 0);
        $pane = '<pane' . ($fc ? ' xSplit="' . $fc . '"' : '') . ' ySplit="' . $headRow . '" topLeftCell="' . xlsx_col($fc) . ($headRow + 1) . '" activePane="' . ($fc ? 'bottomRight' : 'bottomLeft') . '" state="frozen"/>';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><outlinePr summaryBelow="0"/><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="A1:' . xlsx_col($nCols - 1) . max($r, 1) . '"/>'
            . '<sheetViews><sheetView workbookViewId="0" zoomScale="100"' . ($si === 0 ? ' tabSelected="1"' : '') . '>' . ($rows ? $pane : '') . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="16"/>' . $cols . '<sheetData>' . $out . '</sheetData>';
        if (($sh['filter'] ?? true) && $rows) $xml .= '<autoFilter ref="A' . $headRow . ':' . xlsx_col($nCols - 1) . $r . '"/>';
        if ($merges) $xml .= '<mergeCells count="' . count($merges) . '">' . implode('', array_map(fn($m) => '<mergeCell ref="' . $m . '"/>', $merges)) . '</mergeCells>';
        $xml .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
              . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
        $sheetXml[] = $xml;
        $nm = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', (string)($sh['name'] ?? 'Sheet' . ($si + 1))), 0, 31);
        while (in_array($nm, $names, true)) $nm = mb_substr($nm, 0, 28) . ' ' . ($si + 1);
        $names[] = $nm;
    }

    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>';
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $wbSheets = '';
    $defined = '';
    foreach ($sheetXml as $i => $_) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $wbSheets .= '<sheet name="' . xlsx_text($names[$i]) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        if (preg_match('/<autoFilter ref="([^"]+)"/', $sheetXml[$i], $m)) {
            [$a, $b] = explode(':', $m[1]);
            $abs = fn($ref) => preg_replace('/^([A-Z]+)(\d+)$/', '\$$1\$$2', $ref);
            $defined .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . str_replace("'", "''", $names[$i]) . '\'!' . $abs($a) . ':' . $abs($b) . '</definedName>';
        }
    }
    $ct .= '</Types>';
    $wbRels .= '<Relationship Id="rId' . (count($sheetXml) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $wbSheets . '</sheets>' . ($defined ? '<definedNames>' . $defined . '</definedNames>' : '') . '</workbook>';
    $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>' . xlsx_text((string)($sheets[0]['title'] ?? 'Export')) . '</dc:title><dc:creator>ScholarshipHive Edutancy</dc:creator>'
        . '<dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>';

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) return '';
    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
    $zip->addFromString('docProps/core.xml', $core);
    $zip->addFromString('xl/workbook.xml', $wb);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/styles.xml', $styles);
    foreach ($sheetXml as $i => $xml) $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $xml);
    $zip->close();
    $bin = (string)file_get_contents($tmp);
    @unlink($tmp);
    return $bin;
}

/** Send the workbook to the browser. Returns false when it could not be built (the caller can fall back to CSV). */
function xlsx_styled_download(string $filename, array $sheets): bool {
    $bin = xlsx_styled_build($sheets);
    if ($bin === '') return false;
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
    header('Content-Length: ' . strlen($bin));
    header('Cache-Control: private, no-cache, must-revalidate');
    echo $bin;
    return true;
}
