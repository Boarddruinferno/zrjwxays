<?php
/**
 * billing/init_payment.php — Инициализация платежа через PayAnyWay
 *
 * Генерирует платёжную ссылку для пополнения баланса пользователя.
 * MNT_SIGNATURE формируется строго по формуле:
 *   md5($mnt_id . $transactionId . $amount . $currency . $test_mode . $mnt_dat_key)
 *
 * Пакеты (контекст, не хардкод):
 *   500 RUB  (~1M токенов)
 *   3000 RUB (~7M токенов)
 *   9000 RUB (~30M токенов)
 */

require_once __DIR__ . '/../panel/config.php';

header('Content-Type: application/json; charset=utf-8');

// --- Валидация входных данных ---
$userId = (int)($_POST['user_id'] ?? $_GET['user_id'] ?? 0);
$amount = (float)($_POST['amount'] ?? $_GET['amount'] ?? 0);

if ($userId <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'user_id обязателен'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($amount <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Сумма должна быть > 0'], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Проверка существования пользователя ---
$stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ?');
$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Пользователь не найден'], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Генерация transaction ID с префиксом ---
$transactionId = 'srv3_' . time() . '_' . $userId;

// --- Сохранение транзакции в БД ---
$stmt = $pdo->prepare(
    "INSERT INTO payment_transactions (user_id, transaction_id, amount, currency, status)
     VALUES (?, ?, ?, ?, 'pending')"
);
$stmt->execute([$userId, $transactionId, $amount, MNT_CURRENCY]);

// --- Формирование подписи ---
// Формула: md5($mnt_id . $transactionId . $amount . $currency . $test_mode . $mnt_dat_key)
$mntId      = MNT_ID;
$currency   = MNT_CURRENCY;
$testMode   = MNT_TEST_MODE;
$mntDatKey  = MNT_DAT_KEY;

$amount = number_format($amount, 2, '.', '');
$signatureString = $mntId . $transactionId . $amount . $currency . $testMode . $mntDatKey;
$signature       = md5($signatureString);

// --- Формирование платёжной ссылки ---
$payUrl = MNT_PAY_URL . '?' . http_build_query([
    'MNT_ID'             => $mntId,
    'MNT_TRANSACTION_ID' => $transactionId,
    'MNT_AMOUNT'         => $amount,
    'MNT_CURRENCY_CODE'  => $currency,
    'MNT_TEST_MODE'      => $testMode,
    'MNT_SIGNATURE'      => $signature,
    'MNT_DESCRIPTION'    => 'Пополнение баланса AI-ассистента (пользователь: ' . $user['username'] . ')',
]);

echo json_encode([
    'status'         => 'success',
    'transaction_id' => $transactionId,
    'amount'         => $amount,
    'currency'       => $currency,
    'pay_url'        => $payUrl,
    'signature'      => $signature,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
