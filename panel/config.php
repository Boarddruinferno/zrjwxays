<?php
/**
 * config.php — ЯДРО СИСТЕМЫ (SaaS Multi-Tenant)
 * PDO/MySQL, мультитенантность, биллинг, Qdrant
 */

// --- Composer Autoloader ---
$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

// --- Настройки базы данных ---
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: 'airag');
define('DB_PASS', getenv('DB_PASS') ?: 'sA3rM3fI0f');
define('DB_NAME', getenv('DB_NAME') ?: 'airag');

// --- Настройки Админки ---
define('ADMIN_LOGIN', getenv('ADMIN_LOGIN') ?: 'admin');
define('ADMIN_PASS', getenv('ADMIN_PASS') ?: 'sA3rM3fI0f');

// --- API Ключи ---
define('DEEPSEEK_KEY', getenv('DEEPSEEK_KEY') ?: '');

// --- Qdrant ---
define('QDRANT_HOST', getenv('QDRANT_HOST') ?: 'http://localhost');
define('QDRANT_PORT', getenv('QDRANT_PORT') ?: '6333');
define('QDRANT_COLLECTION', 'ai_knowledge');
define('EMBEDDING_DIM', 1536);

// --- Биллинг ---
define('USD_TO_RUB_RATE', (float)(getenv('USD_TO_RUB_RATE') ?: 90.0));
define('MARGIN_MULTIPLIER', (float)(getenv('MARGIN_MULTIPLIER') ?: 1.5));
define('DEEPSEEK_INPUT_PRICE_USD', 0.000014);
define('DEEPSEEK_OUTPUT_PRICE_USD', 0.000028);

// --- PayAnyWay ---
define('MNT_ID', getenv('MNT_ID') ?: '76986940');
define('MNT_DAT_KEY', getenv('MNT_DAT_KEY') ?: '12345');
define('MNT_TEST_MODE', getenv('MNT_TEST_MODE') ?: '0');
define('MNT_CURRENCY', 'RUB');
define('MNT_PAY_URL', getenv('MNT_PAY_URL') ?: 'https://assistant.moneta.ru/b9043cbd-97bc-4b9d-b019-c85c07696e9e/card');

// --- Настройки системы ---
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

// --- PDO подключение ---
try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    die(json_encode(['status' => 'error', 'message' => 'Ошибка БД: ' . $e->getMessage()]));
}

// --- Обратная совместимость: mysqli-обёртка не нужна, всё на PDO ---

// --- АВТОМАТИЧЕСКАЯ МИГРАЦИЯ БАЗЫ ДАННЫХ ---
$migrations = [
    // 1. Таблица пользователей (мультитенантность + биллинг)
    "CREATE TABLE IF NOT EXISTS `users` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `username` VARCHAR(100) NOT NULL UNIQUE,
        `password_hash` VARCHAR(255) NOT NULL,
        `email` VARCHAR(255) DEFAULT NULL,
        `balance` DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT 'Баланс в рублях',
        `is_admin` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_balance` (`balance`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 2. Категории привязаны к пользователю
    "CREATE TABLE IF NOT EXISTS `ai_category_settings` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50) NOT NULL,
        `company_name` VARCHAR(100) DEFAULT '',
        `widget_title` VARCHAR(100) DEFAULT '',
        `system_prompt` TEXT DEFAULT NULL,
        `greeting` TEXT DEFAULT NULL,
        `enable_learning` TINYINT(4) DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_user_category` (`user_id`, `category`),
        INDEX `idx_category` (`category`),
        CONSTRAINT `fk_settings_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 3. База знаний (файлы) — привязана к user_id
    "CREATE TABLE IF NOT EXISTS `ai_knowledge_base` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50),
        `content` LONGTEXT,
        `source` VARCHAR(255),
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FULLTEXT KEY `content_search` (`content`),
        INDEX `idx_user_cat` (`user_id`, `category`),
        CONSTRAINT `fk_kb_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 4. Память (автообучение) — привязана к user_id
    "CREATE TABLE IF NOT EXISTS `ai_memory` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50),
        `question` TEXT,
        `answer` TEXT,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FULLTEXT KEY `memory_search` (`question`, `answer`),
        INDEX `idx_mem_user_cat` (`user_id`, `category`),
        CONSTRAINT `fk_mem_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 5. Pending memory (LLM-as-a-Judge)
    "CREATE TABLE IF NOT EXISTS `pending_memory` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50),
        `question` TEXT,
        `answer` TEXT,
        `status` ENUM('pending','approved','rejected') DEFAULT 'pending',
        `judge_comment` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_pm_status` (`status`),
        INDEX `idx_pm_user` (`user_id`, `category`),
        CONSTRAINT `fk_pm_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 6. Логи токенов — привязаны к user_id
    "CREATE TABLE IF NOT EXISTS `token_usage` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50),
        `request_type` VARCHAR(20),
        `model_used` VARCHAR(50) DEFAULT NULL,
        `input_tokens` INT,
        `output_tokens` INT,
        `cost_rub` DECIMAL(10,6) DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_tu_user` (`user_id`),
        CONSTRAINT `fk_tu_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 7. Транзакции оплаты
    "CREATE TABLE IF NOT EXISTS `payment_transactions` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `transaction_id` VARCHAR(100) NOT NULL UNIQUE,
        `amount` DECIMAL(12,2) NOT NULL,
        `currency` VARCHAR(10) DEFAULT 'RUB',
        `status` ENUM('pending','completed','failed') DEFAULT 'pending',
        `mnt_operation_id` VARCHAR(100) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `completed_at` TIMESTAMP NULL DEFAULT NULL,
        INDEX `idx_pt_user` (`user_id`),
        CONSTRAINT `fk_pt_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 8. Qdrant sync log
    "CREATE TABLE IF NOT EXISTS `qdrant_sync_log` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `knowledge_base_id` INT UNSIGNED DEFAULT NULL,
        `pending_memory_id` INT UNSIGNED DEFAULT NULL,
        `qdrant_point_id` VARCHAR(100) NOT NULL,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50),
        `synced_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_qs_user` (`user_id`, `category`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    // 9. Document processing log — tracks extraction method and quality per file
    "CREATE TABLE IF NOT EXISTS `document_processing_log` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `category` VARCHAR(50) NOT NULL,
        `filename` VARCHAR(255) NOT NULL,
        `file_type` VARCHAR(10) NOT NULL,
        `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
        `parse_method` VARCHAR(50) NOT NULL
            COMMENT 'pdftotext, tesseract_ocr, matrix_parser, phpword, raw_text',
        `raw_text_length` INT UNSIGNED DEFAULT 0,
        `cleaned_text_length` INT UNSIGNED DEFAULT 0,
        `chunks_created` INT UNSIGNED DEFAULT 0,
        `vectors_created` INT UNSIGNED DEFAULT 0,
        `quality_score` DECIMAL(3,2) DEFAULT NULL
            COMMENT '0.00-1.00 confidence of extraction quality',
        `warnings` TEXT DEFAULT NULL,
        `status` ENUM('success','partial','failed') DEFAULT 'success',
        `processed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_dpl_user` (`user_id`, `category`),
        CONSTRAINT `fk_dpl_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

// --- Schema evolution: safe ALTER TABLE additions ---
$alterations = [
    // Extend pending_memory with moderation-related columns
    "ALTER TABLE `pending_memory` ADD COLUMN `cleaned_text` TEXT DEFAULT NULL COMMENT 'Cleaned/processed text used for embedding' AFTER `answer`",
    "ALTER TABLE `pending_memory` ADD COLUMN `edited_answer` TEXT DEFAULT NULL COMMENT 'Admin-edited version of the answer' AFTER `cleaned_text`",
    "ALTER TABLE `pending_memory` ADD COLUMN `source_context` TEXT DEFAULT NULL COMMENT 'Knowledge base context used to generate the answer' AFTER `edited_answer`",
    "ALTER TABLE `pending_memory` ADD COLUMN `reviewed_by` VARCHAR(100) DEFAULT NULL COMMENT 'admin username or cron_judge' AFTER `judge_comment`",
    "ALTER TABLE `pending_memory` ADD COLUMN `reviewed_at` TIMESTAMP NULL DEFAULT NULL COMMENT 'When the review was completed' AFTER `reviewed_by`",
    "ALTER TABLE `pending_memory` ADD COLUMN `metadata` JSON DEFAULT NULL COMMENT 'Flexible metadata: source docs, chunk IDs, etc.' AFTER `reviewed_at`",
];

foreach ($alterations as $sql) {
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        // Column already exists — safe to ignore
        if (strpos($e->getMessage(), 'Duplicate column') === false) {
            error_log('Alteration notice: ' . $e->getMessage());
        }
    }
}

foreach ($migrations as $sql) {
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        error_log('Migration error: ' . $e->getMessage());
    }
}

// --- Вспомогательные функции ---

function getUserBalance(PDO $pdo, int $userId): float {
    $stmt = $pdo->prepare('SELECT balance FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? (float)$row['balance'] : 0.0;
}

function deductBalance(PDO $pdo, int $userId, float $amount): bool {
    $stmt = $pdo->prepare('UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?');
    $stmt->execute([$amount, $userId, $amount]);
    return $stmt->rowCount() > 0;
}

function addBalance(PDO $pdo, int $userId, float $amount): bool {
    $stmt = $pdo->prepare('UPDATE users SET balance = balance + ? WHERE id = ?');
    $stmt->execute([$amount, $userId]);
    return $stmt->rowCount() > 0;
}

function calculateCostRub(int $inputTokens, int $outputTokens): float {
    $costUsd = ($inputTokens * DEEPSEEK_INPUT_PRICE_USD)
             + ($outputTokens * DEEPSEEK_OUTPUT_PRICE_USD);
    return $costUsd * USD_TO_RUB_RATE * MARGIN_MULTIPLIER;
}

function qdrantUrl(string $path = ''): string {
    return rtrim(QDRANT_HOST, '/') . ':' . QDRANT_PORT . $path;
}

function qdrantRequest(string $method, string $path, ?array $body = null): ?array {
    $url = qdrantUrl($path);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        error_log("[Qdrant] cURL error on $method $url: $curlErr");
        return null;
    }
    if ($code >= 400) {
        error_log("[Qdrant] HTTP $code on $method $url: $resp");
    }
    return json_decode($resp, true);
}

function ensureQdrantCollection(): void {
    static $checked = false;
    if ($checked) return;
    $check = qdrantRequest('GET', '/collections/' . QDRANT_COLLECTION);
    if ($check && isset($check['result']['config'])) {
        $checked = true;
        return;
    }
    $res = qdrantRequest('PUT', '/collections/' . QDRANT_COLLECTION, [
        'vectors' => [
            'size'     => EMBEDDING_DIM,
            'distance' => 'Cosine',
        ],
    ]);
    if ($res && isset($res['status']) && $res['status'] === 'ok') {
        error_log('[Qdrant] Collection ' . QDRANT_COLLECTION . ' created (dim=' . EMBEDDING_DIM . ')');
        $checked = true;
    } else {
        error_log('[Qdrant] Failed to create collection: ' . json_encode($res));
    }
}

// --- НАСТРОЙКИ OPENAI ДЛЯ ЭМБЕДДИНГОВ ---
// Вставь сюда свой ключ от OpenAI (или от VseGPT/ProxyAPI, если используешь агрегатор)
define('OPENAI_EMBEDDING_KEY', getenv('OPENAI_EMBEDDING_KEY') ?: ''); 

// Если используешь прямой OpenAI, оставь этот URL: 'https://api.openai.com/v1/embeddings'
// Если используешь VseGPT, поменяй на: 'https://api.vsegpt.ru/v1/embeddings'
define('OPENAI_EMBEDDING_URL', 'https://api.openai.com/v1/embeddings');

function getEmbedding(string $text): ?array {
    // Оставляем твою старую защиту от слишком длинных или коротких текстов
    $truncated = mb_substr($text, 0, 8000);
    if (mb_strlen($truncated) < 5) {
        error_log('[Embedding] Text too short to embed, skipping');
        return null;
    }

    $data = [
        'model' => 'text-embedding-3-small', 
        'input' => $truncated
    ];

    $ch = curl_init(OPENAI_EMBEDDING_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . OPENAI_EMBEDDING_KEY
        ],
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        error_log("[Embedding] cURL error: $curlErr");
        return null;
    }
    if ($httpCode !== 200) {
        error_log("[Embedding] HTTP $httpCode: $resp");
        return null;
    }

    $result = json_decode($resp, true);
    $vector = $result['data'][0]['embedding'] ?? null;
    
    if ($vector === null) {
        error_log('[Embedding] No embedding in response: ' . mb_substr($resp, 0, 500));
    }
    
    return $vector;
}

function searchQdrant(array $vector, int $userId, string $category, int $limit = 5): array {
    $result = qdrantRequest('POST', '/collections/' . QDRANT_COLLECTION . '/points/search', [
        'vector' => $vector,
        'limit'  => $limit,
        'filter' => [
            'must' => [
                ['key' => 'user_id',  'match' => ['value' => $userId]],
                ['key' => 'category', 'match' => ['value' => $category]],
            ],
        ],
        'with_payload' => true,
    ]);
    return $result['result'] ?? [];
}

/**
 * Generate a deterministic UUID v5 from a string key (namespace: URL OID).
 */
function generatePointUuid(string $key): string {
    $ns = "\x6b\xa7\xb8\x10\x9d\xad\x11\xd1\x80\xb4\x00\xc0\x4f\xd4\x30\xc8";
    $hash = sha1($ns . $key);
    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hash, 0, 8),
        substr($hash, 8, 4),
        '5' . substr($hash, 13, 3),
        dechex(hexdec(substr($hash, 16, 2)) & 0x3f | 0x80) . substr($hash, 18, 2),
        substr($hash, 20, 12)
    );
}

function upsertQdrantPoint(string $pointId, array $vector, array $payload): bool {
    ensureQdrantCollection();
    $uuid = generatePointUuid($pointId);
    $result = qdrantRequest('PUT', '/collections/' . QDRANT_COLLECTION . '/points', [
        'points' => [
            [
                'id'      => $uuid,
                'vector'  => $vector,
                'payload' => $payload,
            ],
        ],
    ]);
    $ok = $result !== null && isset($result['status']) && $result['status'] === 'ok';
    if (!$ok) {
        error_log('[Qdrant] upsert failed for point ' . $pointId . ' (uuid=' . $uuid . '): ' . json_encode($result));
    }
    return $ok;
}
