<?php
/**
 * AI HUB SaaS — API BACKEND (Multi-Tenant + Hybrid RAG + Fallback)
 *
 * Возможности:
 * 1. Проверка баланса пользователя перед запросом к DeepSeek.
 * 2. Расчёт стоимости и атомарное списание после ответа.
 * 3. Каскадный fallback моделей DeepSeek.
 * 4. Hybrid Search: Qdrant (семантика) + MySQL FULLTEXT (точное совпадение).
 * 5. AI Safety: ответы сохраняются в pending_memory для проверки LLM-судьёй.
 * 6. Загрузка файлов с чанкингом и генерацией эмбеддингов.
 */
session_start();
require_once __DIR__ . '/config.php';

@set_time_limit(600);
@ini_set('memory_limit', '1024M');

if (ob_get_length()) ob_clean();

// --- МОДЕЛИ С ФОЛЛБЭКОМ ---
const DEEPSEEK_MODELS = ['deepseek-v4', 'deepseek-chat'];

// =========================================================================
// УТИЛИТЫ
// =========================================================================

function stripSystemWarnings(string $text): string {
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

function safeJsonExit(array $data, int $code = 200): void {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function normalizeCategory(string $cat): string {
    if (!$cat) return 'default';
    return preg_replace('/[^a-z0-9_]/', '', strtolower(trim($cat)));
}

function cleanText(string $text): string {
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'auto');
    }
    $text = html_entity_decode($text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

function resolveUserId(PDO $pdo, string $category): int {
    $stmt = $pdo->prepare(
        'SELECT user_id FROM ai_category_settings WHERE category = ? LIMIT 1'
    );
    $stmt->execute([$category]);
    $row = $stmt->fetch();
    return $row ? (int)$row['user_id'] : 1;
}

// =========================================================================
// ПАРСЕР PDF (MATRIX CORE)
// =========================================================================

class MatrixPdfParser {
    private array $globalCmaps = [];

    public function parse(string $filename): string {
        $content = file_get_contents($filename);
        $textData = '';
        $allStreams = [];

        if (preg_match_all('/stream[\r\n\s]+(.*?)([\r\n\s]+endstream)/s', $content, $matches)) {
            foreach ($matches[1] as $raw) {
                $data = @gzuncompress($raw);
                if ($data === false) $data = @gzinflate($raw);
                if ($data) $allStreams[] = $data;
            }
        }
        $allStreams[] = $content;

        foreach ($allStreams as $streamData) {
            $this->extractCMaps($streamData);
        }
        foreach ($allStreams as $streamData) {
            if (strpos($streamData, 'beginbfchar') !== false) continue;
            if (strpos($streamData, 'Tj') !== false || strpos($streamData, 'TJ') !== false) {
                if (!$this->isBinary($streamData)) {
                    $textData .= ' ' . $this->extractTextWithMap($streamData);
                }
            }
        }
        return $this->cleanup($textData);
    }

    private function isBinary(string $data): bool {
        return substr_count(substr($data, 0, 200), "\x00") > 5;
    }

    private function extractCMaps(string $data): void {
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $data, $matches)) {
            foreach ($matches[1] as $block) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs)) {
                    foreach ($pairs[1] as $k => $cid) {
                        $key = strtoupper(str_pad($cid, 4, '0', STR_PAD_LEFT));
                        $this->globalCmaps[$key] = $this->hexToUtf8($pairs[2][$k]);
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
                            $this->globalCmaps[$key] = $this->hexToUtf8($val);
                        }
                    }
                }
            }
        }
    }

    private function extractTextWithMap(string $data): string {
        $extracted = '';
        if (preg_match_all('/<([0-9A-Fa-f\s]+)>\s*Tj/', $data, $matches)) {
            foreach ($matches[1] as $hexStr) {
                $clean = preg_replace('/\s+/', '', $hexStr);
                $chunks = str_split($clean, 4);
                foreach ($chunks as $chunk) {
                    $key = strtoupper(str_pad($chunk, 4, '0', STR_PAD_LEFT));
                    $extracted .= $this->globalCmaps[$key] ?? $this->hexToUtf8($chunk);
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

    private function parseString(string $str): string {
        $s = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $str);
        $tryWin = @mb_convert_encoding($s, 'UTF-8', 'Windows-1251');
        if (preg_match('/[а-яА-Я]{3,}/u', $tryWin)) return $tryWin;
        return $s;
    }

    private function hexToUtf8(string $hex): string {
        $bin = hex2bin($hex);
        return mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
    }

    private function cleanup(string $text): string {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'auto');
        }
        $text = preg_replace('/[^a-zA-Zа-яА-ЯёЁ0-9\s\.\,\!\?\-\%\(\)\:\;\«\»\"]/u', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }
}

// =========================================================================
// ПАРСЕРЫ ФАЙЛОВ
// =========================================================================

function parseTxt(string $file): string {
    return file_get_contents($file);
}

function parsePdf(string $file): string {
    if (function_exists('shell_exec') && is_executable('/usr/bin/pdftotext')) {
        $rawOutput = shell_exec("timeout 20s pdftotext -enc UTF-8 -layout " . escapeshellarg($file) . " - 2>/dev/null");
        $text = stripSystemWarnings($rawOutput ?? '');
        if ($text && mb_strlen(trim($text)) > 50) return cleanText($text);
    }
    $parser = new MatrixPdfParser();
    return cleanText($parser->parse($file));
}

function parseDocx(string $file): string {
    $content = '';
    $zip = new ZipArchive;
    if ($zip->open($file) === true) {
        if (($index = $zip->locateName('word/document.xml')) !== false) {
            $xml = $zip->getFromIndex($index);
            if (preg_match_all('/<w:t[^>]*>(.*?)<\/w:t>/', $xml, $matches)) {
                $content = implode(' ', $matches[1]);
            } else {
                $content = strip_tags($xml);
            }
        }
        $zip->close();
    }
    return cleanText($content);
}

// =========================================================================
// ЧАНКИНГ ДЛЯ ЭМБЕДДИНГОВ (Step 5)
// =========================================================================

function chunkText(string $text, int $minSize = 500, int $maxSize = 1000): array {
    $sentences = preg_split('/(?<=[.!?。])\s+/u', $text);
    $chunks = [];
    $current = '';

    foreach ($sentences as $sentence) {
        if (mb_strlen($current . ' ' . $sentence) > $maxSize && mb_strlen($current) >= $minSize) {
            $chunks[] = trim($current);
            $current = $sentence;
        } else {
            $current .= ($current ? ' ' : '') . $sentence;
        }
    }
    if (mb_strlen($current) > 0) {
        $chunks[] = trim($current);
    }

    // Если текст короткий — один чанк
    if (empty($chunks) && mb_strlen($text) > 0) {
        $chunks[] = trim($text);
    }

    return $chunks;
}

// =========================================================================
// DeepSeek API С ФОЛЛБЭКОМ (Step 3)
// =========================================================================

function callDeepSeekWithFallback(array $messages, float $temperature = 0.7, int $maxTokens = 2000): array {
    foreach (DEEPSEEK_MODELS as $model) {
        $payload = [
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $maxTokens,
        ];

        $ch = curl_init('https://api.deepseek.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . DEEPSEEK_KEY,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT    => 60,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log("DeepSeek cURL error (model=$model): $curlError");
            continue;
        }

        if (!in_array($httpCode, [200], true)) {
            error_log("DeepSeek HTTP $httpCode (model=$model): $response");
            continue;
        }

        $result = json_decode($response, true);
        if (!isset($result['choices'][0]['message']['content'])) {
            error_log("DeepSeek invalid response (model=$model): $response");
            continue;
        }

        $result['_model_used'] = $model;
        return $result;
    }

    return ['error' => true, 'message' => 'Все модели DeepSeek недоступны'];
}

// =========================================================================
// HYBRID SEARCH: Qdrant (семантика) + MySQL FULLTEXT (Step 4)
// =========================================================================

function hybridSearch(PDO $pdo, int $userId, string $category, string $query): string {
    $contextParts = [];

    // --- 1. Семантический поиск через Qdrant ---
    $queryVector = getEmbedding($query);
    if ($queryVector !== null) {
        $qdrantResults = searchQdrant($queryVector, $userId, $category, 5);
        if (!empty($qdrantResults)) {
            $contextParts[] = "--- СЕМАНТИЧЕСКИЙ ПОИСК (QDRANT) ---";
            foreach ($qdrantResults as $hit) {
                $text = $hit['payload']['text'] ?? '';
                if ($text) $contextParts[] = cleanText($text);
            }
        }
    }

    // --- 2. Точный поиск через MySQL FULLTEXT ---
    $stmt = $pdo->prepare(
        "SELECT content FROM ai_knowledge_base
         WHERE user_id = ? AND category = ?
         AND MATCH(content) AGAINST (? IN NATURAL LANGUAGE MODE)
         LIMIT 5"
    );
    $stmt->execute([$userId, $category, $query]);
    $mysqlResults = $stmt->fetchAll();

    if (!empty($mysqlResults)) {
        $contextParts[] = "--- ТОЧНЫЙ ПОИСК (MYSQL) ---";
        foreach ($mysqlResults as $row) {
            $contextParts[] = cleanText($row['content']);
        }
    }

    // --- 3. Память (проверенные знания) ---
    $stmtMem = $pdo->prepare(
        "SELECT question, answer FROM ai_memory
         WHERE user_id = ? AND category = ?
         AND MATCH(question, answer) AGAINST (? IN NATURAL LANGUAGE MODE)
         LIMIT 3"
    );
    $stmtMem->execute([$userId, $category, $query]);
    $memResults = $stmtMem->fetchAll();

    if (!empty($memResults)) {
        $contextParts[] = "--- ПРОВЕРЕННЫЕ ЗНАНИЯ ---";
        foreach ($memResults as $row) {
            $contextParts[] = "В: " . $row['question'] . "\nО: " . $row['answer'];
        }
    }

    $fullContext = implode("\n\n", $contextParts);
    return $fullContext ?: 'Нет данных в базе знаний.';
}

// =========================================================================
// ОБРАБОТКА ЗАПРОСОВ
// =========================================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['action'])) {
    safeJsonExit(['status' => 'error', 'message' => 'Invalid request'], 400);
}

$action = $_POST['action'];

// --- Хелперы авторизации ---
function getSessionUserId(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}

function isAdmin(): bool {
    return !empty($_SESSION['is_admin']);
}

function getEffectiveUserId(): int {
    if (isAdmin() && !empty($_POST['user_id'])) {
        return (int)$_POST['user_id'];
    }
    return getSessionUserId();
}

// --- Проверка аутентификации ---
$publicActions = ['ask', 'get_settings'];
if (!in_array($action, $publicActions, true)) {
    if (!isset($_SESSION['auth']) || !$_SESSION['auth']) {
        safeJsonExit(['status' => 'error', 'message' => 'Unauthorized'], 403);
    }
}

$superAdminActions = ['list_clients', 'create_client', 'update_client', 'delete_client', 'admin_topup'];
if (in_array($action, $superAdminActions, true)) {
    if (!isAdmin()) {
        safeJsonExit(['status' => 'error', 'message' => 'Admin access required'], 403);
    }
}

// =========================================================================
// УПРАВЛЕНИЕ КЛИЕНТАМИ (Суперадмин)
// =========================================================================

if ($action === 'list_clients') {
    $stmt = $pdo->query(
        "SELECT u.id, u.username, u.balance, u.created_at,
                (SELECT COUNT(*) FROM ai_category_settings WHERE user_id = u.id) as categories_count,
                (SELECT COALESCE(SUM(cost_rub), 0) FROM token_usage WHERE user_id = u.id) as total_spent
         FROM users u WHERE u.is_admin = 0 ORDER BY u.created_at DESC"
    );
    safeJsonExit($stmt->fetchAll());
}

if ($action === 'create_client') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    if (empty($username) || empty($password)) {
        safeJsonExit(['status' => 'error', 'message' => 'Логин и пароль обязательны'], 400);
    }
    if (mb_strlen($password) < 4) {
        safeJsonExit(['status' => 'error', 'message' => 'Пароль минимум 4 символа'], 400);
    }
    $check = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $check->execute([$username]);
    if ($check->fetch()) {
        safeJsonExit(['status' => 'error', 'message' => 'Пользователь с таким логином уже существует'], 409);
    }
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare(
        'INSERT INTO users (username, password_hash, balance, is_admin) VALUES (?, ?, 0.0000, 0)'
    );
    $stmt->execute([$username, $hash]);
    $newId = $pdo->lastInsertId();
    safeJsonExit(['status' => 'success', 'message' => 'Клиент создан', 'user_id' => (int)$newId]);
}

if ($action === 'update_client') {
    $clientId = (int)($_POST['client_id'] ?? 0);
    if ($clientId <= 0) safeJsonExit(['status' => 'error', 'message' => 'client_id обязателен'], 400);
    $fields = [];
    $params = [];
    if (!empty($_POST['new_password'])) {
        $fields[] = 'password_hash = ?';
        $params[] = password_hash($_POST['new_password'], PASSWORD_BCRYPT);
    }
    if (isset($_POST['new_username'])) {
        $check = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $check->execute([$_POST['new_username'], $clientId]);
        if ($check->fetch()) {
            safeJsonExit(['status' => 'error', 'message' => 'Логин занят'], 409);
        }
        $fields[] = 'username = ?';
        $params[] = $_POST['new_username'];
    }
    if (empty($fields)) {
        safeJsonExit(['status' => 'error', 'message' => 'Нечего обновлять'], 400);
    }
    $params[] = $clientId;
    $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ? AND is_admin = 0')->execute($params);
    safeJsonExit(['status' => 'success', 'message' => 'Клиент обновлён']);
}

if ($action === 'delete_client') {
    $clientId = (int)($_POST['client_id'] ?? 0);
    if ($clientId <= 0) safeJsonExit(['status' => 'error', 'message' => 'client_id обязателен'], 400);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM ai_knowledge_base WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM ai_memory WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM pending_memory WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM token_usage WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM payment_transactions WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM qdrant_sync_log WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM ai_category_settings WHERE user_id = ?')->execute([$clientId]);
        $pdo->prepare('DELETE FROM users WHERE id = ? AND is_admin = 0')->execute([$clientId]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        safeJsonExit(['status' => 'error', 'message' => 'Ошибка удаления: ' . $e->getMessage()], 500);
    }
    safeJsonExit(['status' => 'success', 'message' => 'Клиент и все его данные удалены']);
}

if ($action === 'admin_topup') {
    $clientId = (int)($_POST['client_id'] ?? 0);
    $amount   = (float)($_POST['amount'] ?? 0);
    if ($clientId <= 0 || $amount <= 0) {
        safeJsonExit(['status' => 'error', 'message' => 'client_id и amount обязательны'], 400);
    }
    addBalance($pdo, $clientId, $amount);
    $newBalance = getUserBalance($pdo, $clientId);
    $pdo->prepare(
        "INSERT INTO payment_transactions (user_id, transaction_id, amount, status, completed_at)
         VALUES (?, ?, ?, 'completed', NOW())"
    )->execute([$clientId, 'admin_topup_' . time() . '_' . $clientId, $amount]);
    safeJsonExit(['status' => 'success', 'message' => 'Баланс пополнен', 'new_balance' => $newBalance]);
}

// =========================================================================
// ДАШБОРД, ИСТОРИЯ, КАТЕГОРИИ (Для авторизованных)
// =========================================================================

if ($action === 'get_dashboard') {
    $userId = isAdmin() ? (int)($_POST['client_id'] ?? getSessionUserId()) : getSessionUserId();
    $balance = getUserBalance($pdo, $userId);

    $stmtToday = $pdo->prepare(
        "SELECT COUNT(*) as requests, COALESCE(SUM(cost_rub), 0) as spent,
                COALESCE(SUM(input_tokens + output_tokens), 0) as tokens
         FROM token_usage WHERE user_id = ? AND DATE(created_at) = CURDATE()"
    );
    $stmtToday->execute([$userId]);
    $today = $stmtToday->fetch();

    $stmtMonth = $pdo->prepare(
        "SELECT COUNT(*) as requests, COALESCE(SUM(cost_rub), 0) as spent,
                COALESCE(SUM(input_tokens + output_tokens), 0) as tokens
         FROM token_usage WHERE user_id = ? AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())"
    );
    $stmtMonth->execute([$userId]);
    $month = $stmtMonth->fetch();

    $stmtTotal = $pdo->prepare(
        "SELECT COALESCE(SUM(cost_rub), 0) as total_spent, COALESCE(SUM(input_tokens + output_tokens), 0) as total_tokens
         FROM token_usage WHERE user_id = ?"
    );
    $stmtTotal->execute([$userId]);
    $total = $stmtTotal->fetch();

    $stmtCats = $pdo->prepare('SELECT COUNT(*) as cnt FROM ai_category_settings WHERE user_id = ?');
    $stmtCats->execute([$userId]);
    $cats = $stmtCats->fetch();

    safeJsonExit([
        'balance'       => round((float)$balance, 4),
        'categories'    => (int)$cats['cnt'],
        'today'         => $today,
        'month'         => $month,
        'total_spent'   => round((float)$total['total_spent'], 4),
        'total_tokens'  => (int)$total['total_tokens'],
    ]);
}

if ($action === 'get_token_history') {
    $userId = isAdmin() ? (int)($_POST['client_id'] ?? getSessionUserId()) : getSessionUserId();
    $limit  = min((int)($_POST['limit'] ?? 50), 200);
    $offset = (int)($_POST['offset'] ?? 0);
    $stmt = $pdo->prepare(
        "SELECT id, category, request_type, model_used, input_tokens, output_tokens, cost_rub, created_at
         FROM token_usage WHERE user_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?"
    );
    $stmt->execute([$userId, $limit, $offset]);
    $rows = $stmt->fetchAll();

    $stmtCount = $pdo->prepare('SELECT COUNT(*) as total FROM token_usage WHERE user_id = ?');
    $stmtCount->execute([$userId]);
    $total = $stmtCount->fetch();

    safeJsonExit(['rows' => $rows, 'total' => (int)$total['total']]);
}

if ($action === 'get_payment_history') {
    $userId = isAdmin() ? (int)($_POST['client_id'] ?? getSessionUserId()) : getSessionUserId();
    $stmt = $pdo->prepare(
        "SELECT id, transaction_id, amount, currency, status, created_at, completed_at
         FROM payment_transactions WHERE user_id = ? ORDER BY created_at DESC LIMIT 100"
    );
    $stmt->execute([$userId]);
    safeJsonExit($stmt->fetchAll());
}

if ($action === 'list_categories') {
    $userId = isAdmin() ? (int)($_POST['client_id'] ?? getSessionUserId()) : getSessionUserId();
    $sql = "SELECT s.*, (SELECT COUNT(*) FROM ai_knowledge_base k WHERE k.category = s.category AND k.user_id = s.user_id) as files_count
            FROM ai_category_settings s";
    if (!isAdmin() || !empty($_POST['client_id'])) {
        $sql .= ' WHERE s.user_id = ? ORDER BY s.category';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
    } else {
        $sql .= ' ORDER BY s.user_id, s.category';
        $stmt = $pdo->query($sql);
    }
    $rows = $stmt->fetchAll();
    if (isAdmin() && empty($_POST['client_id'])) {
        $userMap = [];
        $uStmt = $pdo->query('SELECT id, username FROM users');
        foreach ($uStmt->fetchAll() as $u) $userMap[$u['id']] = $u['username'];
        foreach ($rows as &$r) $r['owner_name'] = $userMap[$r['user_id']] ?? 'unknown';
    }
    safeJsonExit($rows);
}

if ($action === 'init_client_topup') {
    $userId = getSessionUserId();
    $amount = (float)($_POST['amount'] ?? 0);
    if ($amount < 100) {
        safeJsonExit(['status' => 'error', 'message' => 'Минимальная сумма 100 рублей'], 400);
    }
    $transactionId = 'srv3_' . time() . '_' . $userId;
    $amountFormatted = number_format($amount, 2, '.', '');
    $pdo->prepare(
        "INSERT INTO payment_transactions (user_id, transaction_id, amount, currency, status)
         VALUES (?, ?, ?, 'RUB', 'pending')"
    )->execute([$userId, $transactionId, $amountFormatted]);
    $signature = md5(MNT_ID . $transactionId . $amountFormatted . MNT_CURRENCY . MNT_TEST_MODE . MNT_DAT_KEY);
    $payUrl = MNT_PAY_URL . '?' . http_build_query([
        'MNT_ID'             => MNT_ID,
        'MNT_TRANSACTION_ID' => $transactionId,
        'MNT_AMOUNT'         => $amountFormatted,
        'MNT_CURRENCY_CODE'  => MNT_CURRENCY,
        'MNT_TEST_MODE'      => MNT_TEST_MODE,
        'MNT_SIGNATURE'      => $signature,
    ]);
    safeJsonExit(['status' => 'success', 'pay_url' => $payUrl, 'transaction_id' => $transactionId]);
}

// --- СОХРАНЕНИЕ НАСТРОЕК ---
if ($action === 'save_settings') {
    $category     = normalizeCategory($_POST['category'] ?? '');
    $userId       = getEffectiveUserId();
    $companyName  = $_POST['company_name'] ?? '';
    $widgetTitle  = $_POST['widget_title'] ?? '';
    $greeting     = $_POST['greeting'] ?? '';
    $systemPrompt = $_POST['system_prompt'] ?? '';
    $enableLearn  = isset($_POST['enable_learning']) ? (int)$_POST['enable_learning'] : 0;

    $stmt = $pdo->prepare(
        "INSERT INTO ai_category_settings
         (user_id, category, company_name, widget_title, greeting, system_prompt, enable_learning)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
         company_name = VALUES(company_name),
         widget_title = VALUES(widget_title),
         greeting = VALUES(greeting),
         system_prompt = VALUES(system_prompt),
         enable_learning = VALUES(enable_learning)"
    );
    $stmt->execute([$userId, $category, $companyName, $widgetTitle, $greeting, $systemPrompt, $enableLearn]);
    safeJsonExit(['status' => 'success', 'message' => 'Настройки сохранены']);
}

// --- ПОЛУЧЕНИЕ НАСТРОЕК ---
if ($action === 'get_settings') {
    $category = normalizeCategory($_POST['category'] ?? '');
    $stmt = $pdo->prepare("SELECT * FROM ai_category_settings WHERE category = ? LIMIT 1");
    $stmt->execute([$category]);
    $row = $stmt->fetch();
    if ($row) {
        safeJsonExit($row);
    } else {
        safeJsonExit([
            'category' => $category, 'company_name' => '', 'widget_title' => '',
            'greeting' => '', 'system_prompt' => '', 'enable_learning' => 0,
        ]);
    }
}

// --- ОЧИСТКА КАТЕГОРИИ ---
if ($action === 'clear_category') {
    $category = normalizeCategory($_POST['category'] ?? '');
    $userId   = getEffectiveUserId();
    $pdo->prepare("DELETE FROM ai_knowledge_base WHERE category = ? AND user_id = ?")->execute([$category, $userId]);
    $pdo->prepare("DELETE FROM ai_memory WHERE category = ? AND user_id = ?")->execute([$category, $userId]);
    $pdo->prepare("DELETE FROM ai_category_settings WHERE category = ? AND user_id = ?")->execute([$category, $userId]);
    safeJsonExit(['status' => 'success', 'message' => 'Категория очищена']);
}

// --- СПИСОК ФАЙЛОВ ---
if ($action === 'get_files_list') {
    $category = normalizeCategory($_POST['category'] ?? '');
    $userId   = getEffectiveUserId();
    $stmt = $pdo->prepare(
        "SELECT source, COUNT(*) as chunks, MAX(created_at) as last_updated
         FROM ai_knowledge_base WHERE category = ? AND user_id = ?
         GROUP BY source ORDER BY last_updated DESC"
    );
    $stmt->execute([$category, $userId]);
    safeJsonExit($stmt->fetchAll());
}

// --- ПОЛУЧЕНИЕ ЧАНКОВ ---
if ($action === 'get_chunks') {
    $category = normalizeCategory($_POST['category'] ?? '');
    $source   = $_POST['source'] ?? '';
    $userId   = getEffectiveUserId();
    $stmt = $pdo->prepare(
        "SELECT id, content, LENGTH(content) as len
         FROM ai_knowledge_base WHERE category = ? AND source = ? AND user_id = ?
         ORDER BY id ASC"
    );
    $stmt->execute([$category, $source, $userId]);
    safeJsonExit($stmt->fetchAll());
}

// --- УДАЛЕНИЕ ФАЙЛА ---
if ($action === 'delete_file') {
    $category = normalizeCategory($_POST['category'] ?? '');
    $source   = $_POST['source'] ?? '';
    $userId   = getEffectiveUserId();
    $pdo->prepare(
        "DELETE FROM ai_knowledge_base WHERE category = ? AND source = ? AND user_id = ?"
    )->execute([$category, $source, $userId]);
    safeJsonExit(['status' => 'success']);
}

// =========================================================================
// ИМПОРТ ФАЙЛОВ (Step 5: Chunking + Embedding Pipeline)
// Now uses DocumentProcessor for parsing, cleaning, chunking, and embedding.
// =========================================================================
if ($action === 'import') {
    $category = normalizeCategory($_POST['category'] ?? 'default');
    $userId   = getEffectiveUserId();

    error_log("[Import] Started: category=$category, user_id=$userId");

    if (empty($_FILES) && empty($_POST['content']) && isset($_SERVER['CONTENT_LENGTH'])) {
        $maxPost = ini_get('post_max_size');
        error_log("[Import] Upload rejected: CONTENT_LENGTH={$_SERVER['CONTENT_LENGTH']}, post_max_size=$maxPost");
        safeJsonExit(['status' => 'error', 'message' => "Файлы слишком большие! Лимит: $maxPost"]);
    }

    $processor = new \BotSecrets\Services\DocumentProcessor($pdo);
    $count       = 0;
    $qdrantCount = 0;
    $errors      = [];

    // PHP upload error code descriptions
    $uploadErrors = [
        UPLOAD_ERR_INI_SIZE   => 'превышает upload_max_filesize (' . ini_get('upload_max_filesize') . ')',
        UPLOAD_ERR_FORM_SIZE  => 'превышает MAX_FILE_SIZE формы',
        UPLOAD_ERR_PARTIAL    => 'файл загружен частично',
        UPLOAD_ERR_NO_FILE    => 'файл не загружен',
        UPLOAD_ERR_NO_TMP_DIR => 'нет временной директории на сервере',
        UPLOAD_ERR_CANT_WRITE => 'ошибка записи на диск',
        UPLOAD_ERR_EXTENSION  => 'загрузка остановлена расширением PHP',
    ];

    if (!empty($_FILES['files']['name'][0])) {
        $fileCount = count($_FILES['files']['name']);
        error_log("[Import] Processing $fileCount file(s) via DocumentProcessor");

        foreach ($_FILES['files']['tmp_name'] as $k => $tmp) {
            $name    = $_FILES['files']['name'][$k];
            $errCode = $_FILES['files']['error'][$k];

            if ($errCode !== UPLOAD_ERR_OK) {
                $reason = $uploadErrors[$errCode] ?? "код ошибки $errCode";
                $errors[] = "Файл $name: $reason";
                error_log("[Import] Upload error for '$name': code=$errCode ($reason)");
                continue;
            }

            if (!is_uploaded_file($tmp) || !file_exists($tmp)) {
                $errors[] = "Файл $name: временный файл недоступен";
                error_log("[Import] Temp file missing for '$name': $tmp");
                continue;
            }

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($ext === 'doc') {
                $errors[] = "Файл $name: Формат .doc устарел. Сохраните как .docx";
                continue;
            }

            if (!in_array($ext, ['txt', 'pdf', 'docx'])) {
                $errors[] = "Файл $name: неподдерживаемый формат .$ext";
                continue;
            }

            error_log("[Import] Processing '$name' (ext=$ext, size=" . filesize($tmp) . ")");

            try {
                $result = $processor->processFile($tmp, $name, $ext, $userId, $category);
                $count       += $result['chunks'];
                $qdrantCount += $result['vectors'];

                if ($result['status'] === 'error') {
                    $errors[] = "Файл $name: " . $result['message'];
                }
                if (!empty($result['warnings'])) {
                    error_log("[Import] '$name' warnings: " . implode('; ', $result['warnings']));
                }

                error_log("[Import] '$name': method={$result['method']}, quality={$result['quality']}, chunks={$result['chunks']}, vectors={$result['vectors']}");
            } catch (\Throwable $e) {
                $errors[] = "Файл $name: ошибка обработки — " . $e->getMessage();
                error_log("[Import] Exception for '$name': " . $e->getMessage());
            }
        }
    }

    // Ручной ввод текста
    if (!empty($_POST['content'])) {
        try {
            $result = $processor->processManualText($_POST['content'], $userId, $category);
            $count       += $result['chunks'];
            $qdrantCount += $result['vectors'];
            error_log("[Import] Manual text: {$result['chunks']} chunk(s), {$result['vectors']} vector(s)");
        } catch (\Throwable $e) {
            $errors[] = "Ручной ввод: ошибка — " . $e->getMessage();
            error_log("[Import] Manual text exception: " . $e->getMessage());
        }
    }

    error_log("[Import] Done: $count chunk(s) in MySQL, $qdrantCount vector(s) in Qdrant, " . count($errors) . " error(s)");

    $msg = "Загружено $count фрагментов.";
    if ($qdrantCount > 0) $msg .= " Векторов в Qdrant: $qdrantCount.";
    if ($count > 0 && $qdrantCount === 0) $msg .= " Эмбеддинги не сгенерированы (проверьте API ключ и модель).";
    if (!empty($errors)) $msg .= " Ошибки: " . implode("; ", $errors);
    safeJsonExit(['status' => $count > 0 ? 'success' : 'error', 'message' => $msg]);
}

// =========================================================================
// ASK AI — Hybrid RAG + Billing + Fallback (Steps 1, 3, 4)
// =========================================================================
if ($action === 'ask') {
    $question = trim($_POST['question'] ?? '');
    $category = normalizeCategory($_POST['category'] ?? 'default');

    if (empty($question)) {
        safeJsonExit(['status' => 'error', 'message' => 'Вопрос не может быть пустым']);
    }

    // --- Определяем user_id по категории ---
    $userId = resolveUserId($pdo, $category);

    // --- Step 1: Проверка баланса ---
    $balance = getUserBalance($pdo, $userId);
    if ($balance <= 0) {
        safeJsonExit([
            'status'  => 'error',
            'message' => 'Недостаточно средств на балансе. Пополните баланс для продолжения работы.',
            'balance' => $balance,
            'code'    => 'INSUFFICIENT_BALANCE',
        ], 402);
    }

    // --- Настройки категории ---
    $dbPrompt      = 'Ты полезный ассистент.';
    $companyName   = 'AI';
    $enableLearn   = 0;

    $stmt = $pdo->prepare(
        "SELECT system_prompt, company_name, enable_learning
         FROM ai_category_settings WHERE category = ? AND user_id = ?"
    );
    $stmt->execute([$category, $userId]);
    $settings = $stmt->fetch();

    if ($settings) {
        if (!empty($settings['system_prompt'])) $dbPrompt    = $settings['system_prompt'];
        if (!empty($settings['company_name']))  $companyName = $settings['company_name'];
        $enableLearn = (int)($settings['enable_learning'] ?? 0);
    }

    // --- Step 4: Hybrid Search ---
    $fullContext = hybridSearch($pdo, $userId, $category, $question);

    // --- Формирование гибридного промпта ---
    $systemMessage  = $dbPrompt . "\n\n";
    $systemMessage .= "=== ТЕХНИЧЕСКИЕ ИНСТРУКЦИИ СТИЛЯ ===\n";
    $systemMessage .= "1. Ты — живой эксперт, а не робот. Не упоминай ИИ, нейросети, DeepSeek.\n";
    $systemMessage .= "2. Отвечай коротко, как в мессенджере (2-3 абзаца).\n";
    $systemMessage .= "3. Не используй списки без необходимости.\n";
    $systemMessage .= "4. Если информации нет в базе — скажи честно.\n";
    $systemMessage .= "\n=== КОНТЕКСТ ЗНАНИЙ ===\n" . $fullContext . "\n";

    $messages = [
        ['role' => 'system',  'content' => $systemMessage],
        ['role' => 'user',    'content' => $question],
    ];

    // --- Step 3: Вызов API с фоллбэком ---
    $result = callDeepSeekWithFallback($messages, 0.7, 2000);

    if (isset($result['error']) && $result['error'] === true) {
        safeJsonExit([
            'error_api'     => true,
            'message'       => $result['message'],
            'debug_context' => $fullContext,
        ]);
    }

    // --- Step 1: Расчёт и списание стоимости ---
    $inputTokens  = $result['usage']['prompt_tokens'] ?? 0;
    $outputTokens = $result['usage']['completion_tokens'] ?? 0;
    $costRub      = calculateCostRub($inputTokens, $outputTokens);
    $modelUsed    = $result['_model_used'] ?? 'unknown';

    // Атомарное списание
    $deducted = deductBalance($pdo, $userId, $costRub);
    if (!$deducted) {
        error_log("Warning: failed to deduct $costRub RUB from user $userId");
    }

    // Логирование расхода токенов
    $stmtLog = $pdo->prepare(
        "INSERT INTO token_usage (user_id, category, request_type, model_used, input_tokens, output_tokens, cost_rub)
         VALUES (?, ?, 'ask', ?, ?, ?, ?)"
    );
    $stmtLog->execute([$userId, $category, $modelUsed, $inputTokens, $outputTokens, $costRub]);

    // --- Step 4 (AI Safety): Сохранение в pending_memory с cleaned_text и source_context ---
    $answerText = $result['choices'][0]['message']['content'] ?? '';
    if ($enableLearn && mb_strlen($answerText) > 20
        && stripos($answerText, 'не знаю') === false
        && stripos($answerText, 'нет информации') === false
    ) {
        $memCleaner = new \BotSecrets\Services\DocumentCleaner();
        $cleanedForMemory = $memCleaner->clean("Q: $question\nA: $answerText", 'txt');
        $stmtPending = $pdo->prepare(
            "INSERT INTO pending_memory (user_id, category, question, answer, cleaned_text, source_context, status)
             VALUES (?, ?, ?, ?, ?, ?, 'pending')"
        );
        $stmtPending->execute([$userId, $category, $question, $answerText, $cleanedForMemory, $fullContext]);
    }

    // Убираем внутреннее поле
    unset($result['_model_used']);

    // Добавляем мета-информацию
    $result['_billing'] = [
        'input_tokens'  => $inputTokens,
        'output_tokens' => $outputTokens,
        'cost_rub'      => round($costRub, 6),
        'model'         => $modelUsed,
        'balance_after'  => round(getUserBalance($pdo, $userId), 4),
    ];

    safeJsonExit($result);
}

// =========================================================================
// JUDGE API — Admin Moderation Endpoints
// =========================================================================

if ($action === 'judge_list') {
    $userId   = ($isAdmin && !empty($_POST['filter_user_id']))
                ? (int)$_POST['filter_user_id']
                : ($isAdmin ? null : (int)$_SESSION['user_id']);
    $category = $_POST['category'] ?? null;
    $status   = $_POST['status'] ?? null;
    $page     = max(1, (int)($_POST['page'] ?? 1));
    $perPage  = max(1, min(100, (int)($_POST['per_page'] ?? 20)));

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $result = $judge->listEntries($userId, $category, $status, $page, $perPage);
    safeJsonExit($result);
}

if ($action === 'judge_get') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) safeJsonExit(['status' => 'error', 'message' => 'Invalid ID'], 400);

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $entry = $judge->getEntry($id);
    if (!$entry) safeJsonExit(['status' => 'error', 'message' => 'Not found'], 404);

    // Non-admins can only see their own entries
    if (!$isAdmin && (int)$entry['user_id'] !== (int)$_SESSION['user_id']) {
        safeJsonExit(['status' => 'error', 'message' => 'Forbidden'], 403);
    }

    safeJsonExit($entry);
}

if ($action === 'judge_approve') {
    $id           = (int)($_POST['id'] ?? 0);
    $editedAnswer = $_POST['edited_answer'] ?? null;
    $reviewer     = $_SESSION['username'] ?? 'admin';

    if ($id <= 0) safeJsonExit(['status' => 'error', 'message' => 'Invalid ID'], 400);

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $result = $judge->approve($id, $reviewer, $editedAnswer);
    safeJsonExit($result);
}

if ($action === 'judge_reject') {
    $id       = (int)($_POST['id'] ?? 0);
    $reason   = $_POST['reason'] ?? '';
    $reviewer = $_SESSION['username'] ?? 'admin';

    if ($id <= 0) safeJsonExit(['status' => 'error', 'message' => 'Invalid ID'], 400);

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $result = $judge->reject($id, $reviewer, $reason);
    safeJsonExit($result);
}

if ($action === 'judge_bulk_approve') {
    $ids      = json_decode($_POST['ids'] ?? '[]', true);
    $reviewer = $_SESSION['username'] ?? 'admin';

    if (empty($ids) || !is_array($ids)) safeJsonExit(['status' => 'error', 'message' => 'No IDs provided'], 400);

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $result = $judge->bulkApprove($ids, $reviewer);
    safeJsonExit($result);
}

if ($action === 'judge_bulk_reject') {
    $ids      = json_decode($_POST['ids'] ?? '[]', true);
    $reason   = $_POST['reason'] ?? '';
    $reviewer = $_SESSION['username'] ?? 'admin';

    if (empty($ids) || !is_array($ids)) safeJsonExit(['status' => 'error', 'message' => 'No IDs provided'], 400);

    $judge = new \BotSecrets\Services\JudgeService($pdo);
    $result = $judge->bulkReject($ids, $reviewer, $reason);
    safeJsonExit($result);
}

if ($action === 'judge_stats') {
    $userId = $isAdmin ? null : (int)$_SESSION['user_id'];
    $judge = new \BotSecrets\Services\JudgeService($pdo);
    safeJsonExit($judge->getStats($userId));
}

safeJsonExit(['status' => 'error', 'message' => 'Unknown action: ' . $action], 400);
