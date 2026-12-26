<?php

declare(strict_types=1);

namespace Shared;

/**
 * Минимальный генератор DOCX (Office Open XML) на чистом PHP + ZipArchive.
 * Поддерживает Markdown-подмножество: заголовки #..####, абзацы, списки,
 * таблицы, **жирный**, *курсив*, `код` и ссылки [текст](url).
 */
final class Docx
{
    public static function fromMarkdown(string $markdown, string $title = ''): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Не установлено расширение PHP zip — DOCX сформировать нельзя');
        }
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $markdown);
        $count = count($lines);
        $body = '';
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);
            if ($trimmed === '' || preg_match('/^([-*_])\1{2,}$/', $trimmed)) {
                $i++;
                continue;
            }
            if (str_starts_with($trimmed, '```')) {
                // Блок кода: собираем строки до закрывающего ``` и выводим как абзацы кода.
                $i++;
                while ($i < $count && !str_starts_with(trim($lines[$i]), '```')) {
                    $body .= self::paragraphXml(trim($lines[$i]), null, 360, false, false, true);
                    $i++;
                }
                $i++;
                continue;
            }
            // Markdown-таблица.
            if (str_contains($trimmed, '|') && isset($lines[$i + 1])
                && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/u', $lines[$i + 1])) {
                $headers = self::splitTableRow($trimmed);
                $i += 2;
                $rows = [];
                while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $rows[] = self::splitTableRow($lines[$i]);
                    $i++;
                }
                $body .= self::tableXml($headers, $rows);
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.+)$/u', $trimmed, $m)) {
                $level = strlen($m[1]);
                $style = $level === 1 ? 'Title' : ($level === 2 ? 'Heading1' : ($level === 3 ? 'Heading2' : 'Heading3'));
                $body .= self::paragraphXml(trim($m[2]), $style);
                $i++;
                continue;
            }
            if (preg_match('/^\s*[-*•]\s+(.+)$/u', $line, $m)) {
                $indentSpaces = strlen($line) - strlen(ltrim($line, ' '));
                $body .= self::paragraphXml('• ' . trim($m[1]), null, $indentSpaces >= 2 ? 720 : 360, true);
                $i++;
                continue;
            }
            if (preg_match('/^\s*(\d+)[.)]\s+(.+)$/u', $line, $m)) {
                $body .= self::paragraphXml($m[1] . '. ' . trim($m[2]), null, 360, true);
                $i++;
                continue;
            }
            // Обычный абзац (склеиваем соседние строки до пустой строки или нового блока).
            $paragraph = [];
            while ($i < $count) {
                $t = trim($lines[$i]);
                if ($t === '' || str_starts_with($t, '```')
                    || preg_match('/^(#{1,4})\s+/u', $t)
                    || preg_match('/^[-*•]\s+/u', $t)
                    || preg_match('/^\d+[.)]\s+/u', $t)) {
                    break;
                }
                if (str_contains($t, '|') && isset($lines[$i + 1])
                    && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/u', $lines[$i + 1])) {
                    break;
                }
                $paragraph[] = $t;
                $i++;
            }
            if ($paragraph !== []) {
                $body .= self::paragraphXml(implode(' ', $paragraph));
            }
        }
        return self::package($body, $title);
    }

    /** @return list<string> */
    private static function splitTableRow(string $line): array
    {
        $line = trim($line);
        $line = trim($line, '|');
        $cells = explode('|', $line);
        return array_map(static fn(string $cell): string => trim($cell), $cells);
    }

    /** @param list<string> $headers @param list<list<string>> $rows */
    private static function tableXml(array $headers, array $rows): string
    {
        $cols = max(1, count($headers));
        $widths = [];
        $totalWidth = 9000;
        $base = (int)floor($totalWidth / $cols);
        for ($c = 0; $c < $cols; $c++) {
            $widths[] = $base;
        }
        $borders = '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '</w:tblBorders>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="' . $totalWidth . '" w:type="dxa"/>' . $borders
            . '<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($widths as $w) {
            $xml .= '<w:gridCol w:w="' . $w . '"/>';
        }
        $xml .= '</w:tblGrid>';

        $allRows = array_merge([$headers], $rows);
        foreach ($allRows as $r => $cells) {
            $isHeader = $r === 0;
            $xml .= '<w:tr>';
            for ($c = 0; $c < $cols; $c++) {
                $text = (string)($cells[$c] ?? '');
                $shade = $isHeader ? '<w:shd w:val="clear" w:color="auto" w:fill="D9E2F3"/>' : '';
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="' . $widths[$c] . '" w:type="dxa"/>' . $shade . '</w:tcPr>'
                    . self::paragraphXml($text, null, 0, false, $isHeader) . '</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        $xml .= '</w:tbl>';
        // Небольшой отступ после таблицы.
        $xml .= '<w:p><w:pPr><w:spacing w:after="80"/></w:pPr></w:p>';
        return $xml;
    }

    private static function paragraphXml(
        string $text,
        ?string $style = null,
        int $indentLeft = 0,
        bool $hanging = false,
        bool $boldAll = false,
        bool $monoAll = false
    ): string {
        $pPr = '';
        if ($style !== null) {
            $pPr .= '<w:pStyle w:val="' . self::xml($style) . '"/>';
        }
        if ($indentLeft > 0) {
            $pPr .= '<w:ind w:left="' . $indentLeft . '"' . ($hanging ? ' w:hanging="240"' : '') . '/>';
        }
        return '<w:p>' . ($pPr !== '' ? '<w:pPr>' . $pPr . '</w:pPr>' : '') . self::runsXml($text, $boldAll, $monoAll) . '</w:p>';
    }

    private static function runsXml(string $text, bool $boldAll = false, bool $monoAll = false): string
    {
        $text = str_replace(["\t", "\xC2\xA0"], ' ', $text);
        $pattern = '/(\[[^\]]+\]\([^)]+\)|\*\*[^*\n]+\*\*|__[^_\n]+__|`[^`\n]+`|\*[^*\n]+\*)/u';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            $parts = [$text];
        }
        $runs = '';
        foreach ($parts as $part) {
            $bold = $boldAll;
            $italic = false;
            $mono = $monoAll;
            if (preg_match('/^\[([^\]]+)\]\(([^)]+)\)$/u', $part, $m)) {
                $part = $m[1] . ' (' . $m[2] . ')';
            } elseif (preg_match('/^\*\*(.+)\*\*$/us', $part, $m)) {
                $part = $m[1];
                $bold = true;
            } elseif (preg_match('/^__(.+)__$/us', $part, $m)) {
                $part = $m[1];
                $bold = true;
            } elseif (preg_match('/^\*(.+)\*$/us', $part, $m)) {
                $part = $m[1];
                $italic = true;
            } elseif (preg_match('/^`(.+)`$/us', $part, $m)) {
                $part = $m[1];
                $mono = true;
            }
            $rPr = '';
            if ($mono) {
                $rPr .= '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas"/>';
            }
            if ($bold) {
                $rPr .= '<w:b/>';
            }
            if ($italic) {
                $rPr .= '<w:i/>';
            }
            $runs .= '<w:r>' . ($rPr !== '' ? '<w:rPr>' . $rPr . '</w:rPr>' : '')
                . '<w:t xml:space="preserve">' . self::xml($part) . '</w:t></w:r>';
        }
        if ($runs === '') {
            $runs = '<w:r><w:t></w:t></w:r>';
        }
        return $runs;
    }

    private static function xml(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function package(string $bodyXml, string $title): string
    {
        $title = trim($title) !== '' ? $title : 'Документ';
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $bodyXml
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/>'
            . '<w:cols w:space="708"/></w:sectPr></w:body></w:document>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr>'
            . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'
            . '<w:sz w:val="22"/><w:szCs w:val="22"/>'
            . '<w:lang w:val="ru-RU" w:eastAsia="ru-RU" w:bidi="ar-SA"/>'
            . '</w:rPr></w:rPrDefault><w:pPrDefault><w:pPr>'
            . '<w:spacing w:after="120" w:line="276" w:lineRule="auto"/>'
            . '</w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:spacing w:before="120" w:after="240"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="1F3864"/><w:sz w:val="36"/><w:szCs w:val="36"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="280" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="1F3864"/><w:sz w:val="28"/><w:szCs w:val="28"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="220" w:after="100"/><w:outlineLvl w:val="1"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="2E5496"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading3"><w:name w:val="heading 3"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="180" w:after="80"/><w:outlineLvl w:val="2"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="2E5496"/><w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr></w:style>'
            . '</w:styles>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $docRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::xml($title) . '</dc:title>'
            . '<dc:creator>Telegram Assistant</dc:creator><cp:lastModifiedBy>Telegram Assistant</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';

        $app = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Telegram Assistant</Application></Properties>';

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать временный файл для DOCX');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось создать DOCX-архив');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('word/document.xml', $document);
        $zip->addFromString('word/styles.xml', $styles);
        $zip->addFromString('word/_rels/document.xml.rels', $docRels);
        $zip->addFromString('docProps/core.xml', $core);
        $zip->addFromString('docProps/app.xml', $app);
        if (!$zip->close()) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось записать DOCX-архив');
        }
        $bytes = file_get_contents($tmp);
        @unlink($tmp);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('Не удалось прочитать собранный DOCX');
        }
        return $bytes;
    }
}
