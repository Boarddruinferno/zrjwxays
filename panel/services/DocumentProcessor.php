<?php

namespace BotSecrets\Services;

/**
 * DocumentProcessor — Orchestrator for the full document ingestion pipeline.
 *
 * Flow: Parse → Clean → Chunk → Store in MySQL → Embed → Store in Qdrant → Log
 *
 * This class ties together all service classes and writes to
 * the document_processing_log for auditing which method succeeded.
 */
class DocumentProcessor
{
    private \PDO $pdo;
    private DocumentCleaner $cleaner;
    private PdfParser $pdfParser;
    private DocxParser $docxParser;
    private TextChunker $chunker;

    public function __construct(\PDO $pdo)
    {
        $this->pdo        = $pdo;
        $this->cleaner    = new DocumentCleaner();
        $this->pdfParser  = new PdfParser();
        $this->docxParser = new DocxParser();
        $this->chunker    = new TextChunker(500, 1000);
    }

    /**
     * Process a single uploaded file through the full pipeline.
     *
     * @param string $filePath   Path to the uploaded temp file
     * @param string $fileName   Original file name (for source tracking)
     * @param string $ext        File extension (pdf, docx, txt)
     * @param int    $userId     Owner user ID
     * @param string $category   Knowledge base category
     * @return array{
     *   status: string,
     *   chunks: int,
     *   vectors: int,
     *   method: string,
     *   quality: float,
     *   warnings: string[],
     *   message: string
     * }
     */
    public function processFile(
        string $filePath,
        string $fileName,
        string $ext,
        int    $userId,
        string $category
    ): array {
        $warnings = [];
        $fileSize = @filesize($filePath) ?: 0;

        // --- Step 1: Parse ---
        $parseResult = $this->parseByExtension($filePath, $ext);
        $rawText     = $parseResult['text'];
        $method      = $parseResult['method'];
        $quality     = $parseResult['quality'];
        $warnings    = array_merge($warnings, $parseResult['warnings']);

        $rawTextLength = mb_strlen($rawText);

        if ($rawTextLength < 10) {
            $this->logProcessing($userId, $category, $fileName, $ext, $fileSize,
                $method, $rawTextLength, 0, 0, 0, $quality,
                implode('; ', $warnings), 'failed');

            return [
                'status'   => 'error',
                'chunks'   => 0,
                'vectors'  => 0,
                'method'   => $method,
                'quality'  => $quality,
                'warnings' => $warnings,
                'message'  => "Текст не найден (извлечено $rawTextLength символов).",
            ];
        }

        // --- Step 2: Clean ---
        $cleanedText = $this->cleaner->clean($rawText, $ext);
        $cleanedTextLength = mb_strlen($cleanedText);
        $quality = $this->cleaner->assessQuality($cleanedText);

        if ($cleanedTextLength < 10) {
            $this->logProcessing($userId, $category, $fileName, $ext, $fileSize,
                $method, $rawTextLength, $cleanedTextLength, 0, 0, $quality,
                implode('; ', $warnings), 'failed');

            return [
                'status'   => 'error',
                'chunks'   => 0,
                'vectors'  => 0,
                'method'   => $method,
                'quality'  => $quality,
                'warnings' => $warnings,
                'message'  => "Текст пуст после очистки ($cleanedTextLength символов).",
            ];
        }

        // --- Step 3: Chunk ---
        $chunks = $this->chunker->chunk($cleanedText);
        $chunkCount = count($chunks);

        // --- Step 4: Delete old chunks for this file ---
        $this->pdo->prepare(
            "DELETE FROM ai_knowledge_base WHERE category = ? AND source = ? AND user_id = ?"
        )->execute([$category, $fileName, $userId]);

        // --- Step 5: Store chunks + embed ---
        $stmtInsert = $this->pdo->prepare(
            "INSERT INTO ai_knowledge_base (user_id, category, content, source) VALUES (?, ?, ?, ?)"
        );

        $vectorCount = 0;

        foreach ($chunks as $chunk) {
            $stmtInsert->execute([$userId, $category, $chunk, $fileName]);
            $kbId = $this->pdo->lastInsertId();

            // Generate embedding and store in Qdrant (uses global functions from config.php)
            if (function_exists('getEmbedding') && function_exists('upsertQdrantPoint')) {
                $vector = getEmbedding($chunk);
                if ($vector !== null) {
                    $pointId = 'kb_' . $kbId;
                    $ok = upsertQdrantPoint($pointId, $vector, [
                        'user_id'  => $userId,
                        'category' => $category,
                        'text'     => $chunk,
                        'source'   => $fileName,
                        'type'     => 'knowledge_base',
                        'kb_id'    => (int)$kbId,
                    ]);
                    if ($ok) {
                        $vectorCount++;
                        $this->pdo->prepare(
                            "INSERT INTO qdrant_sync_log (knowledge_base_id, qdrant_point_id, user_id, category) VALUES (?, ?, ?, ?)"
                        )->execute([$kbId, $pointId, $userId, $category]);
                    }
                }
            }
        }

        // --- Step 6: Log processing result ---
        $status = ($chunkCount > 0) ? 'success' : 'failed';
        if ($chunkCount > 0 && $quality < 0.5) {
            $status = 'partial';
        }

        $this->logProcessing($userId, $category, $fileName, $ext, $fileSize,
            $method, $rawTextLength, $cleanedTextLength, $chunkCount, $vectorCount,
            $quality, implode('; ', $warnings), $status);

        // Build result message
        $msg = "Загружено $chunkCount фрагментов.";
        if ($vectorCount > 0) {
            $msg .= " Векторов в Qdrant: $vectorCount.";
        }
        if ($chunkCount > 0 && $vectorCount === 0) {
            $msg .= " Эмбеддинги не сгенерированы (проверьте API ключ).";
        }

        return [
            'status'   => $status === 'failed' ? 'error' : 'success',
            'chunks'   => $chunkCount,
            'vectors'  => $vectorCount,
            'method'   => $method,
            'quality'  => $quality,
            'warnings' => $warnings,
            'message'  => $msg,
        ];
    }

    /**
     * Process raw manual text input through clean → chunk → store → embed.
     */
    public function processManualText(string $rawText, int $userId, string $category): array
    {
        $cleanedText = $this->cleaner->clean($rawText, 'manual');
        $chunks = $this->chunker->chunk($cleanedText);
        $source = 'manual_' . date('Y-m-d_H:i');
        $chunkCount = 0;
        $vectorCount = 0;

        $stmtInsert = $this->pdo->prepare(
            "INSERT INTO ai_knowledge_base (user_id, category, content, source) VALUES (?, ?, ?, ?)"
        );

        foreach ($chunks as $chunk) {
            $stmtInsert->execute([$userId, $category, $chunk, $source]);
            $kbId = $this->pdo->lastInsertId();
            $chunkCount++;

            if (function_exists('getEmbedding') && function_exists('upsertQdrantPoint')) {
                $vector = getEmbedding($chunk);
                if ($vector !== null) {
                    $pointId = 'kb_' . $kbId;
                    $ok = upsertQdrantPoint($pointId, $vector, [
                        'user_id'  => $userId,
                        'category' => $category,
                        'text'     => $chunk,
                        'source'   => $source,
                        'type'     => 'knowledge_base',
                        'kb_id'    => (int)$kbId,
                    ]);
                    if ($ok) {
                        $vectorCount++;
                    }
                }
            }
        }

        return [
            'status'  => $chunkCount > 0 ? 'success' : 'error',
            'chunks'  => $chunkCount,
            'vectors' => $vectorCount,
            'message' => "Загружено $chunkCount фрагментов. Векторов: $vectorCount.",
        ];
    }

    /**
     * Route to the correct parser based on file extension.
     */
    private function parseByExtension(string $filePath, string $ext): array
    {
        return match ($ext) {
            'pdf'  => $this->pdfParser->parse($filePath),
            'docx' => $this->docxParser->parse($filePath),
            'txt'  => [
                'text'     => (string)@file_get_contents($filePath),
                'method'   => 'raw_text',
                'quality'  => 1.0,
                'warnings' => [],
            ],
            default => [
                'text'     => '',
                'method'   => 'unsupported',
                'quality'  => 0.0,
                'warnings' => ["Unsupported file extension: .$ext"],
            ],
        };
    }

    /**
     * Write a record to the document_processing_log table.
     */
    private function logProcessing(
        int    $userId,
        string $category,
        string $filename,
        string $fileType,
        int    $fileSize,
        string $parseMethod,
        int    $rawTextLength,
        int    $cleanedTextLength,
        int    $chunksCreated,
        int    $vectorsCreated,
        float  $qualityScore,
        string $warnings,
        string $status
    ): void {
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO document_processing_log
                 (user_id, category, filename, file_type, file_size, parse_method,
                  raw_text_length, cleaned_text_length, chunks_created, vectors_created,
                  quality_score, warnings, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $userId, $category, $filename, $fileType, $fileSize, $parseMethod,
                $rawTextLength, $cleanedTextLength, $chunksCreated, $vectorsCreated,
                round($qualityScore, 2), $warnings ?: null, $status,
            ]);
        } catch (\PDOException $e) {
            error_log('[DocumentProcessor] Failed to log processing: ' . $e->getMessage());
        }
    }
}
