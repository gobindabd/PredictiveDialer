<?php

namespace App\Core;

/**
 * Minimal zero-dependency XLSX writer.
 *
 * Builds a valid .xlsx (Office Open XML) file entirely in memory using
 * PHP's built-in ZipArchive extension.  Supports:
 *   - Bold, coloured header row with frozen top row
 *   - Auto-column widths (capped at 60 chars)
 *   - Numeric cells (numbers stored as numbers, not text)
 *   - Phone-number safety: strings starting with a leading zero are always
 *     kept as text so Excel does not strip the zero
 *   - Auto-filter on the header row
 */
class XlsxWriter
{
    /** @var array<int, array<int, scalar|null>> */
    private array $rows = [];

    /** @var array<int, int> column index → max character width seen */
    private array $colWidths = [];

    public function addRow(array $values): void
    {
        $this->rows[] = array_values($values);

        foreach ($values as $i => $v) {
            $len = mb_strlen((string) $v);
            $this->colWidths[$i] = max($this->colWidths[$i] ?? 6, min($len + 2, 60));
        }
    }

    /**
     * Send the file to the browser as an attachment and terminate.
     */
    public function download(string $filename): never
    {
        $xlsx = $this->build();

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($xlsx));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo $xlsx;
        exit;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Private build helpers
    // ──────────────────────────────────────────────────────────────────────────

    private function build(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        try {
            $zip = new \ZipArchive();
            $zip->open($tmp, \ZipArchive::OVERWRITE);

            $zip->addFromString('[Content_Types].xml',        $this->contentTypes());
            $zip->addFromString('_rels/.rels',                $this->rootRels());
            $zip->addFromString('xl/workbook.xml',            $this->workbook());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
            $zip->addFromString('xl/styles.xml',              $this->styles());
            $zip->addFromString('xl/worksheets/sheet1.xml',   $this->sheet());

            $zip->close();
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml"  ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml"          ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml"            ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" '
            .   'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
            .   'Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .          'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" '
            .   'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
            .   'Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" '
            .   'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" '
            .   'Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function styles(): string
    {
        // Style index 0 = normal cell
        // Style index 1 = header cell (bold, white text, dark-blue fill, centered)
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            .   '<font><sz val="11"/><name val="Calibri"/></font>'
            .   '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            .   '<fill><patternFill patternType="none"/></fill>'
            .   '<fill><patternFill patternType="gray125"/></fill>'
            .   '<fill><patternFill patternType="solid"><fgColor rgb="FF1A3C6E"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .   '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0">'
            .     '<alignment horizontal="center" vertical="center"/>'
            .   '</xf>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private function sheet(): string
    {
        $totalCols = count($this->colWidths);

        // ── Column widths ──────────────────────────────────────────────────
        $colDefs = '';
        foreach ($this->colWidths as $i => $w) {
            $n       = $i + 1;
            $colDefs .= '<col min="' . $n . '" max="' . $n . '" width="' . $w . '" customWidth="1"/>';
        }

        // ── Freeze top row ────────────────────────────────────────────────
        $lastCol   = $totalCols > 0 ? $this->colLetter($totalCols) : 'A';
        $headerRef = 'A1:' . $lastCol . '1';

        // ── Rows ──────────────────────────────────────────────────────────
        $sheetData = '';
        foreach ($this->rows as $rowIdx => $row) {
            $rowNum  = $rowIdx + 1;
            $isHeader = $rowIdx === 0;
            $cells   = '';

            foreach ($row as $colIdx => $value) {
                $ref   = $this->colLetter($colIdx + 1) . $rowNum;
                $style = $isHeader ? ' s="1"' : '';
                $str   = (string) ($value ?? '');

                // Store as number if the value is numeric AND does not have a
                // leading zero (phone numbers like "0412…" must stay as text).
                if (
                    $str !== ''
                    && is_numeric($str)
                    && !preg_match('/^0\d/', $str)
                ) {
                    $cells .= '<c r="' . $ref . '"' . $style . '>'
                            . '<v>' . $this->esc($str) . '</v>'
                            . '</c>';
                } else {
                    $cells .= '<c r="' . $ref . '" t="inlineStr"' . $style . '>'
                            . '<is><t>' . $this->esc($str) . '</t></is>'
                            . '</c>';
                }
            }

            $sheetData .= '<row r="' . $rowNum . '">' . $cells . '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews>'
            .   '<sheetView workbookViewId="0">'
            .     '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            .     '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
            .   '</sheetView>'
            . '</sheetViews>'
            . '<cols>' . $colDefs . '</cols>'
            . '<sheetData>' . $sheetData . '</sheetData>'
            . '<autoFilter ref="' . $this->esc($headerRef) . '"/>'
            . '</worksheet>';
    }

    /** Convert a 1-based column number to an Excel letter reference (A, B, …, Z, AA, …). */
    private function colLetter(int $n): string
    {
        $result = '';
        while ($n > 0) {
            $n--;
            $result = chr(65 + ($n % 26)) . $result;
            $n      = intdiv($n, 26);
        }
        return $result;
    }

    private function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
