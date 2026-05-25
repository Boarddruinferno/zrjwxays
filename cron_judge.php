<?php
/**
 * cron_judge.php — LLM-as-a-Judge: Валидация pending_memory
 *
 * Запускается по крону (например, каждые 5 минут):
 *   * /5 * * * * php /path/to/cron_judge.php >> /var/log/cron_judge.log 2>&1
 *
 * Алгоритм:
 * 1. Выбирает записи из pending_memory со статусом 'pending'.
 * 2. Для каждой записи берёт контекст из базы знаний пользователя.
 * 3. Отправляет вопрос + ответ + контекст в DeepSeek для оценки.
 * 4. Если LLM подтверждает точность — генерирует эмбеддинг и вставляет в Qdrant.
 * 5. Переводит одобренную запись в ai_memory (активные знания).
 * 6. Если LLM отклоняет — помечает как rejected с комментарием.
 */

require_once __DIR__ . '/panel/config.php';

use BotSecrets\Services\DocumentCleaner;

// Константы для batch-обработки
const BATCH_SIZE = 10;
const JUDGE_TEMPERATURE = 0.1;

echo "[" . date('Y-m-d H:i:s') . "] cron_judge started\n";

// --- Выбираем pending записи ---
$stmt = $pdo->prepare(
    "SELECT id, user_id, category, question, answer
     FROM pending_memory
     WHERE status = 'pending'
     ORDER BY created_at ASC
     LIMIT ?"
);
$stmt->execute([BATCH_SIZE]);
$pendingItems = $stmt->fetchAll();

if (empty($pendingItems)) {
    echo "No pending items. Exiting.\n";
    exit(0);
}

echo "Found " . count($pendingItems) . " pending items to judge.\n";

// Убедимся, что коллекция Qdrant существует
ensureQdrantCollection();

foreach ($pendingItems as $item) {
    $itemId   = $item['id'];
    $userId   = $item['user_id'];
    $category = $item['category'];
    $question = $item['question'];
    $answer   = $item['answer'];

    echo "  Processing pending_memory #$itemId (user=$userId, cat=$category)...\n";

    // --- 1. Получаем контекст из базы знаний пользователя ---
    $stmtCtx = $pdo->prepare(
        "SELECT content FROM ai_knowledge_base
         WHERE user_id = ? AND category = ?
         AND MATCH(content) AGAINST (? IN NATURAL LANGUAGE MODE)
         LIMIT 5"
    );
    $stmtCtx->execute([$userId, $category, $question]);
    $contextRows = $stmtCtx->fetchAll();
    $knowledgeContext = '';
    foreach ($contextRows as $row) {
        $knowledgeContext .= trim($row['content']) . "\n\n";
    }

    if (empty($knowledgeContext)) {
        $knowledgeContext = '(База знаний пуста для данной категории)';
    }

    // --- 2. Формируем промпт для LLM-судьи ---
    $judgePrompt = <<<PROMPT
Ты — строгий судья качества ответов ИИ-ассистента. Твоя задача — оценить, насколько ответ ассистента ТОЧЕН и СООТВЕТСТВУЕТ базе знаний.

=== БАЗА ЗНАНИЙ (ДОСТОВЕРНЫЕ ФАКТЫ) ===
$knowledgeContext

=== ОЦЕНИВАЕМЫЙ ДИАЛОГ ===
Вопрос пользователя: $question
Ответ ассистента: $answer

=== ИНСТРУКЦИИ ===
1. Сравни ответ ассистента с фактами из базы знаний.
2. Если ответ ТОЧНО соответствует фактам из базы — ответь JSON: {"verdict": "approved", "comment": "краткое пояснение"}
3. Если ответ содержит ВЫДУМКИ, НЕТОЧНОСТИ или ПРОТИВОРЕЧИТ базе — ответь JSON: {"verdict": "rejected", "comment": "что именно неверно"}
4. Если ответ частично верный, но содержит додуманную информацию — REJECTED.
5. Отвечай ТОЛЬКО валидным JSON, без markdown.
PROMPT;

    // --- 3. Отправляем в DeepSeek ---
    $ch = curl_init('https://api.deepseek.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . DEEPSEEK_KEY,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model'       => 'deepseek-chat',
            'messages'    => [
                ['role' => 'system', 'content' => 'Ты — строгий судья качества ответов. Отвечай только JSON.'],
                ['role' => 'user',   'content' => $judgePrompt],
            ],
            'temperature' => JUDGE_TEMPERATURE,
            'max_tokens'  => 200,
        ]),
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        echo "    ERROR: DeepSeek API failed (HTTP $httpCode). Skipping.\n";
        continue;
    }

    $apiResult = json_decode($response, true);
    $judgeText = $apiResult['choices'][0]['message']['content'] ?? '';

    // Парсим JSON из ответа LLM
    $judgeText = trim($judgeText);
    // Убираем markdown-обёртку если есть
    $judgeText = preg_replace('/^```json\s*/i', '', $judgeText);
    $judgeText = preg_replace('/\s*```$/i', '', $judgeText);

    $judgeData = json_decode($judgeText, true);

    if (!$judgeData || !isset($judgeData['verdict'])) {
        echo "    WARNING: Could not parse judge response: $judgeText\n";
        // Помечаем как rejected с пометкой ошибки парсинга
        $pdo->prepare(
            "UPDATE pending_memory SET status = 'rejected', judge_comment = ? WHERE id = ?"
        )->execute(["Parse error: $judgeText", $itemId]);
        continue;
    }

    $verdict = strtolower($judgeData['verdict']);
    $comment = $judgeData['comment'] ?? '';

    if ($verdict === 'approved') {
        echo "    APPROVED: $comment\n";

        // Clean text before embedding
        $cleaner = new DocumentCleaner();
        $textForEmbedding = $cleaner->clean("Q: $question\nA: $answer", 'txt');

        try {
            $pdo->beginTransaction();

            // Переносим в активную память
            $stmtInsert = $pdo->prepare(
                "INSERT INTO ai_memory (user_id, category, question, answer)
                 VALUES (?, ?, ?, ?)"
            );
            $stmtInsert->execute([$userId, $category, $question, $answer]);

            // Обновляем статус с cleaned_text и reviewed_by
            $pdo->prepare(
                "UPDATE pending_memory SET status = 'approved', judge_comment = ?,
                 cleaned_text = ?, reviewed_by = 'cron_judge', reviewed_at = NOW()
                 WHERE id = ?"
            )->execute([$comment, $textForEmbedding, $itemId]);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            echo "    DB ERROR: " . $e->getMessage() . "\n";
            continue;
        }

        // Генерируем эмбеддинг и вставляем в Qdrant
        $vector = getEmbedding($textForEmbedding);

        if ($vector !== null) {
            $pointId = 'mem_' . $itemId;
            $success = upsertQdrantPoint($pointId, $vector, [
                'user_id'  => $userId,
                'category' => $category,
                'text'     => $textForEmbedding,
                'type'     => 'approved_memory',
                'pm_id'    => $itemId,
            ]);

            if ($success) {
                $pdo->prepare(
                    "INSERT INTO qdrant_sync_log (pending_memory_id, qdrant_point_id, user_id, category)
                     VALUES (?, ?, ?, ?)"
                )->execute([$itemId, $pointId, $userId, $category]);
                echo "    Qdrant point $pointId inserted.\n";
            } else {
                echo "    WARNING: Failed to insert Qdrant point.\n";
            }
        } else {
            echo "    WARNING: Embedding generation failed.\n";
        }

    } else {
        echo "    REJECTED: $comment\n";
        $pdo->prepare(
            "UPDATE pending_memory SET status = 'rejected', judge_comment = ?,
             reviewed_by = 'cron_judge', reviewed_at = NOW()
             WHERE id = ?"
        )->execute([$comment, $itemId]);
    }
}

echo "[" . date('Y-m-d H:i:s') . "] cron_judge finished. Processed " . count($pendingItems) . " items.\n";
