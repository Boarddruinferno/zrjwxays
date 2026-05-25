<?php
/**
 * billing/callback.php — Обработка callback от платёжного роутера PayAnyWay
 *
 * Принимает POST-запросы от центрального платёжного роутера.
 * Верифицирует подпись по формуле:
 *   md5($mnt_id . $mnt_transaction_id . $mnt_operation_id . $mnt_amount . $mnt_currency . $mnt_test_mode . $mnt_dat_key)
 *
 * При валидной подписи атомарно зачисляет сумму на баланс пользователя.
 * Возвращает "SUCCESS" в plain text при успешной обработке.
 */

require_once __DIR__ . '/../panel/config.php';

// --- Логирование входящего запроса ---
$logData = [
    'time'   => date('Y-m-d H:i:s'),
    'method' => $_SERVER['REQUEST_METHOD'],
    'post'   => $_POST,
    'get'    => $_GET,
    'raw'    => file_get_contents('php://input'),
];
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}
file_put_contents(
    $logDir . '/callback_' . date('Y-m-d') . '.log',
    json_encode($logData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n---\n",
    FILE_APPEND
);

// --- Извлечение параметров ---
$mntTransactionId = $_POST['MNT_TRANSACTION_ID'] ?? $_GET['MNT_TRANSACTION_ID'] ?? '';
$mntOperationId   = $_POST['MNT_OPERATION_ID']   ?? $_GET['MNT_OPERATION_ID']   ?? '';
$mntAmount        = $_POST['MNT_AMOUNT']          ?? $_GET['MNT_AMOUNT']          ?? '';
$mntCurrency      = $_POST['MNT_CURRENCY_CODE']   ?? $_GET['MNT_CURRENCY_CODE']   ?? '';
$mntTestMode      = $_POST['MNT_TEST_MODE']       ?? $_GET['MNT_TEST_MODE']       ?? '';
$mntSignature     = $_POST['MNT_SIGNATURE']        ?? $_GET['MNT_SIGNATURE']       ?? '';

// --- Валидация обязательных полей ---
if (empty($mntTransactionId) || empty($mntSignature)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'FAIL: Missing required parameters';
    exit;
}

// --- Проверка подписи ---
// Формула: md5($mnt_id . $mnt_transaction_id . $mnt_operation_id . $mnt_amount . $mnt_currency . $mnt_test_mode . $mnt_dat_key)
$expectedSignature = md5(
    MNT_ID .
    $mntTransactionId .
    $mntOperationId .
    $mntAmount .
    $mntCurrency .
    $mntTestMode .
    MNT_DAT_KEY
);

if (strtolower($mntSignature) !== strtolower($expectedSignature)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    error_log("PayAnyWay callback: Invalid signature for transaction $mntTransactionId. Expected: $expectedSignature, Got: $mntSignature");
    echo 'FAIL: Invalid signature';
    exit;
}

// --- Проверка транзакции с префиксом srv3_ ---
if (strpos($mntTransactionId, 'srv3_') !== 0) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'FAIL: Invalid transaction prefix';
    exit;
}

// --- Ищем транзакцию в БД ---
$stmt = $pdo->prepare(
    "SELECT id, user_id, amount, status FROM payment_transactions WHERE transaction_id = ?"
);
$stmt->execute([$mntTransactionId]);
$transaction = $stmt->fetch();

if (!$transaction) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'FAIL: Transaction not found';
    exit;
}

// --- Проверка на дубликат (идемпотентность) ---
if ($transaction['status'] === 'completed') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'SUCCESS';
    exit;
}

// --- Атомарная обработка: зачисление + обновление статуса ---
try {
    $pdo->beginTransaction();

    // Атомарно зачисляем рубли на баланс пользователя
    $stmtBalance = $pdo->prepare(
        "UPDATE users SET balance = balance + ? WHERE id = ?"
    );
    $stmtBalance->execute([(float)$transaction['amount'], $transaction['user_id']]);

    // Обновляем статус транзакции
    $stmtTx = $pdo->prepare(
        "UPDATE payment_transactions
         SET status = 'completed', mnt_operation_id = ?, completed_at = NOW()
         WHERE id = ? AND status = 'pending'"
    );
    $stmtTx->execute([$mntOperationId, $transaction['id']]);

    if ($stmtTx->rowCount() === 0) {
        $pdo->rollBack();
        header('Content-Type: text/plain; charset=utf-8');
        echo 'SUCCESS';
        exit;
    }

    $pdo->commit();

    error_log("PayAnyWay callback: SUCCESS. Transaction=$mntTransactionId, Amount=$mntAmount RUB, UserId={$transaction['user_id']}");

    header('Content-Type: text/plain; charset=utf-8');
    echo 'SUCCESS';

} catch (PDOException $e) {
    $pdo->rollBack();
    error_log("PayAnyWay callback: DB error for transaction $mntTransactionId: " . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'FAIL: Internal error';
}
