<?php

namespace BotSecrets\Services;

/**
 * DocumentCleaner — Centralized text cleaning pipeline.
 *
 * Every document (PDF, DOCX, TXT, manual input) must pass through this
 * cleaner BEFORE chunking and embedding.  The goal is to eliminate all
 * noise that would pollute vector embeddings in Qdrant.
 *
 * Pipeline order:
 *   1. UTF-8 normalization
 *   2. XML / HTML tag removal
 *   3. OOXML (Office XML) artifact removal
 *   4. PDF stream artifact removal
 *   5. Control character removal
 *   6. Encoding artifact cleanup
 *   7. Table formatting normalization
 *   8. Whitespace / line-break normalization
 *   9. Duplicate line removal
 *  10. Quality gate (minimum text threshold)
 */
class DocumentCleaner
{
    /**
     * Main entry point.  Runs the full cleaning pipeline on raw text.
     *
     * @param string $rawText    The raw extracted text (may contain XML, garbage, etc.)
     * @param string $sourceType One of: 'pdf', 'docx', 'txt', 'manual'
     * @return string  Cleaned text ready for chunking / embedding
     */
    public function clean(string $rawText, string $sourceType = 'txt'): string
    {
        // Step 1: Ensure valid UTF-8 encoding
        $text = $this->normalizeUtf8($rawText);

        // Step 2: Strip full HTML / XML tags (generic)
        $text = $this->stripHtmlXmlTags($text);

        // Step 3: Remove Office Open XML (OOXML) artifacts left over from DOCX parsing
        $text = $this->stripOoxmlArtifacts($text);

        // Step 4: Remove PDF-specific stream artifacts
        if ($sourceType === 'pdf') {
            $text = $this->stripPdfArtifacts($text);
        }

        // Step 5: Remove control characters (NUL, BEL, BS, etc.)
        $text = $this->stripControlCharacters($text);

        // Step 6: Fix common encoding artifacts (mojibake, BOM, etc.)
        $text = $this->fixEncodingArtifacts($text);

        // Step 7: Normalize table-like structures into readable text
        $text = $this->normalizeTableFormatting($text);

        // Step 8: Normalize whitespace and line breaks
        $text = $this->normalizeWhitespace($text);

        // Step 9: Remove consecutive duplicate lines
        $text = $this->removeDuplicateLines($text);

        return trim($text);
    }

    // =====================================================================
    // Step 1: UTF-8 Normalization
    // =====================================================================

    /**
     * Ensure text is valid UTF-8.
     * Documents parsed by pdftotext or ZipArchive may contain Windows-1251
     * or Latin-1 byte sequences.  We detect and convert them to UTF-8.
     */
    private function normalizeUtf8(string $text): string
    {
        // Already valid UTF-8 — nothing to do
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        // Try automatic detection (covers Windows-1251, ISO-8859-1, etc.)
        $detected = mb_detect_encoding($text, ['UTF-8', 'Windows-1251', 'ISO-8859-1', 'KOI8-R'], true);
        if ($detected && $detected !== 'UTF-8') {
            return mb_convert_encoding($text, 'UTF-8', $detected);
        }

        // Last resort: force convert from auto-detected encoding
        return mb_convert_encoding($text, 'UTF-8', 'auto');
    }

    // =====================================================================
    // Step 2: HTML / XML Tag Removal
    // =====================================================================

    /**
     * Strip all HTML and XML tags from the text.
     *
     * This catches generic tags like <div>, <span>, <p>, <br>, etc.
     * that can appear in HTML-exported documents or web-pasted content.
     * We also decode HTML entities (&amp; → &, &lt; → <, etc.).
     */
    private function stripHtmlXmlTags(string $text): string
    {
        // First decode HTML entities so that &lt;tag&gt; becomes <tag>
        // and then gets stripped in the next step
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Remove all XML/HTML tags including self-closing ones like <br/>
        // This catches: <div class="x">, </span>, <img src="..." />, etc.
        $text = preg_replace('/<[^>]+>/', ' ', $text);

        return $text;
    }

    // =====================================================================
    // Step 3: Office Open XML (OOXML) Artifact Removal
    // =====================================================================

    /**
     * Remove OOXML artifacts that leak through when DOCX is parsed via
     * raw XML extraction (ZipArchive + regex) instead of a proper library.
     *
     * These artifacts are the #1 source of embedding pollution from DOCX files.
     * The production database already contains records with these tags embedded
     * as "content" in Qdrant.
     *
     * Each pattern below targets a specific family of OOXML namespace tags.
     */
    private function stripOoxmlArtifacts(string $text): string
    {
        // --- Word Processing ML (w: namespace) ---
        // <w:tblPr> — Table properties: width, cell margins, borders, alignment
        //   Example: <w:tblPr><w:tblW w:w="0" w:type="auto"/></w:tblPr>
        // <w:tblGrid> — Table column grid definitions
        //   Example: <w:tblGrid><w:gridCol w:w="664"/></w:tblGrid>
        // <w:trPr> — Table row properties: headers, row height
        // <w:tcPr> — Table cell properties: width, borders, margins, vertical align
        //   Example: <w:tcPr><w:tcW w:w="0" w:type="auto"/><w:tcBorders>...
        // <w:pPr> — Paragraph properties: spacing, indentation, alignment
        //   Example: <w:pPr><w:spacing w:after="0" w:line="375" w:lineRule="atLeast"/>
        // <w:rPr> — Run properties: font name, size, bold, italic, color
        //   Example: <w:rPr><w:rFonts w:ascii="Segoe UI" w:hAnsi="Segoe UI"/>
        // <w:sectPr> — Section properties: page size, margins, columns
        // <w:t> — Actual text content tags (we extract the text inside, then strip the tag)
        //   Example: <w:t xml:space="preserve">Hello</w:t>
        // <w:br/> — Line/page breaks
        // <w:tab/> — Tab characters
        $text = preg_replace('/<w:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/w:[a-zA-Z]+>/', ' ', $text);

        // --- Word 2010+ extensions (w14:, w15: namespaces) ---
        // <w14:paraId>, <w14:textId> — Paragraph/text tracking IDs
        //   These are revision tracking metadata, not visible content.
        //   Example: w14:paraId="5766F678" w14:textId="77777777"
        $text = preg_replace('/\bw14:[a-zA-Z]+="[^"]*"/', '', $text);
        $text = preg_replace('/\bw15:[a-zA-Z]+="[^"]*"/', '', $text);

        // --- DrawingML (a: namespace) ---
        // <a:t> — Text inside shapes, charts, SmartArt
        // <a:p> — DrawingML paragraphs
        // <a:rPr> — DrawingML run properties
        $text = preg_replace('/<a:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/a:[a-zA-Z]+>/', ' ', $text);

        // --- Relationship and content-type tags (r: namespace) ---
        // <r:id> — Relationship references to images, hyperlinks, etc.
        $text = preg_replace('/<r:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/r:[a-zA-Z]+>/', ' ', $text);

        // --- Math ML in Word (m: namespace) ---
        // <m:oMath>, <m:r>, <m:t> — Mathematical formulas
        $text = preg_replace('/<m:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/m:[a-zA-Z]+>/', ' ', $text);

        // --- VML (v: namespace) used in legacy shapes ---
        // <v:shape>, <v:textbox>, <v:rect>
        $text = preg_replace('/<v:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/v:[a-zA-Z]+>/', ' ', $text);

        // --- Office namespace (o: namespace) ---
        // <o:p>, <o:OLEObject> — Office-specific objects
        $text = preg_replace('/<o:[a-zA-Z]+[^>]*\/?>/', ' ', $text);
        $text = preg_replace('/<\/o:[a-zA-Z]+>/', ' ', $text);

        // --- Standalone namespace prefixed attributes that survived tag removal ---
        // Pattern: mc:Ignorable="w14 w15 wp14" or xmlns:w="http://..."
        // These appear when strip_tags misses attributes or self-closing structures
        $text = preg_replace('/\b[a-z]\d{0,2}:[a-zA-Z]+="[^"]*"/', '', $text);

        // --- XML declarations and processing instructions ---
        // <?xml version="1.0" encoding="UTF-8"?>
        $text = preg_replace('/<\?xml[^>]*\?>/', '', $text);

        return $text;
    }

    // =====================================================================
    // Step 4: PDF Stream Artifact Removal
    // =====================================================================

    /**
     * Remove artifacts specific to raw PDF stream extraction.
     *
     * When the MatrixPdfParser decompresses FlateDecode streams and attempts
     * CMap-based text extraction, it can produce garbled output containing:
     * - Binary hex residue (sequences of random hex-like characters)
     * - PDF operator commands (Tj, TJ, Tf, Tm, BT, ET)
     * - Font reference codes (F1, /BaseFont)
     * - CMap tokens (beginbfchar, endbfchar, beginbfrange, endbfrange)
     */
    private function stripPdfArtifacts(string $text): string
    {
        // Remove PDF text operators that leak into extracted text
        // Tj = show string, TJ = show array of strings, Tf = set font
        // Tm = text matrix, BT = begin text, ET = end text
        $text = preg_replace('/\b(Tj|TJ|Tf|Tm|BT|ET|Td|TD|T\*)\b/', ' ', $text);

        // Remove CMap block markers that sometimes survive extraction
        // These define character code → Unicode mappings inside PDF fonts
        $text = preg_replace('/\b(beginbfchar|endbfchar|beginbfrange|endbfrange|begincmap|endcmap)\b/', ' ', $text);

        // Remove hex-encoded sequences: <0041> style PDF string literals
        $text = preg_replace('/<[0-9A-Fa-f]{4,}>/', ' ', $text);

        // Remove isolated single/double character fragments that result
        // from failed CMap decoding (e.g., "ЭwDc! хй Сh iЕШ W g ё")
        // We target sequences of many single-character "words" separated by spaces
        // Only flag if >60% of "words" in a line are 1-2 characters (garbled indicator)
        $lines = explode("\n", $text);
        $cleanedLines = [];
        foreach ($lines as $line) {
            $words = preg_split('/\s+/', trim($line));
            if (count($words) > 5) {
                $shortWords = 0;
                foreach ($words as $w) {
                    if (mb_strlen($w) <= 2) {
                        $shortWords++;
                    }
                }
                $ratio = $shortWords / count($words);
                // If >60% of words are 1-2 chars, this line is likely garbled
                if ($ratio > 0.6) {
                    continue;
                }
            }
            $cleanedLines[] = $line;
        }
        $text = implode("\n", $cleanedLines);

        return $text;
    }

    // =====================================================================
    // Step 5: Control Character Removal
    // =====================================================================

    /**
     * Remove non-printable control characters that can break JSON encoding,
     * database storage, and embedding API calls.
     *
     * Targeted characters:
     * - 0x00 (NUL) — null byte, breaks C strings and JSON
     * - 0x01-0x08 (SOH through BS) — legacy terminal control
     * - 0x0B (VT) — vertical tab, rarely intentional
     * - 0x0C (FF) — form feed, PDF page separator artifact
     * - 0x0E-0x1F — shift in/out, data link escape, device controls, etc.
     * - 0x7F (DEL) — delete control character
     *
     * We preserve: 0x09 (HT/tab), 0x0A (LF/newline), 0x0D (CR/carriage return)
     * because these are meaningful whitespace characters.
     */
    private function stripControlCharacters(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text);
    }

    // =====================================================================
    // Step 6: Encoding Artifact Cleanup
    // =====================================================================

    /**
     * Fix common encoding artifacts (mojibake) that survive UTF-8 conversion.
     *
     * These appear when text was double-encoded or when Windows-1251 Cyrillic
     * was misinterpreted as Latin-1 and then converted to UTF-8.
     *
     * Also removes:
     * - BOM (Byte Order Mark): U+FEFF — invisible zero-width char added by
     *   some Windows editors (Notepad) at the start of UTF-8 files
     * - Zero-width spaces: U+200B — inserted by some word processors
     * - Zero-width non-joiner/joiner: U+200C, U+200D
     * - Word joiner: U+2060
     * - Soft hyphen: U+00AD — invisible hyphenation hint
     */
    private function fixEncodingArtifacts(string $text): string
    {
        // Remove BOM (Byte Order Mark)
        $text = str_replace("\xEF\xBB\xBF", '', $text);

        // Remove zero-width characters (invisible, pollute embeddings)
        $text = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}]/u', '', $text);

        // Remove soft hyphens (invisible hyphenation hints)
        $text = str_replace("\xC2\xAD", '', $text);

        // Fix common UTF-8 mojibake patterns for Cyrillic text
        // These patterns appear when CP1251 text is double-encoded
        // Example: "Ð¡Ð¸ÑÑÐ¾Ð²Ð°" (should be "Системы")
        // We detect these by looking for the specific byte patterns
        if (preg_match('/\xC3[\x80-\xBF]{2,}/', $text)) {
            $attempt = @mb_convert_encoding($text, 'UTF-8', 'UTF-8');
            if ($attempt !== false) {
                $text = $attempt;
            }
        }

        return $text;
    }

    // =====================================================================
    // Step 7: Table Formatting Normalization
    // =====================================================================

    /**
     * Normalize table-like structures into readable pipe-delimited rows.
     *
     * After XML tags are stripped from DOCX tables, what remains is often
     * a jumble of cell values with inconsistent spacing.  This method
     * detects tab-separated or multi-space-separated sequences and
     * converts them to clean pipe-delimited rows for better semantic
     * understanding by the embedding model.
     *
     * Example transformation:
     *   "Column1    Column2    Column3"  →  "Column1 | Column2 | Column3"
     */
    private function normalizeTableFormatting(string $text): string
    {
        $lines = explode("\n", $text);
        $result = [];

        foreach ($lines as $line) {
            // Detect tab-separated values (TSV pattern from DOCX tables)
            if (substr_count($line, "\t") >= 2) {
                $cells = preg_split('/\t+/', $line);
                $cells = array_map('trim', $cells);
                $cells = array_filter($cells, fn($c) => $c !== '');
                if (count($cells) >= 2) {
                    $result[] = implode(' | ', $cells);
                    continue;
                }
            }

            // Detect multi-space-separated columns (3+ spaces between values)
            if (preg_match('/\S\s{3,}\S/', $line)) {
                $cells = preg_split('/\s{3,}/', $line);
                $cells = array_map('trim', $cells);
                $cells = array_filter($cells, fn($c) => $c !== '');
                if (count($cells) >= 3) {
                    $result[] = implode(' | ', $cells);
                    continue;
                }
            }

            $result[] = $line;
        }

        return implode("\n", $result);
    }

    // =====================================================================
    // Step 8: Whitespace / Line-Break Normalization
    // =====================================================================

    /**
     * Normalize all forms of whitespace to produce clean, consistent text.
     *
     * Fixes:
     * - Multiple consecutive spaces → single space
     * - Multiple consecutive blank lines → single blank line
     * - Mixed line endings (CRLF, CR) → LF only
     * - Leading/trailing whitespace per line
     * - Tab characters → single space (after table normalization is done)
     */
    private function normalizeWhitespace(string $text): string
    {
        // Normalize line endings: CRLF → LF, CR → LF
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Replace tabs with spaces (table normalization already handled tab-separated data)
        $text = str_replace("\t", ' ', $text);

        // Collapse multiple spaces into one
        $text = preg_replace('/ {2,}/', ' ', $text);

        // Trim each line
        $lines = explode("\n", $text);
        $lines = array_map('trim', $lines);
        $text = implode("\n", $lines);

        // Collapse 3+ consecutive newlines into 2 (preserving paragraph breaks)
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return $text;
    }

    // =====================================================================
    // Step 9: Duplicate Line Removal
    // =====================================================================

    /**
     * Remove consecutive duplicate lines.
     *
     * PDF extraction and DOCX parsing sometimes produce repeated content
     * when headers/footers are extracted per-page, or when table rows
     * get duplicated during stream decompression.
     *
     * We only remove CONSECUTIVE duplicates to preserve intentionally
     * repeated content that may appear in different parts of a document.
     */
    private function removeDuplicateLines(string $text): string
    {
        $lines = explode("\n", $text);
        $result = [];
        $prevLine = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            // Skip empty lines that follow another empty line
            // (already handled by whitespace normalization, but safe to double-check)
            if ($trimmed === $prevLine && $trimmed !== '') {
                continue;
            }
            $result[] = $line;
            $prevLine = $trimmed;
        }

        return implode("\n", $result);
    }

    // =====================================================================
    // Quality Assessment
    // =====================================================================

    /**
     * Estimate the quality of extracted text on a 0.00–1.00 scale.
     *
     * Checks for indicators of successful extraction:
     * - Sufficient length
     * - Presence of real words (not garbled characters)
     * - Low ratio of non-printable/garbage characters
     * - Sentence-like structures (periods, question marks)
     *
     * @param string $text   Cleaned text to assess
     * @return float  Quality score between 0.00 and 1.00
     */
    public function assessQuality(string $text): float
    {
        $len = mb_strlen($text);

        // Very short text is likely a failed extraction
        if ($len < 20) {
            return 0.0;
        }

        $score = 1.0;

        // Penalize if text is suspiciously short for a document
        if ($len < 100) {
            $score -= 0.3;
        } elseif ($len < 300) {
            $score -= 0.1;
        }

        // Check for presence of real words (3+ letter sequences)
        // Covers both Latin and Cyrillic alphabets
        $wordCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]{3,}/u', $text);
        if ($wordCount < 5) {
            $score -= 0.4;
        } elseif ($wordCount < 20) {
            $score -= 0.2;
        }

        // Check ratio of alphabetic characters to total
        $alphaCount = preg_match_all('/[a-zA-Zа-яА-ЯёЁ]/u', $text);
        $alphaRatio = $len > 0 ? $alphaCount / $len : 0;
        if ($alphaRatio < 0.3) {
            // Less than 30% letters — likely garbled or numeric junk
            $score -= 0.3;
        }

        // Check for sentence structure (periods, exclamation, question marks)
        $sentenceEnders = preg_match_all('/[.!?。]/u', $text);
        if ($sentenceEnders === 0 && $len > 200) {
            // Long text without sentence endings is suspicious
            $score -= 0.1;
        }

        return max(0.0, min(1.0, round($score, 2)));
    }
}
