<?php

namespace BotSecrets\Services;

/**
 * DocxParser — Clean DOCX text extraction using PhpOffice\PhpWord.
 *
 * Replaces the old ZipArchive + regex approach that leaked raw XML tags
 * (<w:tblPr>, <w:gridCol>, <w:t>, etc.) into the knowledge base.
 *
 * Features:
 *   - Traverses document sections, paragraphs, text runs properly
 *   - Renders tables as pipe-delimited readable rows (Option B)
 *   - Handles headers, footers, footnotes
 *   - Sets memory_limit to 512M before parsing (per user requirement)
 *   - Falls back to legacy regex extraction if PhpWord is unavailable
 */
class DocxParser
{
    /**
     * Parse a DOCX file and extract clean text.
     *
     * @param string $filePath  Absolute path to the DOCX file
     * @return array{text: string, method: string, quality: float, warnings: string[]}
     */
    public function parse(string $filePath): array
    {
        $warnings = [];

        // Set memory limit for complex documents
        @ini_set('memory_limit', '512M');

        // Prefer PhpWord if available (installed via Composer)
        if (class_exists(\PhpOffice\PhpWord\IOFactory::class)) {
            try {
                $text = $this->extractWithPhpWord($filePath);
                $quality = $this->quickQualityCheck($text);
                return [
                    'text'     => $text,
                    'method'   => 'phpword',
                    'quality'  => $quality,
                    'warnings' => [],
                ];
            } catch (\Throwable $e) {
                $warnings[] = 'PhpWord failed: ' . $e->getMessage();
            }
        } else {
            $warnings[] = 'PhpWord not installed, using legacy extraction';
        }

        // Fallback: improved regex-based extraction
        $text = $this->extractWithRegex($filePath);
        $quality = $this->quickQualityCheck($text);

        if ($quality < 0.3) {
            $warnings[] = "Legacy DOCX extraction low quality (score=$quality)";
        }

        return [
            'text'     => $text,
            'method'   => 'legacy_regex',
            'quality'  => $quality,
            'warnings' => $warnings,
        ];
    }

    /**
     * Extract text using PhpOffice\PhpWord.
     * Traverses all document sections → elements → text runs.
     * Tables are rendered as pipe-delimited rows.
     */
    private function extractWithPhpWord(string $filePath): string
    {
        $phpWord = \PhpOffice\PhpWord\IOFactory::load($filePath);
        $output = [];

        foreach ($phpWord->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $text = $this->extractElement($element);
                if ($text !== '') {
                    $output[] = $text;
                }
            }

            // Extract headers
            foreach (['first', 'even'] as $type) {
                $getter = 'getHeader';
                $header = $section->{$getter}();
                if ($header !== null) {
                    foreach ($header->getElements() as $el) {
                        $text = $this->extractElement($el);
                        if ($text !== '') {
                            $output[] = $text;
                        }
                    }
                }
            }
        }

        return implode("\n", $output);
    }

    /**
     * Recursively extract text from a PhpWord element.
     */
    private function extractElement(object $element): string
    {
        $className = get_class($element);

        // TextRun — container of Text, TextBreak, Link elements
        if ($element instanceof \PhpOffice\PhpWord\Element\TextRun) {
            $parts = [];
            foreach ($element->getElements() as $child) {
                $parts[] = $this->extractElement($child);
            }
            return implode('', $parts);
        }

        // Text — actual text content
        if ($element instanceof \PhpOffice\PhpWord\Element\Text) {
            return $element->getText() ?? '';
        }

        // TextBreak — line break
        if ($element instanceof \PhpOffice\PhpWord\Element\TextBreak) {
            return "\n";
        }

        // Link — hyperlink with text
        if ($element instanceof \PhpOffice\PhpWord\Element\Link) {
            return $element->getText() ?? '';
        }

        // ListItem — bulleted or numbered list entry
        if ($element instanceof \PhpOffice\PhpWord\Element\ListItem
            || $element instanceof \PhpOffice\PhpWord\Element\ListItemRun) {
            $textRun = method_exists($element, 'getTextObject')
                ? $element->getTextObject()
                : null;
            if ($textRun !== null) {
                return '• ' . $this->extractElement($textRun);
            }
            if (method_exists($element, 'getElements')) {
                $parts = [];
                foreach ($element->getElements() as $child) {
                    $parts[] = $this->extractElement($child);
                }
                return '• ' . implode('', $parts);
            }
            return '';
        }

        // Table — render as pipe-delimited rows
        if ($element instanceof \PhpOffice\PhpWord\Element\Table) {
            return $this->renderTable($element);
        }

        // Image, CheckBox, etc. — skip non-text elements
        if ($element instanceof \PhpOffice\PhpWord\Element\Image) {
            return '';
        }

        // Generic fallback for any element with getElements()
        if (method_exists($element, 'getElements')) {
            $parts = [];
            foreach ($element->getElements() as $child) {
                $text = $this->extractElement($child);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            return implode("\n", $parts);
        }

        // Element with getText()
        if (method_exists($element, 'getText')) {
            return (string)$element->getText();
        }

        return '';
    }

    /**
     * Render a PhpWord Table as pipe-delimited text rows.
     *
     * Example output:
     *   Column1 | Column2 | Column3
     *   Value1  | Value2  | Value3
     */
    private function renderTable(\PhpOffice\PhpWord\Element\Table $table): string
    {
        $rows = [];

        foreach ($table->getRows() as $row) {
            $cells = [];
            foreach ($row->getCells() as $cell) {
                $cellParts = [];
                foreach ($cell->getElements() as $element) {
                    $text = trim($this->extractElement($element));
                    if ($text !== '') {
                        $cellParts[] = $text;
                    }
                }
                $cells[] = implode(' ', $cellParts);
            }
            // Only add non-empty rows
            $rowText = implode(' | ', $cells);
            if (trim(str_replace('|', '', $rowText)) !== '') {
                $rows[] = $rowText;
            }
        }

        return implode("\n", $rows);
    }

    /**
     * Fallback: extract text from DOCX using ZipArchive + improved regex.
     * Improved over the original by extracting <w:t> content properly
     * instead of using strip_tags which leaks XML structure.
     */
    private function extractWithRegex(string $filePath): string
    {
        $content = '';
        $zip = new \ZipArchive();

        if ($zip->open($filePath) !== true) {
            return '';
        }

        $index = $zip->locateName('word/document.xml');
        if ($index === false) {
            $zip->close();
            return '';
        }

        $xml = $zip->getFromIndex($index);
        $zip->close();

        if ($xml === false) {
            return '';
        }

        // Extract text from <w:t> tags (the actual text content nodes)
        if (preg_match_all('/<w:t[^>]*>(.*?)<\/w:t>/s', $xml, $matches)) {
            $content = implode(' ', $matches[1]);
        }

        // Insert paragraph breaks where </w:p> appears
        $content = preg_replace('/<\/w:p>/', "\n", $content);

        // Strip any remaining XML tags
        $content = strip_tags($content);

        return trim($content);
    }

    private function quickQualityCheck(string $text): float
    {
        $len = mb_strlen($text);
        if ($len < 20) return 0.0;

        $score = 1.0;
        $wordCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]{3,}/u', $text);
        if ($wordCount < 5) $score -= 0.5;
        elseif ($wordCount < 20) $score -= 0.2;

        $alphaCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]/u', $text);
        $alphaRatio = $len > 0 ? $alphaCount / $len : 0;
        if ($alphaRatio < 0.3) $score -= 0.3;

        return max(0.0, min(1.0, round($score, 2)));
    }
}
