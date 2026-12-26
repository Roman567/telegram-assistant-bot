<?php

declare(strict_types=1);

namespace Shared;

/**
 * Минимальный генератор XLSX (Office Open XML SpreadsheetML) на чистом PHP + ZipArchive.
 *
 * Вход — Markdown-таблицы (одна или несколько). Каждая таблица становится листом книги.
 * Перед таблицей можно указать заголовок `## Название листа`. Если таблиц нет, строки
 * разбираются как CSV/TSV (разделитель табуляция или `;`) либо как один столбец.
 *
 * Поддерживаются: несколько листов, числовые ячейки (целые/дробные), шапка с закреплением,
 * автофильтр, переносы строк в ячейках и базовые стили.
 */
final class Xlsx
{
    private const MAX_SHEETS = 20;
    private const MAX_ROWS = 2000;
    private const MAX_COLS = 100;

    /**
     * Собрать XLSX из Markdown-таблиц.
     */
    public static function fromMarkdown(string $markdown, string $title = ''): string
    {
        $defaultName = trim($title) !== '' ? trim($title) : 'Таблица';
        return self::fromSheets(self::parseMarkdown($markdown, $defaultName), $title);
    }

    /**
     * Собрать XLSX из массива листов.
     *
     * @param list<array{name?: string, rows: list<list<mixed>|mixed>}> $sheets
     */
    public static function fromSheets(array $sheets, string $title = ''): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Не установлено расширение PHP zip — XLSX сформировать нельзя');
        }
        $defaultName = trim($title) !== '' ? trim($title) : 'Таблица';
        $sheets = self::finalizeSheets($sheets, $defaultName);
        $sheetCount = count($sheets);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $docTitle = trim($title) !== '' ? trim($title) : $sheets[0]['name'];

        $sheetOverrides = '';
        $workbookSheets = '';
        $workbookRels = '';
        foreach ($sheets as $i => $sheet) {
            $n = $i + 1;
            $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheets .= '<sheet name="' . self::esc($sheet['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $workbookRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        }
        $workbookRels .= '<Relationship Id="rId' . ($sheetCount + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . $sheetOverrides
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView activeTab="0"/></bookViews>'
            . '<sheets>' . $workbookSheets . '</sheets>'
            . '<calcPr calcId="191029" fullCalcOnLoad="1"/>'
            . '</workbook>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="# ##0"/>'
            . '<numFmt numFmtId="165" formatCode="# ##0.00"/>'
            . '</numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E78"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/>'
            . '<tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/>'
            . '</styleSheet>';

        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::esc($docTitle) . '</dc:title>'
            . '<dc:creator>Telegram Assistant</dc:creator><cp:lastModifiedBy>Telegram Assistant</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';

        $app = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Telegram Assistant</Application></Properties>';

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать временный файл для XLSX');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось создать XLSX-архив');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('docProps/core.xml', $core);
        $zip->addFromString('docProps/app.xml', $app);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $workbookRels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $styles);
        foreach ($sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', self::sheetXml($sheet));
        }
        if (!$zip->close()) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось записать XLSX-архив');
        }
        $bytes = file_get_contents($tmp);
        @unlink($tmp);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('Не удалось прочитать собранный XLSX');
        }
        return $bytes;
    }

    /**
     * Разобрать Markdown в листы: таблицы + заголовки перед ними.
     *
     * @return list<array{name: string, rows: list<list<string|int|float>>}>
     */
    public static function parseMarkdown(string $markdown, string $defaultName = 'Таблица'): array
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $markdown);
        $count = count($lines);
        $sheets = [];
        $pendingName = '';
        $i = 0;
        while ($i < $count) {
            $rawLine = $lines[$i];
            $trimmed = trim($rawLine);
            if ($trimmed === '') {
                $i++;
                continue;
            }
            if (preg_match('/^#{1,6}\s+(.+)$/u', $trimmed, $m)) {
                $pendingName = self::cleanHeading($m[1]);
                $i++;
                continue;
            }
            if (preg_match('/^(?:Лист|Sheet)\s*[:\-—]\s*(.+)$/iu', $trimmed, $m)) {
                $pendingName = self::cleanHeading($m[1]);
                $i++;
                continue;
            }
            if (preg_match('/^\*\*([^*]{2,80})\*\*\s*:?\s*$/u', $trimmed, $m) && isset($lines[$i + 1]) && self::isTableStart($lines, $i + 1)) {
                $pendingName = self::cleanHeading($m[1]);
                $i++;
                continue;
            }
            if (self::isTableStart($lines, $i)) {
                $rows = [self::splitRow($trimmed)];
                $i += 2;
                while ($i < $count) {
                    $rowLine = trim($lines[$i]);
                    if ($rowLine === '' || !str_contains($rowLine, '|') || preg_match('/^#{1,6}\s+/u', $rowLine)) {
                        break;
                    }
                    $rows[] = self::splitRow($rowLine);
                    $i++;
                }
                $sheets[] = ['name' => $pendingName, 'rows' => $rows];
                $pendingName = '';
                continue;
            }
            $i++;
        }

        if ($sheets !== []) {
            return self::finalizeSheets($sheets, $defaultName);
        }

        // Fallback: строки без таблиц — CSV/TSV или один столбец.
        $textLines = [];
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '' || preg_match('/^#{1,6}\s+/u', $t)) {
                continue;
            }
            if (preg_match('/^[-*•]\s+(.+)$/u', $t, $m)) {
                $t = trim($m[1]);
            }
            if ($t !== '') {
                $textLines[] = $t;
            }
        }
        if ($textLines === []) {
            return [['name' => $defaultName, 'rows' => []]];
        }
        $hasTab = false;
        $hasSemicolon = false;
        $hasPipe = false;
        foreach ($textLines as $line) {
            $hasTab = $hasTab || str_contains($line, "\t");
            $hasSemicolon = $hasSemicolon || str_contains($line, ';');
            $hasPipe = $hasPipe || str_contains($line, '|');
        }
        $rows = [];
        foreach ($textLines as $line) {
            if ($hasTab) {
                $cells = explode("\t", $line);
            } elseif ($hasSemicolon) {
                $cells = str_getcsv($line, ';', '"', '');
            } elseif ($hasPipe) {
                $cells = self::splitRow($line);
            } else {
                $cells = [$line];
            }
            $cells = array_map(static fn($cell): string|int|float => self::cleanCell($cell), $cells);
            $rows[] = array_values($cells);
        }
        return self::finalizeSheets([['name' => $defaultName, 'rows' => $rows]], $defaultName);
    }

    /** @param list<string> $lines */
    private static function isTableStart(array $lines, int $index): bool
    {
        if (!isset($lines[$index + 1])) {
            return false;
        }
        $header = trim($lines[$index]);
        $delimiter = trim($lines[$index + 1]);
        if (!str_contains($header, '|') || !str_contains($delimiter, '|') || !str_contains($delimiter, '-')) {
            return false;
        }
        return (bool)preg_match('/^\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?$/u', $delimiter);
    }

    /** @return list<string> */
    private static function splitRow(string $line): array
    {
        $line = trim($line);
        $line = trim($line, '|');
        $placeholder = "\x1F";
        $line = str_replace('\|', $placeholder, $line);
        $cells = explode('|', $line);
        return array_map(static fn(string $cell): string => str_replace($placeholder, '|', trim($cell)), $cells);
    }

    /**
     * @param list<array{name?: string, rows?: array<mixed>}> $sheets
     * @return list<array{name: string, rows: list<list<string|int|float>>}>
     */
    private static function finalizeSheets(array $sheets, string $defaultName): array
    {
        $out = [];
        $used = [];
        foreach (array_values($sheets) as $index => $sheet) {
            if (count($out) >= self::MAX_SHEETS) {
                break;
            }
            $rawName = trim((string)($sheet['name'] ?? ''));
            if ($rawName === '') {
                $rawName = $defaultName . (count($sheets) > 1 ? ' ' . ($index + 1) : '');
            }
            $name = self::uniqueSheetName($rawName, $used, count($out) + 1);
            $rowsIn = is_array($sheet['rows'] ?? null) ? $sheet['rows'] : [];
            $rows = [];
            $maxCols = 0;
            foreach (array_values($rowsIn) as $r => $row) {
                if ($r >= self::MAX_ROWS) {
                    break;
                }
                $row = is_array($row) ? array_values($row) : [$row];
                $cells = [];
                foreach (array_slice($row, 0, self::MAX_COLS) as $cell) {
                    $cells[] = self::cleanCell($cell);
                }
                $maxCols = max($maxCols, count($cells));
                $rows[] = $cells;
            }
            foreach ($rows as &$row) {
                while (count($row) < $maxCols) {
                    $row[] = '';
                }
            }
            unset($row);
            $out[] = ['name' => $name, 'rows' => $rows];
        }
        if ($out === []) {
            $used = [];
            $out[] = ['name' => self::uniqueSheetName($defaultName, $used, 1), 'rows' => []];
        }
        return $out;
    }

    /** @param array<string, bool> $used */
    private static function uniqueSheetName(string $raw, array &$used, int $fallbackIndex): string
    {
        $name = preg_replace('/[\[\]:*?\/\\\\]+/u', ' ', $raw) ?? $raw;
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $name = trim($name, " '\"");
        if ($name === '') {
            $name = 'Лист' . $fallbackIndex;
        }
        $name = mb_substr($name, 0, 31, 'UTF-8');
        $base = $name;
        $n = 2;
        while (isset($used[mb_strtolower($name, 'UTF-8')])) {
            $suffix = ' (' . $n . ')';
            $name = mb_substr($base, 0, 31 - mb_strlen($suffix, 'UTF-8'), 'UTF-8') . $suffix;
            $n++;
        }
        $used[mb_strtolower($name, 'UTF-8')] = true;
        return $name;
    }

    private static function cleanHeading(string $raw): string
    {
        $raw = str_replace(['**', '__', '`'], '', $raw);
        $raw = preg_replace('/^\d+[.)]\s+/u', '', trim($raw)) ?? trim($raw);
        return trim($raw, " \t\n\r\0\x0B:—-");
    }

    private static function cleanCell(mixed $raw): string|int|float
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw;
        }
        if (is_bool($raw)) {
            return $raw ? 'Да' : 'Нет';
        }
        if ($raw === null) {
            return '';
        }
        $text = (string)$raw;
        $text = str_replace(["\r\n", "\r", "\xC2\xA0", "\xE2\x80\xAF"], ["\n", "\n", ' ', ' '], $text);
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        // Markdown-ссылки: оставляем текст и URL, чтобы ссылка не потерялась в таблице.
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/u', static function (array $m): string {
            $label = trim($m[1]);
            $url = trim($m[2]);
            if ($label === '' || $label === $url || preg_match('#^https?://#i', $label)) {
                return $url;
            }
            return $label . ' (' . $url . ')';
        }, $text) ?? $text;
        $text = str_replace(['**', '__', '`', '<br>', '<br/>', '<br />'], ['', '', '', "\n", "\n", "\n"], $text);
        $text = preg_replace('/(?<![\p{L}\p{N}])\*(?!\s)([^*\n]+)\*(?![\p{L}\p{N}])/u', '$1', $text) ?? $text;
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        // Числа: «50 000», «1 234,56», «-42». Ведущие нули и телефоны/даты не трогаем.
        $numeric = preg_replace('/[ \n]/', '', $text) ?? $text;
        $isGrouped = (bool)preg_match('/^-?\d{1,3}(?: \d{3})+(?:[.,]\d+)?$/u', $text);
        $isPlain = (bool)preg_match('/^-?\d+(?:[.,]\d+)?$/u', $text);
        if (($isGrouped || $isPlain) && !preg_match('/^-?0\d/', $numeric)) {
            $normalized = str_replace(',', '.', $numeric);
            if (str_contains($normalized, '.')) {
                return (float)$normalized;
            }
            $int = (int)$normalized;
            if ((string)$int === ltrim($normalized, '+')) {
                return $int;
            }
            return (float)$normalized;
        }
        return $text;
    }

    /** @param array{name: string, rows: list<list<string|int|float>>} $sheet */
    private static function sheetXml(array $sheet): string
    {
        $rows = $sheet['rows'];
        $rowCount = count($rows);
        $colCount = 0;
        foreach ($rows as $row) {
            $colCount = max($colCount, count($row));
        }
        if ($colCount === 0) {
            $colCount = 1;
        }
        $widths = array_fill(0, $colCount, 10);
        foreach ($rows as $row) {
            foreach ($row as $c => $cell) {
                if (!isset($widths[$c])) {
                    $widths[$c] = 10;
                }
                $text = is_string($cell) ? $cell : (string)$cell;
                $maxLine = 0;
                foreach (explode("\n", $text) as $line) {
                    $maxLine = max($maxLine, mb_strlen($line, 'UTF-8'));
                }
                $widths[$c] = max($widths[$c], min(50, $maxLine + 2));
            }
        }
        $lastCol = self::colLetters($colCount);
        $dimension = $rowCount > 0 ? 'A1:' . $lastCol . $rowCount : 'A1';
        $colsXml = '';
        foreach ($widths as $c => $width) {
            $n = $c + 1;
            $colsXml .= '<col min="' . $n . '" max="' . $n . '" width="' . $width . '" customWidth="1"/>';
        }

        $sheetViews = '<sheetViews><sheetView workbookViewId="0">';
        if ($rowCount > 0) {
            $sheetViews .= '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>';
        }
        $sheetViews .= '</sheetView></sheetViews>';

        $sheetData = '';
        foreach ($rows as $r => $row) {
            $rowNum = $r + 1;
            $isHeader = $r === 0;
            $cellsXml = '';
            foreach ($row as $c => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                $ref = self::colLetters($c + 1) . $rowNum;
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    $value = (string)$value;
                }
                if (is_int($value) || is_float($value)) {
                    if ($isHeader) {
                        $cellsXml .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t xml:space="preserve">' . self::esc((string)$value) . '</t></is></c>';
                        continue;
                    }
                    $style = (is_float($value) && floor($value) != $value) ? 3 : 2;
                    $num = is_float($value) ? rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') : (string)$value;
                    if ($num === '-0' || $num === '') {
                        $num = '0';
                    }
                    $cellsXml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $num . '</v></c>';
                } else {
                    $styleAttr = $isHeader ? ' s="1"' : '';
                    $cellsXml .= '<c r="' . $ref . '"' . $styleAttr . ' t="inlineStr"><is><t xml:space="preserve">' . self::esc($value) . '</t></is></c>';
                }
            }
            $attrs = ' r="' . $rowNum . '"';
            if ($isHeader) {
                $attrs .= ' ht="22" customHeight="1"';
            }
            $sheetData .= '<row' . $attrs . '>' . $cellsXml . '</row>';
        }

        $autoFilter = $rowCount > 1 ? '<autoFilter ref="A1:' . $lastCol . $rowCount . '"/>' : '';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="' . $dimension . '"/>'
            . $sheetViews
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . ($colsXml !== '' ? '<cols>' . $colsXml . '</cols>' : '')
            . '<sheetData>' . $sheetData . '</sheetData>'
            . $autoFilter
            . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . '</worksheet>';
    }

    private static function colLetters(int $index): string
    {
        $letters = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $index = intdiv($index - 1, 26);
        }
        return $letters;
    }

    private static function esc(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
