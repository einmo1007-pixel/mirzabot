<?php

ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();
$textbotlang = languagechange();

function forapp_respond(int $code, string $status, array $extra = []): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['status' => $status], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function forapp_header(string $target): string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $target));
    if (!empty($_SERVER[$serverKey])) {
        return trim((string) $_SERVER[$serverKey]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === strtolower($target)) {
                return trim((string) $v);
            }
        }
    }

    return '';
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    forapp_respond(400, 'empty body');
}

$apiKey = trim((string) config_get('pay', 'forapp_api_key', ''));
if ($apiKey === '' || $apiKey === '0') {
    forapp_respond(500, 'not configured');
}

$providedKey = forapp_header('X-API-Key');
if ($providedKey === '' || !hash_equals($apiKey, $providedKey)) {
    forapp_respond(401, 'unauthorized');
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    forapp_respond(400, 'invalid json');
}

if (!empty($data['test'])) {
    forapp_respond(200, 'test ok');
}

if (config_get('pay', 'forapp_status', 'offforapp') !== 'onforapp') {
    forapp_respond(200, 'disabled');
}

if (($data['is_deposit'] ?? null) !== true) {
    forapp_respond(200, 'ignored');
}

$rawAmount = intval($data['amount'] ?? 0);
if ($rawAmount <= 0) {
    forapp_respond(200, 'ignored');
}

$unit = config_get('pay', 'forapp_unit', 'rial') === 'toman' ? 'toman' : 'rial';
if ($unit === 'rial') {
    if ($rawAmount % 10 !== 0) {
        forapp_respond(200, 'ignored_unit_mismatch');
    }
    $amountToman = intdiv($rawAmount, 10);
} else {
    $amountToman = $rawAmount;
}

$eventId = forapp_header('Idempotency-Key');
if ($eventId === '') {
    $eventId = trim((string) ($data['id'] ?? ''));
}
if ($eventId !== '') {
    $marker = 'forapp:' . substr($eventId, 0, 180);
    $dupStmt = $pdo->prepare("SELECT id_order FROM payment_report WHERE dec_not_confirmed = ? LIMIT 1");
    $dupStmt->execute([$marker]);
    if ($dupStmt->fetchColumn() !== false) {
        forapp_respond(200, 'duplicate');
    }
} else {
    $marker = 'forapp:' . substr(hash('sha256', $raw), 0, 40);
}

$windowMin = max(5, min(1440, intval(config_get('pay', 'forapp_window_min', '30'))));
$cutoff = date('Y/m/d H:i:s', time() - ($windowMin * 60));

$matchStmt = $pdo->prepare(
    "SELECT * FROM payment_report
     WHERE Payment_Method = 'cart to cart'
       AND payment_Status = 'Unpaid'
       AND CAST(price AS UNSIGNED) = ?
       AND time >= ?
       AND bottype IS NULL
     ORDER BY id DESC
     LIMIT 2"
);
$matchStmt->execute([$amountToman, $cutoff]);
$matches = $matchStmt->fetchAll(PDO::FETCH_ASSOC);

$setting = config_all('setting');
$paymentreports = config_get('topic', 'paymentreport');
$bankName = trim((string) ($data['bank'] ?? ''));

if (count($matches) === 0) {
    if (!empty($setting['Channel_Report'])) {
        $msg = sprintf(
            $textbotlang['Admin']['reportgroup']['forappUnmatched'],
            number_format($amountToman),
            htmlspecialchars($bankName, ENT_QUOTES, 'UTF-8')
        );
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $msg,
            'parse_mode' => 'HTML',
        ]);
    }
    forapp_respond(200, 'unmatched');
}

if (count($matches) > 1) {
    if (!empty($setting['Channel_Report'])) {
        $msg = sprintf(
            $textbotlang['Admin']['reportgroup']['forappAmbiguous'],
            number_format($amountToman),
            count($matches)
        );
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $msg,
            'parse_mode' => 'HTML',
        ]);
    }
    forapp_respond(200, 'ambiguous');
}

$payment = $matches[0];
$orderId = $payment['id_order'];
$now = date('Y/m/d H:i:s');

$claimStmt = $pdo->prepare(
    "UPDATE payment_report
     SET payment_Status = 'paid', at_updated = ?, dec_not_confirmed = ?
     WHERE id_order = ? AND payment_Status = 'Unpaid'"
);
$claimStmt->execute([$now, $marker, $orderId]);
clearSelectCache('payment_report');

if ($claimStmt->rowCount() === 0) {
    forapp_respond(200, 'already paid');
}

DirectPayment($orderId, __DIR__ . '/../images.jpg');

$pricecashback = config_get('pay', 'chashbackcart', '0');
$balanceUser = select('user', '*', 'id', $payment['id_user'], 'select');
if ($balanceUser && intval($pricecashback) > 0) {
    $cashbackAmount = (intval($payment['price']) * intval($pricecashback)) / 100;
    if ($cashbackAmount > 0) {
        addBalance($balanceUser['id'], $cashbackAmount);
        $textCashback = sprintf($textbotlang['users']['Balance']['giftDeposit'], $cashbackAmount);
        sendmessage($balanceUser['id'], $textCashback, null, 'HTML');
    }
}

if (!empty($setting['Channel_Report'])) {
    $msg = sprintf(
        $textbotlang['Admin']['reportgroup']['forappConfirmed'],
        $payment['id_user'],
        number_format($amountToman),
        $orderId,
        htmlspecialchars($bankName, ENT_QUOTES, 'UTF-8')
    );
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $paymentreports,
        'text' => $msg,
        'parse_mode' => 'HTML',
    ]);
}

forapp_respond(200, 'paid', ['id_order' => $orderId]);
