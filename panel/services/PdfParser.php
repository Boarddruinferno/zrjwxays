<?php

namespace BotSecrets\Services;

/**
 * PdfParser — Production-grade PDF text extraction with cascading fallback.
 *
 * Strategy (in order):
 *   1. pdftotext (poppler-utils) — fast, reliable for text-based PDFs
 *   2. Quality check — if extracted text is too short or garbled, continue
 *   3. Tesseract OCR — for scanned/image PDFs (limited to first 5 pages)
 *   4. MatrixPdfParser — legacy custom stream parser as last resort
 *
 * Returns a ParseResult array with text, method used, and quality score.
 */
class PdfParser
{
    private const PDFTOTEXT_MIN_CHARS = 50;
    private const OCR_MAX_PAGES = 5;
    private const OCR_TIMEOUT_PER_PAGE = 10;

    /**
     * Parse a PDF file and extract text.
     *
     * @param string $filePath  Absolute path to the PDF file
     * @return array{text: string, method: string, quality: float, warnings: string[]}
     */
    public function parse(string $filePath): array
    {
        $warnings = [];

        // --- Strategy 1: pdftotext (poppler-utils) ---
        $text = $this->extractWithPdftotext($filePath);
        if ($text !== null) {
            $quality = $this->quickQualityCheck($text);
            if ($quality >= 0.5) {
                return [
                    'text'     => $text,
                    'method'   => 'pdftotext',
                    'quality'  => $quality,
                    'warnings' => [],
                ];
            }
            $warnings[] = "pdftotext extraction low quality (score=$quality), trying OCR";
        } else {
            $warnings[] = 'pdftotext unavailable or failed';
        }

        // --- Strategy 2: Tesseract OCR (limited to first 5 pages) ---
        $ocrText = $this->extractWithTesseract($filePath);
        if ($ocrText !== null && mb_strlen(trim($ocrText)) > self::PDFTOTEXT_MIN_CHARS) {
            $quality = $this->quickQualityCheck($ocrText);
            return [
                'text'     => $ocrText,
                'method'   => 'tesseract_ocr',
                'quality'  => $quality,
                'warnings' => $warnings,
            ];
        }
        if ($ocrText === null) {
            $warnings[] = 'Tesseract OCR unavailable or failed';
        } else {
            $warnings[] = 'Tesseract OCR produced insufficient text';
        }

        // --- Strategy 3: MatrixPdfParser (legacy custom parser) ---
        $matrixText = $this->extractWithMatrixParser($filePath);
        $quality = $this->quickQualityCheck($matrixText);
        if ($quality < 0.3) {
            $warnings[] = "MatrixPdfParser produced low quality output (score=$quality)";
        }

        return [
            'text'     => $matrixText,
            'method'   => 'matrix_parser',
            'quality'  => $quality,
            'warnings' => $warnings,
        ];
    }

    /**
     * Extract text using pdftotext (poppler-utils).
     * Returns null if the tool is not available or fails.
     */
    private function extractWithPdftotext(string $filePath): ?string
    {
        if (!function_exists('shell_exec')) {
            return null;
        }

        // Check if pdftotext is available
        $which = trim((string)@shell_exec('which pdftotext 2>/dev/null'));
        if (empty($which)) {
            return null;
        }

        $cmd = sprintf(
            'timeout 20s pdftotext -enc UTF-8 -layout %s - 2>/dev/null',
            escapeshellarg($filePath)
        );
        $output = @shell_exec($cmd);

        if ($output === null || $output === false) {
            return null;
        }

        // Strip pdftotext warnings (Syntax Warning, Invalid Font Weight, etc.)
        $output = $this->stripToolWarnings($output);

        $trimmed = trim($output);
        if (mb_strlen($trimmed) < self::PDFTOTEXT_MIN_CHARS) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Extract text using Tesseract OCR.
     *
     * Process: PDF → pdftoppm (page images) → tesseract (per-page OCR)
     * Limited to first 5 pages to prevent server timeouts per user requirement.
     */
    private function extractWithTesseract(string $filePath): ?string
    {
        if (!function_exists('shell_exec')) {
            return null;
        }

        // Check if both pdftoppm and tesseract are available
        $hasPdftoppm  = !empty(trim((string)@shell_exec('which pdftoppm 2>/dev/null')));
        $hasTesseract = !empty(trim((string)@shell_exec('which tesseract 2>/dev/null')));

        if (!$hasPdftoppm || !$hasTesseract) {
            return null;
        }

        $tmpDir = sys_get_temp_dir() . '/pdf_ocr_' . uniqid();
        @mkdir($tmpDir, 0755, true);

        try {
            // Convert first N pages to PNG images using pdftoppm
            $cmd = sprintf(
                'pdftoppm -png -r 300 -l %d %s %s/page 2>/dev/null',
                self::OCR_MAX_PAGES,
                escapeshellarg($filePath),
                escapeshellarg($tmpDir)
            );
            @shell_exec($cmd);

            // Find generated page images
            $images = glob($tmpDir . '/page-*.png');
            if (empty($images)) {
                return null;
            }
            sort($images);

            $allText = '';
            $timeout = self::OCR_TIMEOUT_PER_PAGE;

            foreach ($images as $img) {
                // Determine available language packs for OCR
                $lang = 'eng';
                $hasRus = !empty(trim((string)@shell_exec('tesseract --list-langs 2>&1 | grep -w rus')));
                if ($hasRus) {
                    $lang = 'rus+eng';
                }

                $ocrCmd = sprintf(
                    'timeout %ds tesseract %s stdout -l %s 2>/dev/null',
                    $timeout,
                    escapeshellarg($img),
                    $lang
                );
                $pageText = @shell_exec($ocrCmd);

                if ($pageText !== null && $pageText !== false) {
                    $allText .= trim($pageText) . "\n\n";
                }
            }

            return mb_strlen(trim($allText)) > 10 ? trim($allText) : null;

        } finally {
            // Cleanup temp files
            $files = glob($tmpDir . '/*');
            if ($files) {
                foreach ($files as $f) {
                    @unlink($f);
                }
            }
            @rmdir($tmpDir);
        }
    }

    /**
     * Extract text using the legacy MatrixPdfParser.
     * This is the existing custom stream parser from api.php, preserved as-is.
     */
    private function extractWithMatrixParser(string $filePath): string
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return '';
        }

        $globalCmaps = [];
        $textData = '';
        $allStreams = [];

        if (preg_match_all('/stream[\r\n\s]+(.*?)([\r\n\s]+endstream)/s', $content, $matches)) {
            foreach ($matches[1] as $raw) {
                $data = @gzuncompress($raw);
                if ($data === false) {
                    $data = @gzinflate($raw);
                }
                if ($data) {
                    $allStreams[] = $data;
                }
            }
        }
        $allStreams[] = $content;

        // Extract CMaps from all streams
        foreach ($allStreams as $streamData) {
            $this->extractCMaps($streamData, $globalCmaps);
        }

        // Extract text using CMaps
        foreach ($allStreams as $streamData) {
            if (strpos($streamData, 'beginbfchar') !== false) {
                continue;
            }
            if (strpos($streamData, 'Tj') !== false || strpos($streamData, 'TJ') !== false) {
                if (!$this->isBinary($streamData)) {
                    $textData .= ' ' . $this->extractTextWithMap($streamData, $globalCmaps);
                }
            }
        }

        return $this->matrixCleanup($textData);
    }

    // --- MatrixPdfParser helper methods (preserved from existing code) ---

    private function isBinary(string $data): bool
    {
        return substr_count(substr($data, 0, 200), "\x00") > 5;
    }

    private function extractCMaps(string $data, array &$cmaps): void
    {
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $data, $matches)) {
            foreach ($matches[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs)) {
                    foreach ($pairs[1] as $k => $cid) {
                        $key = strtoupper(str_pad($cid, 4, '0', STR_PAD_LEFT));
                        $cmaps[$key] = $this->hexToUtf8($pairs[2][$k]);
                    }
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $data, $matches)) {
            foreach ($matches[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $ranges)) {
                    foreach ($ranges[1] as $k => $start) {
                        $decStart = hexdec($start);
                        $decEnd   = hexdec($ranges[2][$k]);
                        $decU     = hexdec($ranges[3][$k]);
                        for ($i = 0; $i <= ($decEnd - $decStart); $i++) {
                            $key = strtoupper(str_pad(dechex($decStart + $i), 4, '0', STR_PAD_LEFT));
                            $val = str_pad(dechex($decU + $i), 4, '0', STR_PAD_LEFT);
                            $cmaps[$key] = $this->hexToUtf8($val);
                        }
                    }
                }
            }
        }
    }

    private function extractTextWithMap(string $data, array $cmaps): string
    {
        $extracted = '';
        if (preg_match_all('/<([0-9A-Fa-f\s]+)>\s*Tj/', $data, $matches)) {
            foreach ($matches[1] as $hexStr) {
                $clean = preg_replace('/\s+/', '', $hexStr);
                $chunks = str_split($clean, 4);
                foreach ($chunks as $chunk) {
                    $key = strtoupper(str_pad($chunk, 4, '0', STR_PAD_LEFT));
                    $extracted .= $cmaps[$key] ?? $this->hexToUtf8($chunk);
                }
                $extracted .= ' ';
            }
        }
        if (preg_match_all('/\((.*?)\)\s*Tj/', $data, $matches)) {
            foreach ($matches[1] as $str) {
                $extracted .= $this->parseString($str) . ' ';
            }
        }
        return $extracted;
    }

    private function parseString(string $str): string
    {
        $s = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $str);
        $tryWin = @mb_convert_encoding($s, 'UTF-8', 'Windows-1251');
        if (preg_match('/[а-яА-Я]{3,}/u', $tryWin)) {
            return $tryWin;
        }
        return $s;
    }

    private function hexToUtf8(string $hex): string
    {
        $bin = @hex2bin($hex);
        if ($bin === false) {
            return '';
        }
        return mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
    }

    private function matrixCleanup(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'auto');
        }
        $text = preg_replace('/[^a-zA-Zа-яА-ЯёЁ0-9\s\.\,\!\?\-\%\(\)\:\;\«\»\"]/u', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    /**
     * Strip tool-generated warning lines from pdftotext output.
     */
    private function stripToolWarnings(string $text): string
    {
        $lines = explode("\n", $text);
        $clean = [];
        foreach ($lines as $line) {
            $l = trim($line);
            if (stripos($l, 'Syntax Warning') !== false) continue;
            if (stripos($l, 'Syntax Error') !== false) continue;
            if (stripos($l, 'Command not found') !== false) continue;
            if (stripos($l, 'Invalid Font Weight') !== false) continue;
            if (empty($l)) continue;
            $clean[] = $line;
        }
        return implode("\n", $clean);
    }

    /**
     * Quick quality check: ratio of real words to total length.
     */
    private function quickQualityCheck(string $text): float
    {
        $len = mb_strlen($text);
        if ($len < 20) {
            return 0.0;
        }

        $wordCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]{3,}/u', $text);
        $alphaCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]/u', $text);
        $alphaRatio = $len > 0 ? $alphaCount / $len : 0;

        $score = 1.0;
        if ($wordCount < 5) $score -= 0.5;
        elseif ($wordCount < 20) $score -= 0.2;
        if ($alphaRatio < 0.3) $score -= 0.3;
        if ($len < 100) $score -= 0.2;

        return max(0.0, min(1.0, round($score, 2)));
    }
}
