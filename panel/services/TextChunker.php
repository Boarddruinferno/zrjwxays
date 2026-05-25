<?php

namespace BotSecrets\Services;

/**
 * TextChunker — Sentence-aware text chunking for embedding.
 *
 * Preserves the existing chunking strategy (500–1000 character chunks)
 * from the original chunkText() function in api.php, with minor improvements.
 */
class TextChunker
{
    private int $minSize;
    private int $maxSize;

    public function __construct(int $minSize = 500, int $maxSize = 1000)
    {
        $this->minSize = $minSize;
        $this->maxSize = $maxSize;
    }

    /**
     * Split text into semantic chunks suitable for embedding.
     *
     * @param string $text  Cleaned text to chunk
     * @return string[]  Array of text chunks
     */
    public function chunk(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        // Split on sentence boundaries (period, exclamation, question mark, Chinese period)
        $sentences = preg_split('/(?<=[.!?。])\s+/u', $text);
        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $candidate = $current !== '' ? $current . ' ' . $sentence : $sentence;

            if (mb_strlen($candidate) > $this->maxSize && mb_strlen($current) >= $this->minSize) {
                $chunks[] = trim($current);
                $current = $sentence;
            } else {
                $current = $candidate;
            }
        }

        if (mb_strlen($current) > 0) {
            $chunks[] = trim($current);
        }

        // If text had no sentence boundaries, we get a single chunk.
        // If that single chunk is too large, split by maxSize with overlap.
        if (count($chunks) === 1 && mb_strlen($chunks[0]) > $this->maxSize * 2) {
            $chunks = $this->hardSplit($chunks[0]);
        }

        // Edge case: empty text that didn't match sentence split
        if (empty($chunks) && mb_strlen($text) > 0) {
            $chunks[] = $text;
        }

        return $chunks;
    }

    /**
     * Hard-split text into maxSize chunks when no sentence boundaries exist.
     * Tries to split at word boundaries.
     */
    private function hardSplit(string $text): array
    {
        $chunks = [];
        $len = mb_strlen($text);
        $pos = 0;

        while ($pos < $len) {
            $chunk = mb_substr($text, $pos, $this->maxSize);
            $chunkLen = mb_strlen($chunk);

            // If not at end, try to break at last space
            if ($pos + $chunkLen < $len) {
                $lastSpace = mb_strrpos($chunk, ' ');
                if ($lastSpace !== false && $lastSpace > $this->minSize / 2) {
                    $chunk = mb_substr($chunk, 0, $lastSpace);
                    $chunkLen = mb_strlen($chunk);
                }
            }

            $chunks[] = trim($chunk);
            $pos += $chunkLen;
        }

        return $chunks;
    }
}
